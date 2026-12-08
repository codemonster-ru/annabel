<?php

declare(strict_types=1);

use Codemonster\Annabel\Container;
use Codemonster\Cms\Support\Distribution\Protocol\DocumentType;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\ProtectedTrustStore;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\Scope;
use Codemonster\DateTime\SystemClock;
use Codemonster\Distribution\Config;
use Codemonster\Distribution\Continuity\Journal;
use Codemonster\Distribution\Continuity\LocalRpc;
use Codemonster\Distribution\Continuity\WitnessClient;
use Codemonster\Distribution\Continuity\WitnessPublisher;
use Codemonster\Distribution\Distribution\ArchiveStore;
use Codemonster\Distribution\Http\Api;
use Codemonster\Distribution\Licensing\HolderDirectory;
use Codemonster\Distribution\Licensing\IssuerCatalogue;
use Codemonster\Distribution\Licensing\IssuerSigner;
use Codemonster\Distribution\Licensing\LicensingIssuer;
use Psr\Clock\ClockInterface;

require_once dirname(__DIR__) . '/vendor/autoload.php';

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');
$configPath = getenv('ANNABEL_DISTRIBUTION_CONFIG');
if (!is_string($configPath)) {
    throw new ProtocolError('configuration_unavailable');
}
$config = new Config($configPath);
$clock = new SystemClock();
$codec = new EnvelopeCodec();
$app = new Container();
$app->instance(Container::class, $app);
$app->instance(Config::class, $config);
$app->instance(ClockInterface::class, $clock);
$app->instance(EnvelopeCodec::class, $codec);
$app->singleton(Scope::class, $config->scope(...));
$app->singleton(ArchiveStore::class, static fn () => new ArchiveStore($config->text('archives')));
$app->singleton(Journal::class, static fn () => new Journal($config->database(),
    new WitnessClient(new LocalRpc($config->text('witnessSocket'))), $clock, $config->text('serviceId')));
$app->singleton(ProtectedTrustStore::class, static fn () => new ProtectedTrustStore($config->text('witnessState'), $config->text('witnessAnchor')));
$app->singleton(WitnessPublisher::class, static function (Container $app) use ($config, $clock): WitnessPublisher {
    $local = $app->make(ProtectedTrustStore::class);
    return new WitnessPublisher($local, new Journal($config->database(), $local, $clock, $config->text('serviceId')));
});
$app->singleton(IssuerCatalogue::class, static fn (Container $app) => new IssuerCatalogue($app->make(Journal::class),
    $app->make(Scope::class), $clock, $app->make(ArchiveStore::class), $config->flag('clockConfirmed')));
$app->singleton(LicensingIssuer::class, static function (Container $app) use ($codec, $clock, $config): LicensingIssuer {
    $root = $codec->decode(Config::file($config->text('issuerRoot'), DocumentType::LicensingRoot->bytes()), DocumentType::LicensingRoot);
    $encoded = rtrim(Config::file($config->text('issuerKeyFile'), 129), "\r\n");
    $secret = preg_match('/\A[0-9a-f]{128}\z/D', $encoded) ? hex2bin($encoded) : false;
    sodium_memzero($encoded);
    if ($secret === false) {
        throw new ProtocolError('signing_authority_unavailable');
    }
    try {
        $signer = new IssuerSigner($root, Config::pin($config->text('issuerPin')), $secret, $clock->now()->getTimestamp());
    } finally {
        sodium_memzero($secret);
    }

    return new LicensingIssuer($app->make(Journal::class), $app->make(Scope::class), $signer, $clock, $config->flag('clockConfirmed'));
});
$app->singleton(HolderDirectory::class, static fn (Container $app) => new HolderDirectory($app->make(Journal::class),
    $clock, $config->flag('clockConfirmed')));
$app->singleton(Api::class, Api::class);

return $app;
