<?php

namespace Codemonster\Cms\Modules\Admin\Middleware;

use Codemonster\Cms\Modules\Auth\Contracts\AuthorizationInterface;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Services\AccessState;
use Codemonster\Cms\Modules\Auth\Services\AccessTransaction;
use Codemonster\Cms\Support\Assets\AssetRules;
use Codemonster\Cms\Support\PublicHttpException;
use Codemonster\Database\Exceptions\QueryException;
use Codemonster\Http\Request;
use Codemonster\Http\Response;

class RequirePermission
{
    public function __construct(
        private UserSessionInterface $users,
        private AuthorizationInterface $authorization,
        private AccessTransaction $transaction,
    ) {
    }

    public function handle(Request $request, callable $next, ?string $permission = null): Response
    {
        if (!is_string($permission) || trim($permission) === '') {
            throw new \InvalidArgumentException('Authorization permission is required.');
        }

        $permissions = array_values(array_filter(
            array_map('trim', explode(',', $permission)),
            static fn (string $item): bool => $item !== '',
        ));

        try {
            $user = $this->users->current(true);
            if ($user !== null && $user->authVersion > 0 && !$this->transaction->hasPermanentAdministrator()) {
                throw new PublicHttpException(503, 'Administrator recovery is required.');
            }
        } catch (QueryException) {
            throw new PublicHttpException(503, 'Authorization is unavailable.');
        }

        if ($user === null) {
            return $request->wantsJson()
                ? Response::json(['message' => 'Unauthenticated'], 401)
                : Response::redirect('/admin/login');
        }

        if ($user->temporaryPassword && !$request->wantsJson()) {
            return Response::redirect('/admin/password');
        }
        if ($this->authorization->denies($user, AccessState::PANEL)) {
            return $request->wantsJson()
                ? Response::json(['message' => 'Forbidden'], 403)
                : new Response('Forbidden', 403);
        }
        $allowed = false;

        foreach ($permissions as $item) {
            if ($this->authorization->allows($user, $item)) {
                $allowed = true;
                break;
            }
        }

        if (!$allowed) {
            return $request->wantsJson()
                ? Response::json(['message' => 'Forbidden'], 403)
                : new Response('Forbidden', 403);
        }

        $generation = env('CMS_ASSET_GENERATION');
        $clientGeneration = $request->header('X-Annabel-Asset-Generation');
        if ($request->wantsJson() && !in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)
            && AssetRules::validDigest($generation) && AssetRules::validDigest($clientGeneration)
            && $generation !== $clientGeneration) {
            return Response::json(['code' => 'asset_generation_changed'], 409, ['Cache-Control' => 'private, no-store']);
        }

        $response = $next($request);

        return $response instanceof Response
            ? $response
            : new Response((string) $response);
    }
}
