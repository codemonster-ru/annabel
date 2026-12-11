<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Participation;

use Closure;
use Codemonster\Annabel\Application;
use Codemonster\Cms\Modules\Core\ModuleBootFailure;
use Codemonster\Cms\Modules\Core\ModuleDefinition;
use Codemonster\Cms\Support\Distribution\Licensing\LicenseProjection;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Installation\InstallationJournal;
use Codemonster\Cms\Support\Installation\InstallationState;
use Codemonster\Cms\Support\Lifecycle\DeploymentSnapshot;
use Codemonster\Cms\Support\Lifecycle\DeploymentTransition;
use Codemonster\DateTime\SystemClock;
use stdClass;

final readonly class ParticipationContext
{
    /** @param array<string,mixed> $site
     * @param array<string,mixed> $qualification
     * @param Closure(): LicenseProjection $licenses
     */
    private function __construct(
        public ParticipationAuthority $authority,
        public array $site,
        public string $profile,
        private string $deploymentAuthority,
        private array $qualification,
        private Closure $licenses,
    ) {
    }

    public static function read(string $base): self
    {
        $site = (new InstallationState($base . '/storage/app/setup/installed.json'))->data();
        if (($site['phase'] ?? null) !== 'installed' || ($site['legacy'] ?? false)) {
            throw new ModuleBootFailure('participation_installation_unconfirmed');
        }
        $lifecycle = env('CMS_EXTENSION_LIFECYCLE_DIR');
        $anchor = env('CMS_DISTRIBUTION_ANCHOR_DIR');
        $operator = env('CMS_DISTRIBUTION_OPERATOR_UID');
        $profile = env('CMS_DISTRIBUTION_PROFILE_ID');
        if (!is_string($lifecycle) || !is_string($anchor) || !is_string($profile)
            || !preg_match('/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*\z/D', $profile) || strlen($profile) > 32
            || (!is_string($operator) && !is_int($operator)) || !preg_match('/\A[0-9]{1,9}\z/D', (string) $operator)
            || str_starts_with($anchor . '/', $lifecycle . '/') || str_starts_with($lifecycle . '/', $anchor . '/')
            || str_starts_with($anchor . '/', $base . '/')
        ) {
            throw new ModuleBootFailure('participation_unavailable');
        }

        $config = require $base . '/config/cms.php';
        $qualification = Qualification::deployment($base, $config['version'], env('CMS_EXTENSION_RELEASE_SHA256'), $profile);
        $deployment = hash('sha256', (new EnvelopeCodec())->encode((object) [
            'installation' => $site['id'], 'database' => DeploymentSnapshot::database($site), 'profile' => $profile,
            'release' => $qualification['releaseSha256'],
        ]));
        $licenses = static function () use ($base, $lifecycle, $anchor, $operator, $site, $profile): LicenseProjection {
            try {
                $confirmed = Application::isInitialized() ? InstallationJournal::matchesRuntime($site)
                    : InstallationJournal::matchesDeployment($site, require $base . '/config/database.php');
            } catch (\Throwable) {
                $confirmed = false;
            }
            if (!$confirmed) {
                throw new ModuleBootFailure('license_installation_unconfirmed');
            }

            return new LicenseProjection(
                new AuthorityFiles($lifecycle . '/distribution-licensing', (int) $operator),
                new AuthorityFiles($anchor . '/licensing', (int) $operator),
                $site['id'],
                $profile,
                new SystemClock(),
            );
        };

        return new self(
            new ParticipationAuthority(
                new AuthorityFiles($lifecycle . '/distribution-policy', (int) $operator),
                new AuthorityFiles($anchor, (int) $operator),
                $site['id'],
                $profile,
                $deployment,
                $qualification,
                $licenses,
            ),
            $site,
            $profile,
            $deployment,
            $qualification,
            $licenses,
        );
    }

    public function licensing(): LicenseProjection
    {
        return ($this->licenses)();
    }

    public function scope(string $publisher, string $repository): stdClass
    {
        return (object) [
            'publisherId' => $publisher, 'repositoryId' => $repository,
            'deploymentAuthority' => $this->deploymentAuthority, 'qualification' => (object) $this->qualification,
        ];
    }

    /** @return array{policyGeneration:int,receiptSha256:?string,targetRef:?string,deadline:?int} */
    public static function module(string $base, ModuleDefinition $module, string $right = 'install'): array
    {
        return self::observe(
            $base,
            'module',
            $module->name,
            $module->version,
            $module->digest ?? throw new ModuleBootFailure('participation_target_unknown'),
            right: $right,
        );
    }

    public static function transition(string $base, DeploymentTransition $transition): void
    {
        $pins = $transition->description();
        $owner = $pins['target']['owner'];
        self::observe($base, 'module', $pins['module'], $owner['version'], $owner['digest']);
        self::observe($base, 'module', $pins['module'], $owner['version'], $owner['digest'], right: 'activate');
        $theme = $pins['target']['theme'];
        if ($theme['digest'] !== $pins['source']['theme']['digest'] || $theme['version'] !== $pins['source']['theme']['version']) {
            self::observe($base, 'theme', $theme['id'], $theme['version'], $theme['digest'], right: 'activate');
        }
    }

    public static function checkWithdrawal(string $base, string $kind, string $id, string $version, string $digest): void
    {
        try {
            $policy = self::read($base)->authority->latestForRecovery();
        } catch (ModuleBootFailure) {
            // Recoverability comes from the already-mutated, exact journal attempt.
            return;
        }
        if ($policy->withdrawn($kind, $id, $version, $digest)) {
            throw new ModuleBootFailure('distribution_withdrawal_operator_review');
        }
    }

    /** @return array{policyGeneration:int,receiptSha256:?string,targetRef:?string,deadline:?int} */
    public static function observe(string $base, string $kind, string $id, string $version, string $digest, ?string $subtree = null, string $right = 'install'): array
    {
        return self::read($base)->authority->requireTarget(
            $kind,
            $id,
            $version,
            $digest,
            (new SystemClock())->now()->getTimestamp(),
            $subtree,
            $right,
        );
    }
}
