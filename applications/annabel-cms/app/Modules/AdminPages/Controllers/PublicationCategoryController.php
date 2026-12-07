<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\AdminPages\Controllers;

use Codemonster\Cms\Modules\Admin\Contracts\AdminScreenRendererInterface;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Contracts\AuthorizationInterface;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Services\AccessTransaction;
use Codemonster\Cms\Modules\Pages\Models\Page;
use Codemonster\Cms\Support\Ingress;
use Codemonster\Cms\Support\WriteRevision;
use Codemonster\Http\Request;
use Codemonster\Http\Response;

final readonly class PublicationCategoryController
{
    public const MANAGE = 'publications.categories.manage';
    private const NO_STORE = ['Cache-Control' => 'private, no-store'];

    public function __construct(
        private AdminScreenRendererInterface $admin,
        private UserSessionInterface $users,
        private AuthorizationInterface $authorization,
        private AccessTransaction $transactions,
    ) {
    }

    public function index(): Response
    {
        return $this->admin->renderAuthenticated('admin.publication-categories');
    }

    public function data(Request $request): Response
    {
        $search = $request->query('q', '');
        if (!is_string($search) || strlen($search) > 480 || preg_match('/\A[^\p{Cc}]{0,120}\z/u', $search) !== 1) {
            return self::invalid('q', 'Enter a search term up to 120 characters.');
        }

        $page = filter_var($request->query('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $perPage = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);
        $perPage = in_array($perPage, [10, 25, 50], true) ? $perPage : 25;
        $query = db()->table('publication_categories');
        if (trim($search) !== '') {
            $query->where('name', 'like', '%' . trim($search) . '%');
        }
        $total = $query->count();
        $page = min($page === false ? 1 : $page, max(1, (int) ceil($total / $perPage)));
        $rows = $query->orderBy('name', 'asc')->orderBy('id', 'asc')->forPage($page, $perPage)->get();

        return Response::json([
            'items' => array_map(self::item(...), $rows),
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'csrfToken' => csrf_token(),
        ], 200, self::NO_STORE);
    }

    public function create(Request $request): Response
    {
        return $this->write($request, fn (AuthenticatedUser $actor): Response => $this->save($request, $actor, null));
    }

    public function update(Request $request, string $id): Response
    {
        return $this->write($request, fn (AuthenticatedUser $actor): Response => $this->save($request, $actor, $id));
    }

    public function delete(Request $request, string $id): Response
    {
        return $this->write($request, function (AuthenticatedUser $actor) use ($request, $id): Response {
            $row = $this->expectedCategory($request, $id);
            if ($row instanceof Response) {
                return $row;
            }
            if (db()->table('page_publication_categories')->where('category_id', $id)->exists()
                || db()->table('page_draft_categories')->where('category_id', $id)->exists()
            ) {
                return Response::json([
                    'message' => 'Remove this category from publications and drafts before deleting it.',
                    'code' => 'category_in_use',
                ], 409, self::NO_STORE);
            }
            if (db()->table('publication_categories')->where('id', $id)->where('revision', $row['revision'])->delete() !== 1) {
                return WriteRevision::conflict();
            }
            $this->transactions->audit($actor->id, 'publications.category.delete', $id, []);

            return Response::json(['message' => 'Category deleted successfully.'], 200, self::NO_STORE);
        });
    }

    private function save(Request $request, AuthenticatedUser $actor, ?string $id): Response
    {
        $row = $id === null ? null : $this->expectedCategory($request, $id);
        if ($row instanceof Response) {
            return $row;
        }
        $name = $request->input('name');
        if (!is_string($name) || strlen($name) > 480 || preg_match('/\A[^\p{Cc}]{1,120}\z/u', $name) !== 1 || trim($name) === '') {
            return self::invalid('name', 'Enter a category name up to 120 characters.');
        }
        $slug = $request->input('slug');
        $slug = is_string($slug) && strlen($slug) <= 480 ? Page::normalizeSlug($slug) : '';
        if (!Page::validSlug($slug)) {
            return self::invalid('slug', 'Use a slug with lowercase Latin letters, numbers, and hyphens.');
        }

        if (db()->table('publication_categories')->where('slug', $slug)->where('id', '!=', $id ?? 0)->exists()) {
            return self::invalid('slug', 'This category slug is already in use.');
        }
        $table = db()->table('publication_categories');
        $values = ['name' => trim($name), 'slug' => $slug, 'revision' => (int) ($row['revision'] ?? 0) + 1];
        if ($row === null) {
            $newId = $table->insertGetId($values);
            $this->transactions->audit($actor->id, 'publications.category.create', (string) $newId, []);

            return Response::json(['item' => self::item(['id' => $newId] + $values)], 201, self::NO_STORE);
        }
        $id = (string) $row['id'];
        if ($table->where('id', $id)->where('revision', $row['revision'])->update($values) !== 1) {
            return WriteRevision::conflict();
        }
        $this->transactions->audit($actor->id, 'publications.category.update', $id, ['revision' => $values['revision']]);

        return Response::json(['item' => self::item(['id' => $id] + $values)], 200, self::NO_STORE);
    }

    /** @return array<string,mixed>|Response */
    private function expectedCategory(Request $request, string $id): array|Response
    {
        $revision = WriteRevision::expected($request);
        if ($revision === null) {
            return WriteRevision::required();
        }
        $row = db()->table('publication_categories')->where('id', $id)->first();
        if ($row === null) {
            return Response::json(['message' => 'Category not found.'], 404, self::NO_STORE);
        }

        return (int) $row['revision'] === $revision ? $row : WriteRevision::conflict();
    }

    /** @param callable(AuthenticatedUser): Response $operation */
    private function write(Request $request, callable $operation): Response
    {
        $origin = Ingress::authority(config('cms.origin'));
        if ($origin === null || Ingress::authority($request->header('Origin')) !== $origin) {
            return Response::json(['message' => 'You cannot make this change.'], 403, self::NO_STORE);
        }

        $response = $this->transactions->run(function () use ($operation): Response {
            $actor = $this->users->current(forceRefresh: true);
            if ($actor === null || $this->authorization->denies($actor, 'admin.access')
                || $this->authorization->denies($actor, self::MANAGE)
            ) {
                return Response::json(['message' => 'You cannot make this change.'], 403);
            }

            return $operation($actor);
        });

        return $response->withHeader('Cache-Control', 'private, no-store');
    }

    /**
     * @param array<string,mixed> $row
     * @return array{id: int, name: string, slug: string, revision: int}
     */
    private static function item(array $row): array
    {
        return ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'slug' => (string) $row['slug'],
            'revision' => (int) $row['revision']];
    }

    private static function invalid(string $field, string $message): Response
    {
        return Response::json(['message' => $message, 'errors' => [$field => [$message]]], 422, self::NO_STORE);
    }
}
