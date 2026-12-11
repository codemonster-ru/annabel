<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Core;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Auth\Contracts\AuthorizationInterface;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Services\AccessTransaction;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\FailureDiagnostics;
use Codemonster\Cms\Support\PublicHttpException;
use Codemonster\Cms\Support\StrictJson;
use Codemonster\Http\Request;
use Codemonster\Http\Response;
use Codemonster\Security\Csrf\CsrfTokenManager;
use RuntimeException;
use Throwable;

/** @internal Module JSON stays in the existing authenticated Admin profile. */
final readonly class ModuleApi
{
    public function __construct(
        private AccessTransaction $transactions,
        private AuthorizationInterface $authorization,
        private UserSessionInterface $users,
        private CsrfTokenManager $csrf,
        private ModuleRequestScope $scope,
    ) {
    }

    public function handle(Request $request, callable $next): Response
    {
        $module = $this->scope->owner('api');
        $route = $this->scope->apiRoute();
        $origin = config('cms.origin');
        $suppliedOrigin = $request->header('Origin');
        $settings = $module->metadata['settings'] ?? [];
        $schema = in_array($route['name'], $settings === [] ? [] : [$settings['read'], $settings['write']], true)
            ? $module->metadata['settings_schema'] : null;
        try {
            if ($request->method() !== 'POST') {
                if ($suppliedOrigin !== null && (!is_string($origin) || $origin === '' || $suppliedOrigin !== $origin)) {
                    return $this->error('module_origin_invalid', 403);
                }

                return $this->response($next($request), $schema);
            }
            if (!is_string($origin) || $origin === '' || $suppliedOrigin !== $origin) {
                return $this->error('module_origin_invalid', 403);
            }
            $token = $request->header('X-CSRF-TOKEN');
            if (!is_string($token) || $token === '' || !$this->csrf->validate($token)) {
                return $this->error('module_csrf_invalid', 419);
            }
            $generation = env('CMS_ASSET_GENERATION');
            if (!AssetRules::validDigest($generation) || $request->header('X-Annabel-Asset-Generation') !== $generation) {
                return $this->error('asset_generation_changed', 409);
            }
            if (strlen($request->body()) > ModuleIncomingRequest::MAX_BYTES) {
                return $this->error('module_body_limit', 413);
            }
            if (trim(explode(';', strtolower((string) $request->header('Content-Type')), 2)[0]) !== 'application/json') {
                return $this->error('module_content_type', 415);
            }
            try {
                $body = StrictJson::decode($request->body(), 8);
            } catch (RuntimeException) {
                return $this->error('module_input_invalid', 422);
            }
            if (property_exists($body, '_method')) {
                return $this->error('module_method_override', 422);
            }
            $input = get_object_vars($body);
            $expected = null;
            if ($schema !== null) {
                try {
                    $envelope = $schema->envelope($body, true);
                } catch (RuntimeException) {
                    return $this->error('module_input_invalid', 422);
                }
                $errors = [];
                foreach ($schema->invalidFields($envelope['values']) as $field) {
                    $errors[$field] = ['The submitted field value is invalid.'];
                }
                if ($errors !== []) {
                    return Response::json(['code' => 'module_input_invalid', 'errors' => $errors], 422, [
                        'Cache-Control' => 'private, no-store',
                    ]);
                }
                $expected = $envelope['revision'];
                $input = ['expected_revision' => $expected, 'values' => $envelope['values']];
            }
            $request = $request->withInput($input);

            return $this->transactions->run(function () use ($request, $next, $route, $schema, $expected): Response {
                $user = $this->users->current(forceRefresh: true);
                if ($user === null) {
                    return $this->error('module_unauthenticated', 401);
                }
                if ($this->authorization->denies($user, 'admin.access') || $this->authorization->denies($user, $route['permission'])) {
                    return $this->error('module_forbidden', 403);
                }

                return $this->response($next($request), $schema, $expected);
            });
        } catch (HttpException $error) {
            throw $error;
        } catch (Throwable $error) {
            $reference = bin2hex(random_bytes(8));
            FailureDiagnostics::record('Annabel module API', $reference, 500, $error, ['module' => $module->name]);

            return Response::json(['code' => 'module_request_failed'], 500, [
                'Cache-Control' => 'private, no-store', 'X-Annabel-Reference' => $reference,
            ]);
        }
    }

    private function response(mixed $response, ?ModuleSettingsSchema $schema, ?int $expected = null): Response
    {
        if (!$response instanceof Response || !str_starts_with(strtolower($response->getHeaderLine('Content-Type')), 'application/json')) {
            throw new PublicHttpException(500, 'The module returned an invalid response.');
        }
        if ($schema !== null && $response->getStatusCode() < 400) {
            try {
                $body = $response->getContent();
                if (strlen($body) > ModuleIncomingRequest::MAX_BYTES || $response->getStatusCode() !== 200) {
                    throw new RuntimeException('module_settings_response_invalid');
                }
                $envelope = $schema->envelope(StrictJson::decode($body, 8), false);
                if ($schema->invalidFields($envelope['values']) !== []
                    || ($expected !== null && $envelope['revision'] <= $expected)
                ) {
                    throw new RuntimeException('module_settings_response_invalid');
                }
            } catch (RuntimeException $error) {
                $reference = bin2hex(random_bytes(8));
                FailureDiagnostics::record('Annabel module settings response', $reference, 500, $error);
                throw new PublicHttpException(500, 'The module returned an invalid response.', ['X-Annabel-Reference' => $reference]);
            }
        }

        return $response->header('Cache-Control', 'private, no-store')
            ->withoutHeader('Access-Control-Allow-Origin')->withoutHeader('Access-Control-Allow-Credentials');
    }

    private function error(string $code, int $status): Response
    {
        return Response::json(['code' => $code], $status, ['Cache-Control' => 'private, no-store']);
    }
}
