<?php

declare(strict_types=1);

namespace Codemonster\Cms\Modules\Core;

use Codemonster\Cms\Modules\Admin\Services\AdminShellRenderer;
use Codemonster\Cms\Modules\Auth\Contracts\AuthorizationInterface;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Cms\Support\Assets\AssetRenderer;
use Codemonster\Cms\Support\InterfaceLocale;
use Codemonster\Cms\Support\PublicHttpException;
use Codemonster\Http\Response;

/** @internal Projects the admitted screen into the release-owned Admin shell. */
final readonly class ModuleSettingsScreen
{
    public function __construct(
        private ModuleRequestScope $request,
        private AdminShellRenderer $shell,
        private UserSessionInterface $users,
        private AuthorizationInterface $authorization,
    ) {
    }

    public function show(): Response
    {
        $module = $this->request->owner('admin');
        $settings = $module->metadata['settings'];
        $schema = $module->metadata['settings_schema'];
        $routes = $module->metadata['server_routes'];
        $user = $this->users->current();
        $locale = InterfaceLocale::admin($user?->adminLocale);
        $descriptor = [
            'read' => router()->route($settings['read']),
            'fields' => $schema->fields($module, $locale),
        ];
        if ($user !== null && $this->authorization->allows($user, $routes[$settings['write']]['permission'])) {
            $descriptor['write'] = router()->route($settings['write']);
        }
        if (strlen(AssetRenderer::bootJson($descriptor)) > ModuleIncomingRequest::MAX_BYTES) {
            throw new PublicHttpException(503, 'The module settings screen is unavailable.');
        }

        return $this->shell->render(true, 'admin.module-settings', [
            'navigationValue' => $settings['navigation'],
            'pageTitle' => ModuleTranslations::get($module, $locale, $settings['title_key']),
            'moduleSettings' => $descriptor,
        ]);
    }
}
