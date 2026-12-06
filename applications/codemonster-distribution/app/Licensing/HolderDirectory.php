<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Licensing;

use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use Codemonster\Distribution\Continuity\Journal;
use Codemonster\Distribution\Continuity\Publication;
use stdClass;

final readonly class HolderDirectory
{
    public function __construct(private Journal $journal)
    {
    }

    public function register(string $holder, #[\SensitiveParameter] string $credential): void
    {
        Wire::identity($holder);
        $verifier = hash('sha256', Wire::digest($credential));
        $this->journal->change('authorization', hash('sha256', 'holder:' . $holder), null,
            static function (stdClass $state) use ($holder, $verifier): Publication {
                foreach (get_object_vars($state->holders) as $known => $existing) {
                    if ($known !== $holder && hash_equals($existing, $verifier)) {
                        throw new ProtocolError('conflict');
                    }
                }
                $known = $state->holders->$holder ?? $verifier;
                if (!hash_equals($known, $verifier)) {
                    throw new ProtocolError('conflict');
                }
                $state->holders->$holder = $verifier;

                return new Publication();
            });
    }

    public function identify(#[\SensitiveParameter] string $credential): string
    {
        $verifier = hash('sha256', Wire::digest($credential));

        return $this->journal->inspect(static function (stdClass $state) use ($verifier): string {
            $holder = null;
            foreach (get_object_vars($state->holders) as $id => $expected) {
                if (hash_equals($expected, $verifier)) {
                    $holder = (string) $id;
                }
            }

            return $holder ?? throw new ProtocolError('not_allowed');
        });
    }
}
