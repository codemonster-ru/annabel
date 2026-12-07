<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Http;

use Codemonster\Annabel\Container;
use Codemonster\Cms\Support\Distribution\Package\PackageKind;
use Codemonster\Cms\Support\Distribution\Protocol\DecisionClock;
use Codemonster\Cms\Support\Distribution\Protocol\EnvelopeCodec;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Codemonster\Cms\Support\Distribution\Protocol\Wire;
use Codemonster\Distribution\Config;
use Codemonster\Distribution\Continuity\DecisionAudit;
use Codemonster\Distribution\Continuity\Journal;
use Codemonster\Distribution\Continuity\LocalRpc;
use Codemonster\Distribution\Continuity\WitnessedDenial;
use Codemonster\Distribution\Distribution\ArchiveStore;
use Codemonster\Distribution\Licensing\HolderDirectory;
use Codemonster\Distribution\Licensing\IssuerCatalogue;
use Codemonster\Distribution\Licensing\LicensingIssuer;
use Codemonster\Router\Router;
use Psr\Clock\ClockInterface;
use stdClass;
use Throwable;

final readonly class Api
{
    private DecisionClock $decision;

    public function __construct(private Container $app, private Config $config, ClockInterface $clock)
    {
        $this->decision = new DecisionClock($clock);
    }

    /** @param array<string,mixed> $headers */
    public function handle(array $headers): void
    {
        try {
            $role = $this->config->text('role');
            if (isset($headers['HTTP_RANGE']) || isset($headers['HTTP_CONTENT_ENCODING']) || isset($headers['HTTP_TRANSFER_ENCODING'])) {
                throw new ProtocolError('invalid_request');
            }
            $method = $headers['REQUEST_METHOD'] ?? '';
            $path = $headers['REQUEST_URI'] ?? '';
            if (!is_string($method) || !is_string($path) || strlen($path) > 160 || !preg_match('~\A/v1(/[a-z0-9-]+)+\z~D', $path)) {
                throw new ProtocolError('not_found');
            }
            $routes = new Router();
            if ($role === 'gateway') {
                $routes->get('/v1/roots/{version}', 'distribution')->where('version', '[1-9][0-9]{0,15}');
                $routes->get('/v1/licensing/roots/{version}', 'licensing')->where('version', '[1-9][0-9]{0,15}');
                $routes->get('/v1/freshness', 'freshness');
                $routes->get('/v1/catalogues/sha256/{digest}', 'catalogue')->where('digest', '[a-f0-9]{64}');
                $routes->get('/v1/artifacts/sha256/{digest}', 'archive')->where('digest', '[a-f0-9]{64}');
            } elseif ($role === 'issuer') {
                $routes->post('/v1/licensing/activations', 'activate');
                foreach (['renew', 'transfer', 'status', 'deactivate', 'download-grants'] as $action) {
                    $routes->post('/v1/licensing/' . $action, $action);
                }
            }
            $match = $routes->dispatch($method, $path);
            if ($match === null) {
                throw new ProtocolError('not_found');
            }
            $params = $match->parameters();
            if ($match->handler === 'archive') {
                $this->stream($params['digest'], $headers['HTTP_AUTHORIZATION'] ?? null);
                return;
            }
            $body = $role === 'gateway' ? $this->metadata($match->handler, $params)
                : $this->license($match->handler, $headers['HTTP_AUTHORIZATION'] ?? null, $headers);
            self::json($body);
        } catch (Throwable $error) {
            if (!headers_sent()) {
                self::error($error);
            }
        }
    }

    /** @param array<string,string> $params */
    private function metadata(string $kind, array $params): string
    {
        return $this->app->make(Journal::class)->inspect(function (stdClass $state) use ($kind, $params): string {
            if (isset($params['version'])) {
                $chain = $state->roots->{$kind . 'Chain'} ?? null;
                $value = $chain->{'v' . $params['version']} ?? null;
            } else {
                IssuerCatalogue::deadline($state, $this->now($state));
                $value = $state->metadata->$kind ?? null;
                if (isset($params['digest']) && (!is_string($value) || $params['digest'] !== hash('sha256', $value))) {
                    $value = null;
                }
            }

            return is_string($value) ? $value : throw new ProtocolError('not_found');
        });
    }

    /** @param array<string,mixed> $headers */
    private function license(string $action, #[\SensitiveParameter] mixed $authorization, array $headers): string
    {
        $audit = new DecisionAudit('unidentified', $action === 'download-grants' ? 'download_grant' : $action);
        try {
            $token = self::bearer($authorization);
            try {
                $holder = $this->app->make(HolderDirectory::class)->identify($token);
            } finally {
                sodium_memzero($token);
            }
            $audit->authenticate($holder->id, $holder->generation);
            $length = $headers['CONTENT_LENGTH'] ?? '';
            if (($headers['CONTENT_TYPE'] ?? '') !== 'application/json' || !is_string($length)
                || !preg_match('/\A[1-9][0-9]{0,4}\z/D', $length) || (int) $length > 16_384
            ) {
                throw new ProtocolError('invalid_request');
            }
            $size = (int) $length;
            $bytes = file_get_contents('php://input', length: $size + 1);
            if (!is_string($bytes) || strlen($bytes) !== $size) {
                throw new ProtocolError('invalid_request');
            }
            $issuer = $this->app->make(LicensingIssuer::class);

            return match ($action) {
                'activate', 'renew', 'transfer' => $issuer->activation($holder, $action, $bytes, $audit),
                'status' => $issuer->status($holder, $bytes, $audit),
                'deactivate' => $issuer->deactivate($holder, $bytes, $audit),
                'download-grants' => $this->app->make(EnvelopeCodec::class)->encode((object) $issuer->issueDownload($holder, $bytes, $audit)),
                default => throw new ProtocolError('not_found'),
            };
        } catch (Throwable $error) {
            $audit->refused($error);
            throw $error;
        }
    }

    private function stream(string $digest, #[\SensitiveParameter] mixed $authorization): void
    {
        [$path, $deadline] = $this->selectArchive($digest);
        $bearer = $path->access === 'entitlement' ? self::bearer($authorization) : null;
        $length = $path->package->archiveBytes;
        $kind = PackageKind::from($path->extension->kind);
        $file = $this->app->make(ArchiveStore::class)->open($digest, $length, $kind);
        try {
            if ($bearer !== null) {
                $client = new LocalRpc($this->config->text('gatewaySocket'));
                $deadline = Wire::integer($client->call(['token' => $bearer, 'archive' => $digest]), 1);
                sodium_memzero($bearer);
            } else {
                if ($authorization !== null && $authorization !== '') {
                    throw new ProtocolError('not_allowed');
                }
                [, $deadline] = $this->selectArchive($digest, 'free');
            }
            $this->emitArchive($file, $length, $deadline);
        } finally {
            fclose($file);
        }
    }

    /** @return array{stdClass,int} */
    private function selectArchive(string $digest, ?string $access = null): array
    {
        return $this->app->make(Journal::class)->inspect(function (stdClass $state) use ($digest, $access): array {
            $limit = IssuerCatalogue::deadline($state, $this->now($state));
            foreach (get_object_vars($state->targets) as $release) {
                if ($release->target->package->archiveSha256 === $digest && $release->status === 'published'
                    && ($access === null || $access === $release->target->access)
                ) {
                    return [$release->target, $limit];
                }
            }
            throw new ProtocolError('not_found');
        });
    }

    /** @param resource $file */
    private function emitArchive($file, int $length, int $deadline): void
    {
        if ($deadline <= time()) {
            throw new ProtocolError('not_allowed');
        }
        $end = hrtime(true) + min($deadline - time(), 900) * 1_000_000_000;
        header('Content-Type: application/x-tar');
        header('Content-Length: ' . $length);
        header('Cache-Control: private, no-store');
        header('X-Accel-Buffering: no');
        while ($length > 0 && !connection_aborted() && time() < $deadline && hrtime(true) < $end) {
            $chunk = fread($file, min($length, PackageKind::CHUNK_BYTES));
            if ($chunk === false || $chunk === '') {
                break;
            }
            echo $chunk;
            flush();
            $length -= strlen($chunk);
        }
    }

    private function now(stdClass $state): int
    {
        return $this->decision->sample($state->time->floor ?? null, $this->config->flag('clockConfirmed'));
    }

    private static function bearer(#[\SensitiveParameter] mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\ABearer ([a-f0-9]{64})\z/D', $value, $match)) {
            throw new ProtocolError('not_allowed');
        }
        return $match[1];
    }

    public static function error(Throwable $error): void
    {
        $reason = $error instanceof ProtocolError || $error instanceof WitnessedDenial ? $error->getMessage() : '';
        [$status, $code] = match (true) {
            $reason === 'not_found' => [404, 'not_allowed'],
            $reason === 'conflict' => [409, 'conflict'],
            in_array($reason, ['not_allowed', 'document_expired', 'invalid_holder_approval', 'entitlement_required', 'entitlement_release_ineligible', 'activation_binding_mismatch', 'license_binding_mismatch'], true) => [403, 'not_allowed'],
            str_starts_with($reason, 'invalid_'), $reason === 'noncanonical_json' => [400, 'invalid_request'],
            default => [503, 'unavailable'],
        };
        self::json('{"code":"' . $code . '"}', $status);
    }

    private static function json(string $body, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        header('Content-Length: ' . strlen($body));
        header('Cache-Control: private, no-store');
        echo $body;
    }
}
