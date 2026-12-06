<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\AdminModules\Controllers;

use Codemonster\Cms\Modules\Admin\Contracts\AdminScreenRendererInterface;
use Codemonster\Cms\Modules\AdminModules\Services\AdminDistributionProjection;
use Codemonster\Cms\Modules\Auth\Contracts\AuthenticatedUser;
use Codemonster\Cms\Modules\Auth\Contracts\AuthorizationInterface;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Modules\Auth\Services\AccessTransaction;
use Codemonster\Cms\Support\Lifecycle\ExtensionLifecycleCoordinator;
use Codemonster\Http\Request;
use Codemonster\Http\Response;

final readonly class DistributionController
{
    private const HEADERS = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'];
    private const SCOPES = [
        'all' => 'system_updates.view',
        'component' => 'system_updates.view',
        'module' => 'modules.view',
        'theme' => 'themes.view',
        'licenses' => 'modules.manage',
    ];

    public function __construct(
        private AdminScreenRendererInterface $admin,
        private AdminDistributionProjection $projection,
        private UserSessionInterface $users,
        private AuthorizationInterface $authorization,
        private AccessTransaction $access,
    ) {
    }

    public function licenses(): Response
    {
        $actor = $this->users->current();
        if ($actor === null || !$this->permanent($actor)) {
            return new Response('Forbidden', 403, self::HEADERS);
        }

        return $this->admin->renderAuthenticated('admin.settings.licenses');
    }

    public function data(Request $request): Response
    {
        $scope = $request->query('scope', 'all');
        $focus = $request->query('target');
        $page = filter_var($request->query('page', 1), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_string($scope) || !isset(self::SCOPES[$scope]) || $page === false
            || ($focus !== null && (!is_string($focus) || preg_match('/\A[a-f0-9]{64}\z/D', $focus) !== 1))
        ) {
            return Response::json(['code' => 'distribution_view_invalid'], 422, self::HEADERS);
        }
        $actor = $this->users->current();
        if ($actor === null || !$this->authorization->allows($actor, self::SCOPES[$scope])) {
            return Response::json(['code' => 'forbidden'], 403, self::HEADERS);
        }

        $permanent = $this->permanent($actor);
        if ($scope === 'licenses' && !$permanent) {
            return Response::json(['code' => 'forbidden'], 403, self::HEADERS);
        }
        $summary = $scope === 'licenses' || !$permanent ? null : app(ExtensionLifecycleCoordinator::class)->activeSummary($actor);
        $data = $this->projection->read($scope, $page, [
            'module' => $this->authorization->allows($actor, 'modules.view'),
            'theme' => $this->authorization->allows($actor, 'themes.view'),
            'license' => $permanent,
            'manageModule' => $permanent && $summary === null,
            'manageTheme' => $permanent && $summary === null && $this->authorization->allows($actor, 'themes.activate'),
        ], $focus);

        return Response::json($data + ['operationPhase' => $summary['phase'] ?? null], 200, self::HEADERS);
    }

    private function permanent(AuthenticatedUser $actor): bool
    {
        return $actor->superadministrator && $this->authorization->allows($actor, 'modules.manage')
            && $this->access->hasPermanentAdministrator((int) $actor->id);
    }
}
