<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Themes;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Auth\Services\AccessTransaction;
use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleManager;
use Codemonster\Cms\Support\Distribution\Participation\ParticipationContext;

final readonly class ThemeAdministration
{
    public function __construct(
        private ThemeAuthority $authority,
        private AccessTransaction $transaction,
        private ThemeDeployment $deployment,
        private ThemeState $state,
    ) {
    }

    /**
     * @param array<string,mixed> $target
     * @param array<string,mixed> $settings
     * @param \Closure():void|null $beforeTransition
     * @param \Closure():void|null $afterTransition
     */
    public function write(
        string $action,
        array $target,
        int $expected,
        int $settingsRevision,
        array $settings = [],
        ?int $restoreRevision = null,
        ?\Closure $beforeTransition = null,
        ?\Closure $afterTransition = null,
        ?string $correlation = null,
    ): void {
        $activating = $action === 'activate';
        $permission = $activating ? 'themes.activate' : 'themes.settings.update';
        $this->authority->actor($permission, $activating);
        $deployment = $this->deployment->snapshot();
        $theme = $this->deployment->target($deployment, $target['id'], $target['version'], $target['digest']);
        $generation = $deployment['catalogue']->generation;
        if ($target['generation'] !== $generation) {
            $this->conflict();
        }
        $normalized = match ($action) {
            'save' => ThemeSettings::values($theme['schema'], $settings),
            'reset' => ThemeSettings::values($theme['schema'], []),
            'activate', 'restore' => null,
            default => throw new HttpException(422),
        };
        $this->transaction->run(function () use (
            $permission,
            $activating,
            $theme,
            $generation,
            $expected,
            $settingsRevision,
            $action,
            $normalized,
            $restoreRevision,
            $beforeTransition,
            $afterTransition,
            $correlation,
        ): void {
            $actor = $this->authority->actor($permission, $activating);
            $current = $this->state->lock();
            if ((int) $current['activation_revision'] !== $expected || $current['asset_generation'] !== $generation) {
                $this->conflict();
            }
            $latest = $this->state->snapshot($theme);
            $revision = (int) ($latest['revision'] ?? 0);
            if ($revision !== $settingsRevision) {
                $this->conflict();
            }
            $active = $current['theme_id'] === $theme['id'] && $current['artifact_digest'] === $theme['digest'];
            if ($restoreRevision !== null) {
                $original = $this->state->snapshot($theme, $restoreRevision);
                if ($original === null) {
                    throw new HttpException(422, 'The settings revision is unavailable.');
                }
                $values = $this->state->values($theme, $original);
            } else {
                $values = $normalized ?? $this->state->values($theme, $latest);
            }
            if ($action === 'restore' && $restoreRevision === null) {
                throw new HttpException(422, 'A settings revision is required.');
            }
            $this->deployment->recheckGeneration($generation);
            if ($active && $activating && $restoreRevision === null && (int) $current['settings_revision'] === $revision) {
                return;
            }
            if ($activating) {
                if (!app(ModuleManager::class)->hasExclusiveLock()) {
                    $this->conflict();
                }
                try {
                    ParticipationContext::observe(base_path(), 'theme', $theme['id'], $theme['version'], $theme['digest'], right: 'activate');
                } catch (ModuleBootFailure $error) {
                    throw new HttpException(409, 'Reload the operation preview before continuing.', [
                        'X-Annabel-Error-Code' => $error->getMessage(), 'Cache-Control' => 'private, no-store',
                    ]);
                }
            }
            if ($beforeTransition !== null) {
                $beforeTransition();
            }
            if (!$activating || $revision === 0 || $restoreRevision !== null) {
                $this->state->save(db(), $theme, ++$revision, $values);
            }
            $next = $this->state->selection($theme, $generation, $revision, $expected + 1);
            if ($activating || $active) {
                $this->state->compareAndSet($expected, $next);
            }
            $this->transaction->audit($actor->id, 'theme.' . $action, 'theme:' . $theme['id'], [
                'before' => array_intersect_key($current, $next),
                'after' => ($activating || $active) ? $next : array_replace(array_intersect_key($current, $next), [
                    'settings_target_id' => $theme['id'], 'settings_target_digest' => $theme['digest'], 'target_revision' => $revision,
                ]),
                'reference' => $correlation ?? bin2hex(random_bytes(8)),
            ]);
            if ($afterTransition !== null) {
                $afterTransition();
            }
        });
    }

    private function conflict(): never
    {
        throw new HttpException(409, 'The theme state changed. Reload it before saving.', [
            'X-Annabel-Error-Code' => 'revision_conflict',
        ]);
    }
}
