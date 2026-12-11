<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

final class LicenseFloors
{
    /** @param array<string, mixed> $state */
    public static function observeActivation(array &$state, Envelope $request, Envelope $response, Envelope $grant, Envelope $status): void
    {
        $licenseId = $response->signed->licenseId;
        $previous = $state['licenses'][$licenseId] ?? null;
        $receipt = ['id' => $request->signed->requestId, 'request' => $request->sha256, 'response' => $response->sha256];
        $oldReceipt = $previous['response'] ?? null;
        if ($oldReceipt !== null && $oldReceipt['id'] === $receipt['id'] && $oldReceipt !== $receipt) {
            throw new ProtocolError('activation_response_mismatch');
        }
        if ($oldReceipt !== $receipt && $request->signed->action === 'renew'
            && $grant->signed->grantSerial <= ($previous['grant']['serial'] ?? 0)
        ) {
            throw new ProtocolError('license_floor_conflict');
        }

        self::observe($state, $grant);
        self::observe($state, $status);
        $state['licenses'][$licenseId]['response'] = $receipt;
    }

    /** @param array<string, mixed> $state */
    public static function observe(array &$state, Envelope $document): void
    {
        $signed = $document->signed;
        $id = $signed->licenseId;
        $record = $state['licenses'][$id] ?? [
            'productId' => $signed->productId, 'activationId' => $signed->activationId,
            'generation' => 0, 'installationId' => $signed->installationId,
            'grant' => null, 'status' => null, 'response' => null, 'terminal' => [], 'revoked' => false,
        ];

        if ($record['productId'] !== $signed->productId || $record['activationId'] !== $signed->activationId) {
            throw new ProtocolError('license_binding_mismatch');
        }
        if ($signed->activationGeneration < $record['generation']) {
            throw new ProtocolError('license_floor_conflict');
        }
        if ($signed->activationGeneration > $record['generation']) {
            $record['generation'] = $signed->activationGeneration;
            $record['installationId'] = $signed->installationId;
        } elseif ($record['installationId'] !== $signed->installationId) {
            throw new ProtocolError('license_binding_mismatch');
        }

        if ($document->type === DocumentType::Grant) {
            if ($record['revoked'] || isset($record['terminal'][$record['generation']])) {
                throw new ProtocolError('license_terminal');
            }

            $grant = ['serial' => $signed->grantSerial, 'generation' => $signed->activationGeneration, 'sha256' => $document->sha256];
            self::forward($grant, $record['grant'], 'serial');
            if ($signed->grantSerial < ($record['status']['serial'] ?? 0)) {
                throw new ProtocolError('license_floor_conflict');
            }

            $record['grant'] = $grant;
        } else {
            $terminal = in_array($signed->state, ['revoked', 'deactivated', 'transferred'], true);
            if (!$terminal && ($record['revoked'] || isset($record['terminal'][$record['generation']]))) {
                throw new ProtocolError('license_terminal');
            }

            $status = [
                'sequence' => $signed->statusSequence, 'serial' => $signed->grantSerial,
                'generation' => $signed->activationGeneration, 'sha256' => $document->sha256,
            ];
            self::forward($status, $record['status'], 'sequence');
            if ($signed->grantSerial < max($record['grant']['serial'] ?? 0, $record['status']['serial'] ?? 0)) {
                throw new ProtocolError('license_floor_conflict');
            }

            if ($terminal) {
                $record['terminal'][$record['generation']] ??= ['sha256' => $document->sha256, 'state' => $signed->state];
                $record['revoked'] = $record['revoked'] || $signed->revocationScope === 'license';
            }

            $record['status'] = $status;
        }

        $state['licenses'][$id] = $record;
    }

    /**
     * @param array<string, int|string> $next
     * @param array<string, int|string>|null $old
     */
    private static function forward(array $next, ?array $old, string $counter): void
    {
        if ($old !== null && (
            $next[$counter] < $old[$counter]
            || ($next[$counter] === $old[$counter] && $next['sha256'] !== $old['sha256'])
        )) {
            throw new ProtocolError('license_floor_conflict');
        }
    }
}
