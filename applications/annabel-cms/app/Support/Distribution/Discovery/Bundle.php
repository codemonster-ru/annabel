<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Discovery;

use Codemonster\Cms\Support\Distribution\Package\PackageFiles;
use Codemonster\Cms\Support\Distribution\Protocol\DocumentType;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\TrustSnapshot;
use Generator;

final readonly class Bundle
{
    public function __construct(private string $root)
    {
        PackageFiles::directory($root);
    }

    /** @return Generator<int,string> */
    public function successors(TrustSnapshot $snapshot): Generator
    {
        $root = (new EnvelopeCodec())->decode($snapshot->state['roots'][DocumentType::DistributionRoot->value]['bytes'], DocumentType::DistributionRoot);
        $version = $root->signed->rootVersion + 1;
        while (PackageFiles::info($this->root . '/root-' . $version . '.json') !== null) {
            yield self::wire($this->root . '/root-' . $version . '.json', DocumentType::DistributionRoot->bytes());
            ++$version;
        }
    }

    public function freshness(): string
    {
        return self::wire($this->root . '/freshness.json', DocumentType::Freshness->bytes());
    }

    public function catalogue(): string
    {
        return self::wire($this->root . '/catalogue.json', DocumentType::Catalogue->bytes());
    }

    public function archive(): string
    {
        return $this->root . '/archive.tar';
    }

    public static function wire(string $path, int $maxBytes): string
    {
        $stat = PackageFiles::file($path);
        if ($stat['size'] < 1 || $stat['size'] > $maxBytes) {
            throw new ProtocolError('distribution_metadata_limit');
        }
        $read = PackageFiles::open($path, $stat);
        try {
            $bytes = '';
            PackageFiles::transfer($read, $stat['size'], static function (string $chunk) use (&$bytes): void {
                $bytes .= $chunk;
            });
            PackageFiles::eof($read);
            PackageFiles::unchanged($read, $path, $stat);

            return $bytes;
        } finally {
            fclose($read);
        }
    }
}
