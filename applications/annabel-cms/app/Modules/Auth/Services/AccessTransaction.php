<?php

namespace Codemonster\Cms\Modules\Auth\Services;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Support\PublicHttpException;
use Codemonster\Database\Contracts\ConnectionInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

final class AccessTransaction
{
    public function __construct(
        private ClockInterface $clock,
        private PermissionRegistry $permissions,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @template T
     * @param callable(int): T $operation
     * @return T
     */
    public function run(callable $operation, bool $requireExistingAdministrator = true): mixed
    {
        $connection = db();

        try {
            return $connection->transaction(function (ConnectionInterface $db) use ($operation, $requireExistingAdministrator): mixed {
                $system = $db->selectOne('SELECT id, code, is_active, active_from, active_until FROM roles WHERE code = ? FOR UPDATE', [AccessState::SYSTEM_ROLE]);
                if ($system === null || $system['code'] !== AccessState::SYSTEM_ROLE) {
                    throw new PublicHttpException(503, 'The system role is unavailable.');
                }
                if ($requireExistingAdministrator && !$this->hasPermanentAdministrator()) {
                    throw new PublicHttpException(503, 'Administrator recovery is required.');
                }

                $this->permissions->refresh();
                $result = $operation((int) $system['id']);
                if (!$this->hasPermanentAdministrator()) {
                    throw new HttpException(409, 'At least one permanent superadministrator must remain.', [
                        'X-Annabel-Error-Code' => 'last_permanent_superadministrator',
                    ]);
                }

                return $result;
            });
        } catch (HttpException $exception) {
            if (in_array($exception->getStatusCode(), [403, 409], true)) {
                $this->logger->notice('CMS access change denied.', ['status' => $exception->getStatusCode()]);
            }
            throw $exception;
        }
    }

    public function hasPermanentAdministrator(?int $userId = null): bool
    {
        $rows = db()->select(
            'SELECT roles.code, users.password FROM users JOIN role_user ON role_user.user_id = users.id
             JOIN roles ON roles.id = role_user.role_id
             WHERE roles.code = ? AND roles.is_active = 1 AND roles.active_from IS NULL AND roles.active_until IS NULL
               AND role_user.active_from IS NULL AND role_user.active_until IS NULL
               AND users.is_active = 1 AND users.active_from IS NULL AND users.active_until IS NULL
               AND users.temporary_password = 0 AND users.auth_version > 0'
                . ($userId === null ? '' : ' AND users.id = ?'),
            $userId === null ? [AccessState::SYSTEM_ROLE] : [AccessState::SYSTEM_ROLE, $userId],
        );
        foreach ($rows as $row) {
            if ($row['code'] === AccessState::SYSTEM_ROLE && is_string($row['password']) && password_get_info($row['password'])['algo'] !== null) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $changes */
    public function audit(int|string $actor, string $action, string $target, array $changes): void
    {
        if (!db()->table('access_audit')->insert([
            'actor' => (string) $actor,
            'action' => $action,
            'target' => $target,
            'changes' => json_encode($changes, JSON_THROW_ON_ERROR),
            'created_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ])) {
            throw new \RuntimeException('Unable to record the access change.');
        }
    }
}
