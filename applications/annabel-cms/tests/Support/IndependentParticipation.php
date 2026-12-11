<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Support;

use Closure;
use Codemonster\Cms\Modules\Core\ModuleOperationLock;
use Codemonster\Cms\Support\Distribution\Participation\ParticipationContext;
use Codemonster\Cms\Support\Distribution\Participation\PolicySnapshot;
use Codemonster\Cms\Support\Distribution\Protocol\ProtectedTrustStore;
use RuntimeException;

final class IndependentParticipation
{
    /** @return array<string,string> */
    public static function prepare(string $sandbox): array
    {
        $fence = $sandbox . '/fence';
        $anchor = $sandbox . '/witness';
        foreach ([$fence . '/distribution-policy', $anchor, $sandbox . '/trust-state', $sandbox . '/trust-anchor'] as $directory) {
            if (!mkdir($directory, 0700, true)) {
                throw new RuntimeException('Unable to prepare the protected participation fixture.');
            }
        }
        if (file_put_contents($fence . '/operation.lock', '') === false || file_put_contents($fence . '/writers', "open\n") === false) {
            throw new RuntimeException('Unable to prepare the installation fence fixture.');
        }

        return [
            'CMS_EXTENSION_LIFECYCLE_DIR' => $fence,
            'CMS_EXTENSION_RELEASE_SHA256' => hash('sha256', 'independent fixture release'),
            'CMS_DISTRIBUTION_ANCHOR_DIR' => $anchor,
            'CMS_DISTRIBUTION_OPERATOR_UID' => (string) posix_geteuid(),
            'CMS_DISTRIBUTION_PROFILE_ID' => 'independent-fixture',
        ];
    }

    /**
     * @template T
     * @param array<string,string> $environment
     * @param Closure(ModuleOperationLock,string):T $ready
     * @return T
     */
    public static function provision(string $release, array $environment, Closure $ready): mixed
    {
        $sandbox = dirname($environment['CMS_EXTENSION_LIFECYCLE_DIR']);
        $previous = array_intersect_key($_ENV, $environment);
        $_ENV = $environment + $_ENV;
        try {
            $lock = new ModuleOperationLock($release, exclusive: true);
            $operation = bin2hex(random_bytes(16));
            $lock->closeWriters($operation);
            $context = ParticipationContext::read($release);
            $policy = PolicySnapshot::issue(
                (string) $context->site['id'],
                $context->profile,
                1,
                $context->scope('codemonster', 'fixture'),
                [],
                null,
            );
            $context->authority->provisionInitial($policy, $lock, new ProtectedTrustStore($sandbox . '/trust-state', $sandbox . '/trust-anchor'));

            return $ready($lock, $operation);
        } finally {
            $_ENV = array_diff_key($_ENV, $environment) + $previous;
        }
    }
}
