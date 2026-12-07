<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\AdminPages\Controllers;

use Codemonster\Cms\Modules\Admin\Contracts\AdminScreenRendererInterface;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Contracts\AuthorizationInterface;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Services\AccessTransaction;
use Codemonster\Cms\Support\Ingress;
use Codemonster\Cms\Support\Media\MediaFailure;
use Codemonster\Cms\Support\Media\MediaLibrary;
use Codemonster\Cms\Support\WriteRevision;
use Codemonster\Http\Request;
use Codemonster\Http\Response;

final readonly class MediaController
{
    public function __construct(
        private AdminScreenRendererInterface $admin,
        private UserSessionInterface $users,
        private AuthorizationInterface $authorization,
        private AccessTransaction $transactions,
        private MediaLibrary $media,
    ) {
    }

    public function index(): Response
    {
        return $this->admin->renderAuthenticated('admin.media');
    }

    public function data(Request $request): Response
    {
        $query = $request->query('q', '');
        if (!is_string($query) || strlen($query) > 255 || preg_match('/\A[^\p{Cc}]*\z/u', $query) !== 1) {
            return self::failure(new MediaFailure('media_invalid_search'));
        }
        $page = filter_var($request->query('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $data = $this->media->browse(trim($query), $page === false ? 1 : $page, $request->query('images') === '1');

        return Response::json($data + ['csrfToken' => csrf_token()], 200, MediaLibrary::NO_STORE);
    }

    public function preview(string $id): Response
    {
        return $this->media->serve($id, published: false);
    }

    public function upload(Request $request): Response
    {
        return $this->write($request, 'media.upload', function (AuthenticatedUser $actor) use ($request): Response {
            $item = $this->media->upload($request->files('file'), $request->input('alt'));
            $this->transactions->audit($actor->id, 'media.upload', (string) $item['id'], []);

            return Response::json(['item' => $item], 201, MediaLibrary::NO_STORE);
        });
    }

    public function metadata(Request $request, string $id): Response
    {
        return $this->write($request, 'media.update', function (AuthenticatedUser $actor) use ($request, $id): Response {
            $revision = WriteRevision::expected($request);
            if ($revision === null) {
                return WriteRevision::required();
            }
            $item = $this->media->metadata($id, $revision, $request->input('alt'));
            $this->transactions->audit($actor->id, 'media.update', $id, ['revision' => $item['revision']]);

            return Response::json(['item' => $item], 200, MediaLibrary::NO_STORE);
        });
    }

    public function delete(Request $request, string $id): Response
    {
        $response = $this->write($request, 'media.delete', function (AuthenticatedUser $actor) use ($request, $id): Response {
            $revision = WriteRevision::expected($request);
            if ($revision === null) {
                return WriteRevision::required();
            }
            $this->media->delete($id, $revision);
            $this->transactions->audit($actor->id, 'media.delete', $id, []);

            return Response::json(['message' => 'File deleted successfully.'], 200, MediaLibrary::NO_STORE);
        });
        if ($response->getStatusCode() === 200) {
            $this->media->removeBytes($id);
        }

        return $response;
    }

    /** @param callable(AuthenticatedUser): Response $operation */
    private function write(Request $request, string $permission, callable $operation): Response
    {
        $origin = Ingress::authority(config('cms.origin'));
        if ($origin === null || Ingress::authority($request->header('Origin')) !== $origin) {
            return self::failure(new MediaFailure('media_forbidden', 403));
        }
        try {
            return $this->transactions->run(function () use ($permission, $operation): Response {
                $actor = $this->users->current(forceRefresh: true);
                if ($actor === null || $this->authorization->denies($actor, 'admin.access')
                    || $this->authorization->denies($actor, 'media.view') || $this->authorization->denies($actor, $permission)
                ) {
                    return self::failure(new MediaFailure('media_forbidden', 403));
                }

                return $operation($actor);
            });
        } catch (MediaFailure $error) {
            return self::failure($error);
        }
    }

    private static function failure(MediaFailure $error): Response
    {
        $code = $error->getMessage();
        $message = match ($code) {
            'media_forbidden' => 'You cannot make this change.',
            'media_not_found' => 'File not found.',
            'media_in_use' => 'Remove this file from all pages before deleting it.',
            'revision_conflict' => 'The file changed. Reload it before saving.',
            'media_unavailable' => 'The media library is unavailable.',
            'media_invalid_alt' => 'Enter valid alternative text for an image.',
            'media_invalid_search' => 'Enter a search term up to 255 bytes.',
            'media_invalid_size' => 'Choose a file up to 2 MiB.',
            'media_unsupported_type' => 'Choose a JPEG, PNG, WebP, PDF or plain text file.',
            default => 'Check the file or metadata.',
        };
        $payload = ['code' => $code, 'message' => $message];
        if ($error->status === 422) {
            $field = match ($code) {
                'media_invalid_alt' => 'alt',
                'media_invalid_search' => 'q',
                default => 'file',
            };
            $payload['errors'] = [$field => [$message]];
        }

        return Response::json($payload, $error->status, MediaLibrary::NO_STORE);
    }
}
