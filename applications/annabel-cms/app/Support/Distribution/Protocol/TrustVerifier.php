<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

use stdClass;

/** Internal checks of pinned roots, rotation quorums and current delegated signatures. */
final class TrustVerifier
{
    /** @param array{sha256: string, bytes: int} $pin */
    public static function bootstrap(Envelope $root, array $pin, int $now): void
    {
        if (!$root->type->isRoot() || !$root->matchesReference($pin)) {
            throw new ProtocolError('root_pin_mismatch');
        }

        DecisionClock::requireIssued($root, $now);
        self::rootQuorums($root, $root);
    }

    public static function rotate(Envelope $old, Envelope $next, int $now): void
    {
        if (!$old->type->isRoot() || $old->type !== $next->type
            || $next->signed->rootVersion !== $old->signed->rootVersion + 1
            || $next->signed->epoch < $old->signed->epoch || $next->signed->epoch > $old->signed->epoch + 1
            || $next->issuedAt < $old->issuedAt
        ) {
            throw new ProtocolError('root_transition_invalid');
        }

        // Expired roots can establish a historical transition. The keys must
        // have been valid at the successor's signed issue instant.
        DecisionClock::requireIssued($next, $now);
        self::rootQuorums($old, $next);
    }

    public static function leaf(Envelope $root, Envelope $document, int $now): int
    {
        if (!$root->type->isRoot() || $document->type->isRoot() || $document->type === DocumentType::Request
            || $root->type->isDistribution() !== $document->type->isDistribution()
            || $document->signed->epoch !== $root->signed->epoch
        ) {
            throw new ProtocolError('trust_scope_mismatch');
        }

        DecisionClock::requireCurrent($root, $now);
        DecisionClock::requireCurrent($document, $now);
        $kid = array_key_first($document->signatures);
        $role = $document->type->role();
        $key = self::roleKeys($root, $role)[$kid] ?? null;
        if ($key === null || !self::validAt($key, $document->issuedAt) || !self::validAt($key, $now)
            || !$document->verifies($kid, Wire::base64($key->publicKey, 32))
        ) {
            throw new ProtocolError('untrusted_document_signature');
        }

        return min($root->expiresAt, $document->expiresAt, Wire::utc($key->notAfter));
    }

    /** @return array<string, string> */
    public static function bindings(Envelope $root): array
    {
        $result = [];
        foreach ($root->signed->roles as $role => $definition) {
            foreach ($definition->kids as $kid) {
                $result[$kid] = $root->type->value . '/' . $role;
            }
        }

        return $result;
    }

    private static function rootQuorums(Envelope $old, Envelope $next): void
    {
        $oldKeys = self::roleKeys($old, 'root');
        $newKeys = self::roleKeys($next, 'root');
        $oldValid = $newValid = 0;
        foreach ($next->signatures as $kid => $_signature) {
            $oldKey = $oldKeys[$kid] ?? null;
            $newKey = $newKeys[$kid] ?? null;
            $validOld = $oldKey !== null && self::validAt($oldKey, $next->issuedAt);
            $validNew = $newKey !== null && self::validAt($newKey, $next->issuedAt);
            if ((!$validOld && !$validNew)
                || !$next->verifies($kid, Wire::base64(($newKey ?? $oldKey)->publicKey, 32))
            ) {
                throw new ProtocolError('untrusted_root_signature');
            }

            $oldValid += (int) $validOld;
            $newValid += (int) $validNew;
        }

        if ($oldValid < $old->signed->roles->root->threshold || $newValid < $next->signed->roles->root->threshold) {
            throw new ProtocolError('root_quorum_not_met');
        }
    }

    /** @return array<string, stdClass> */
    private static function roleKeys(Envelope $root, string $role): array
    {
        $kids = $root->signed->roles->$role->kids;
        $keys = [];
        foreach ($root->signed->keys as $key) {
            if (in_array($key->kid, $kids, true)) {
                $keys[$key->kid] = $key;
            }
        }

        return $keys;
    }

    private static function validAt(stdClass $key, int $instant): bool
    {
        return Wire::utc($key->notBefore) <= $instant && $instant < Wire::utc($key->notAfter);
    }
}
