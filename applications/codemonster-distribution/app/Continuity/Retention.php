<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Continuity;

use Codemonster\Cms\Support\Distribution\Package\PackageFiles;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Psr\Clock\ClockInterface;
use stdClass;

final readonly class Retention
{
    public function __construct(private Journal $journal, private ClockInterface $clock)
    {
    }

    /** @return array{approvals:int,receipts:int,logs:int} */
    public function prune(string $auditDirectory): array
    {
        $now = $this->clock->now()->getTimestamp();
        $cutoff = $now - 30 * 86_400;
        $result = $this->journal->change('authorization', hash('sha256', 'retention:' . gmdate('Y-m-d', $now)), null,
            static function (stdClass $state) use ($cutoff, $now): Publication {
                if ($now < ($state->time->floor ?? 0)) {
                    throw new ProtocolError('clock_discrepancy');
                }
                $counts = ['approvals' => 0, 'receipts' => 0];
                foreach (get_object_vars($state->approvals) as $approval) {
                    if ($approval->state === 'pending' && $approval->deadline <= $cutoff) {
                        $approval->state = 'expired';
                        $counts['approvals']++;
                    }
                }
                foreach (get_object_vars($state->operations) as $entry) {
                    if ($entry->deadline <= $cutoff && $entry->bytes !== null) {
                        $entry->bytes = null;
                        $counts['receipts']++;
                    }
                }
                return new Publication($counts);
            });
        PackageFiles::directory($auditDirectory);
        $files = scandir($auditDirectory);
        if ($files === false) {
            throw new ProtocolError('audit_unavailable');
        }
        $result['logs'] = 0;
        foreach ($files as $file) {
            if (!preg_match('/\A(access|operation)-(\d{4}-\d{2}-\d{2})\.log\z/D', $file, $parts)) {
                continue;
            }
            $days = $parts[1] === 'access' ? 14 : 90;
            $date = strtotime($parts[2] . 'T00:00:00Z');
            if ($date === false || $parts[2] !== gmdate('Y-m-d', $date) || $parts[2] >= gmdate('Y-m-d', $now - $days * 86_400)) {
                continue;
            }
            $path = $auditDirectory . '/' . $file;
            PackageFiles::file($path);
            if (!unlink($path)) {
                throw new ProtocolError('audit_unavailable');
            }
            $result['logs']++;
        }
        return $result;
    }
}
