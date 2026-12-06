<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

final readonly class DistributionFloors
{
    public function __construct(private EnvelopeCodec $codec)
    {
    }

    /** @param array<string, mixed> $state */
    public function observeFreshness(array &$state, Envelope $freshness, Envelope $root, int $deadline): void
    {
        if ($freshness->signed->rootVersion !== $root->signed->rootVersion || $freshness->expiresAt > $deadline) {
            throw new ProtocolError('freshness_authority_mismatch');
        }

        $stamp = self::stamp($freshness);
        self::forward($stamp, $state['freshness']['stamp'] ?? null);

        $ref = $freshness->signed->catalogue;
        $expected = ['epoch' => $freshness->signed->epoch, 'sequence' => $ref->sequence, 'sha256' => $ref->sha256, 'bytes' => $ref->bytes];
        self::forward($expected, $state['freshness']['catalogue'] ?? null);
        self::forward($expected, $state['catalogue']);

        $state['freshness'] = ['stamp' => $stamp, 'catalogue' => $expected];
    }

    /** @param array<string, mixed> $state */
    public function observeCatalogue(array &$state, Envelope $catalogue, Envelope $freshness): void
    {
        $stamp = self::stamp($catalogue);
        $expected = $state['freshness'] ?? null;
        if ($expected === null || $expected['stamp'] !== self::stamp($freshness)
            || $expected['catalogue'] !== $stamp
            || $catalogue->issuedAt > $freshness->issuedAt || $freshness->expiresAt > $catalogue->expiresAt
        ) {
            throw new ProtocolError('catalogue_reference_mismatch');
        }

        self::forward($stamp, $state['catalogue']);

        $history = [];
        $products = [];
        $extensions = [];
        $carriers = [];
        foreach ($catalogue->signed->releases as $release) {
            $target = $release->target;
            $product = $target->productId;
            $extension = $target->extension->kind . '/' . $target->extension->id;
            $carrier = $target->owner?->id;
            $binding = [$extension, $carrier];
            if (($products[$product] ?? $binding) !== $binding || ($extensions[$extension] ?? $product) !== $product
                || ($carrier !== null && ($carriers[$carrier] ?? $product) !== $product)
            ) {
                throw new ProtocolError('product_binding_conflict');
            }

            $products[$product] = $binding;
            $extensions[$extension] = $product;
            if ($carrier !== null) {
                $carriers[$carrier] = $product;
            }

            $identity = $product . '@' . $target->extension->version;
            $history[$identity] = [
                'targetRef' => hash('sha256', $this->codec->encode($target)),
                'publishedAt' => $target->publishedAt,
                'withdrawnAt' => $release->withdrawnAt,
            ];
        }

        foreach ($carriers as $carrier => $_product) {
            if (isset($extensions['module/' . $carrier])) {
                throw new ProtocolError('product_binding_conflict');
            }
        }

        foreach ($state['releases'] as $identity => $previous) {
            $current = $history[$identity] ?? null;
            if ($current === null || $current['targetRef'] !== $previous['targetRef']
                || $current['publishedAt'] !== $previous['publishedAt']
                || ($previous['withdrawnAt'] !== null && $current['withdrawnAt'] !== $previous['withdrawnAt'])
            ) {
                throw new ProtocolError('release_history_conflict');
            }
        }

        $state['catalogue'] = $stamp;
        $state['releases'] = $history;
    }

    /** @return array{epoch: int, sequence: int, sha256: string, bytes: int} */
    private static function stamp(Envelope $document): array
    {
        return [
            'epoch' => $document->signed->epoch,
            'sequence' => $document->signed->sequence,
            'sha256' => $document->sha256,
            'bytes' => strlen($document->bytes),
        ];
    }

    /**
     * @param array{epoch: int, sequence: int, sha256: string, bytes: int} $next
     * @param array{epoch: int, sequence: int, sha256: string, bytes: int}|null $old
     */
    private static function forward(array $next, ?array $old): void
    {
        if ($old === null) {
            return;
        }

        if ($next['epoch'] < $old['epoch'] || $next['sequence'] < $old['sequence']
            || ($next['sequence'] === $old['sequence'] && $next !== $old)
        ) {
            throw new ProtocolError('metadata_floor_conflict');
        }
    }
}
