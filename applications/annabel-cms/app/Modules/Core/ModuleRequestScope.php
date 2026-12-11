<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Core;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Support\PublicHttpException;
use Codemonster\Http\Request;
use Codemonster\Http\Response;

/** @internal The active route is set only around dispatch and is cleared on every exit. */
final class ModuleRequestScope
{
    private ?ModuleDefinition $owner = null;
    /** @var array<string, mixed>|null */
    private ?array $route = null;

    public function __construct(private readonly ModuleManager $modules)
    {
    }

    public function handle(Request $request, callable $next, string $binding): Response
    {
        [$id, $name] = explode(':', $binding, 2);
        $module = $this->modules->definitions()[$id] ?? null;
        $route = $module?->metadata['server_routes'][$name] ?? null;
        if ($module === null || $module->schemaVersion !== 2 || !is_array($route) || $this->owner !== null) {
            throw new PublicHttpException(503, 'The module request is unavailable.');
        }
        $actualMethod = $request->getServerParams()['REQUEST_METHOD'] ?? $request->method();
        if ($actualMethod !== $route['method']) {
            return new Response('Method not allowed.', 405, ['Cache-Control' => 'private, no-store', 'Allow' => $route['method']]);
        }
        $this->owner = $module;
        $this->route = $route;
        try {
            $api = $route['surface'] === 'api';
            $response = $next($api ? $request->withHeader('Accept', 'application/json') : $request);
            if (!$response instanceof Response) {
                throw new PublicHttpException(500, 'The module returned an invalid response.');
            }

            return $api ? $response->header('Cache-Control', 'private, no-store') : $response;
        } catch (HttpException $error) {
            if ($route['surface'] !== 'api') {
                throw $error;
            }
            $message = $error->getStatusCode() >= 500 ? 'The module request is unavailable.' : $error->getMessage();

            return Response::json(
                ['message' => $message],
                $error->getStatusCode(),
                ['Cache-Control' => 'private, no-store'] + $error->getHeaders(),
            );
        } finally {
            $this->owner = null;
            $this->route = null;
        }
    }

    public function owner(?string $surface = null): ModuleDefinition
    {
        if ($this->owner === null || ($surface !== null && ($this->route['surface'] ?? null) !== $surface)) {
            throw new PublicHttpException(503, 'The module request is unavailable.');
        }

        return $this->owner;
    }

    public function public(): bool
    {
        return ($this->route['surface'] ?? null) === 'public';
    }

    /** @return array<string, mixed> */
    public function apiRoute(): array
    {
        return ($this->route['surface'] ?? null) === 'api' ? $this->route
            : throw new PublicHttpException(503, 'The module request is unavailable.');
    }
}
