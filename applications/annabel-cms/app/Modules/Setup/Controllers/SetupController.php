<?php

namespace Codemonster\Cms\Modules\Setup\Controllers;

use Codemonster\Cms\Modules\Setup\Services\CmsInstaller;

use Codemonster\Cms\Modules\Setup\Services\OperatorAuthorization;
use Codemonster\Cms\Modules\Setup\Services\SetupAssetManager;
use Codemonster\Cms\Modules\Setup\Services\SystemRequirements;
use Codemonster\Cms\Support\Assets\AssetFailure;
use Codemonster\Cms\Support\Assets\AssetRuntime;
use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\Cms\Support\Installation\SetupFailure;
use Codemonster\Cms\Support\InterfaceLocale;
use Codemonster\Http\Request;
use Codemonster\Http\Response;
use Codemonster\Security\Csrf\CsrfTokenManager;
use Codemonster\View\View;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class SetupController
{
    public function __construct(
        private InstallationState $state,
        private OperatorAuthorization $authorization,
        private CsrfTokenManager $csrf,
        private SetupAssetManager $assets,
        private SystemRequirements $requirements,
        private CmsInstaller $installer,
        private View $view,
        private LoggerInterface $logger,
    ) {
    }

    public function index(Request $request): Response
    {
        return $this->respond($request, function () use ($request): Response {
            $this->authorization->permission();

            return new Response($this->view->render('setup::app', [
                'boot' => [
                    'csrfToken' => $this->csrf->token(),
                    'interfaceLocale' => InterfaceLocale::setup($request->getCookieParams()['annabel-setup-locale'] ?? null),
                ],
                'assets' => $this->assets->tags(),
            ]), 200, AssetRuntime::SHELL_HEADERS);
        });
    }

    public function authorize(Request $request): Response
    {
        return $this->respond($request, fn (): Response => Response::json([
            'csrfToken' => $this->authorization->redeem($request->input('token'), $request->ip()),
        ]));
    }

    public function status(Request $request): Response
    {
        return $this->respond($request, function (): Response {
            $permission = $this->authorization->requireOperator();

            return Response::json($this->installer->status() + ['target' => $permission['target']]);
        });
    }

    public function requirements(Request $request): Response
    {
        return $this->respond($request, function (): Response {
            $this->authorization->requireOperator();

            return Response::json($this->requirements->report());
        });
    }

    public function database(Request $request): Response
    {
        return $this->respond($request, fn (): Response => $this->state->locked(function () use ($request): Response {
            $permission = $this->authorization->requireOperator();
            $this->installer->check($permission['target'], $this->databaseInput($request));

            return Response::json(['ready' => true]);
        }));
    }

    public function install(Request $request): Response
    {
        return $this->respond($request, function () use ($request): Response {
            $permission = $this->authorization->requireOperator();
            if ($request->input('license_accepted') !== true) {
                throw new SetupFailure('license_required', 422);
            }
            if (!$this->requirements->report()['passed']) {
                throw new SetupFailure('requirements_failed', 422);
            }

            return Response::json($this->installer->start($permission['target'], $this->databaseInput($request), $permission['generation'], function () use ($permission): void {
                if ($this->authorization->requireOperator() !== $permission) {
                    throw new SetupFailure('authorization_required', 401);
                }
            }));
        });
    }

    public function advance(Request $request): Response
    {
        return $this->respond($request, function () use ($request): Response {
            $this->authorization->requireOperator();
            $id = $request->input('installation_id');
            $revision = $request->input('revision');
            $password = $request->input('admin_password');
            if (!is_string($id) || !is_int($revision)) {
                throw new SetupFailure('stale_state');
            }
            if ($password !== $request->input('admin_password_confirmation')) {
                throw new SetupFailure('administrator_invalid', 422);
            }
            $status = $this->installer->advance($id, $revision, [
                'username' => $request->input('admin_username'),
                'email' => $request->input('admin_email'),
                'password' => $password,
            ], fn (): array => $this->authorization->requireOperator());
            if ($status['state'] === 'installed') {
                $this->authorization->revokeSession();
                $status['redirect'] = '/admin/login';
            }

            return Response::json($status);
        });
    }

    /** @return array{username:mixed,password:mixed} */
    private function databaseInput(Request $request): array
    {
        foreach (['db_host', 'db_port', 'db_database'] as $field) {
            if ($request->input($field) !== null) {
                throw new SetupFailure('database_target_invalid', 422);
            }
        }

        return ['username' => $request->input('db_username'), 'password' => $request->input('db_password')];
    }

    /** @param callable(): Response $operation */
    private function respond(Request $request, callable $operation): Response
    {
        try {
            $this->authorization->checkRequest($request);

            return $operation();
        } catch (AssetFailure $failure) {
            return AssetRuntime::failure($failure, AssetRuntime::SHELL_HEADERS);
        } catch (SetupFailure $error) {
            return Response::json(['code' => $error->reason], $error->status);
        } catch (\Throwable) {
            $reference = bin2hex(random_bytes(8));
            $this->reportFailure($reference);

            return Response::json(['code' => 'operation_failed', 'reference' => $reference], 503);
        }
    }

    private function reportFailure(string $reference): void
    {
        $message = 'CMS installation operation failed.';
        if ($this->logger::class !== NullLogger::class) {
            try {
                $this->logger->error($message, ['reference' => $reference]);

                return;
            } catch (\Throwable) {
                // Try the existing PHP diagnostics channel.
            }
        }

        try {
            error_log($message . ' Reference: ' . $reference);
        } catch (\Throwable) {
            // Unavailable diagnostics must not replace the setup response.
        }
    }
}
