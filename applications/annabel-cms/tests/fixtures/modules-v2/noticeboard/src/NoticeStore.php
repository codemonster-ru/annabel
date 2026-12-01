<?php

declare(strict_types=1);

namespace AnnabelExtension\Northstar\Noticeboard;

use Codemonster\Annabel\Http\Exceptions\HttpException;
use Codemonster\Cms\Modules\Auth\Contracts\AuthorizationInterface;
use Codemonster\Cms\Modules\Auth\Contracts\UserSessionInterface;
use Codemonster\Database\Contracts\ConnectionInterface;

final readonly class NoticeStore implements NoticeReader
{
    public function __construct(
        private ConnectionInterface $db,
        private UserSessionInterface $users,
        private AuthorizationInterface $authorization,
    ) {
    }

    /** @return array{revision: int, values: array{enabled: bool, heading: string, message: string, tone: string, contact_extension: int}} */
    public function read(): array
    {
        $row = $this->db->selectOne(
            'SELECT revision, enabled, heading, message, tone, contact_extension
             FROM m_northstar_noticeboard_options WHERE id = 1',
        );
        if ($row === null) {
            throw new \RuntimeException('noticeboard_seed_missing');
        }

        return [
            'revision' => (int) $row['revision'],
            'values' => [
                'enabled' => (bool) $row['enabled'], 'heading' => (string) $row['heading'],
                'message' => (string) $row['message'], 'tone' => (string) $row['tone'],
                'contact_extension' => (int) $row['contact_extension'],
            ],
        ];
    }

    public function visibleMessage(): ?string
    {
        $values = $this->read()['values'];

        return $values['enabled'] ? $values['message'] : null;
    }

    /**
     * @param array{enabled: bool, heading: string, message: string, tone: string, contact_extension: int} $values
     * @return array{revision: int, values: array{enabled: bool, heading: string, message: string, tone: string, contact_extension: int}}|null
     */
    public function save(int $expected, array $values): ?array
    {
        // The CMS POST adapter holds the S1 access transaction and the operation lock.
        // Refresh identity again at the service boundary before the guarded write.
        $actor = $this->users->current(forceRefresh: true);
        if ($actor === null) {
            throw new HttpException(401, 'Sign in again.');
        }
        if ($this->authorization->denies($actor, 'admin.access')
            || $this->authorization->denies($actor, 'northstar--noticeboard.write')
        ) {
            throw new HttpException(403, 'The operation is forbidden.');
        }
        $changed = $this->db->update(
            'UPDATE m_northstar_noticeboard_options
             SET revision = revision + 1, enabled = ?, heading = ?, message = ?, tone = ?, contact_extension = ?
             WHERE id = 1 AND revision = ? AND revision < 2147483647',
            [(int) $values['enabled'], $values['heading'], $values['message'], $values['tone'], $values['contact_extension'], $expected],
        );

        return $changed === 1 ? $this->read() : null;
    }
}
