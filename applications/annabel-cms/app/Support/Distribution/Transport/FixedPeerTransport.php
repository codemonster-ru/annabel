<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Transport;

use Closure;
use Codemonster\Cms\Support\Distribution\Package\PackageFiles;
use Codemonster\Cms\Support\Distribution\Package\PackageKind;
use Codemonster\Cms\Support\Distribution\Package\PackageTarget;
use Codemonster\Cms\Support\Distribution\Protocol\DocumentType;
use Codemonster\Cms\Support\Distribution\Protocol\ReferenceProfile;
use CurlHandle;

final readonly class FixedPeerTransport
{
    private string $address;

    /** @param non-empty-list<string> $approvedAddresses */
    public function __construct(
        private string $hostname,
        private int $port,
        string $address,
        array $approvedAddresses,
        private string $caFile,
        bool $referenceFixture = false,
        private bool $licensing = false,
    ) {
        self::requireCurl();
        if (strlen($hostname) > 253 || !preg_match('/\A(?:[a-z][a-z0-9-]{0,61}[a-z0-9]|[a-z])(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+\z/D', $hostname)
            || filter_var($hostname, FILTER_VALIDATE_IP) !== false || $port < 1 || $port > 65_535
            || !str_starts_with($caFile, '/') || realpath($caFile) !== $caFile || !is_file($caFile) || !is_readable($caFile)
            || count($approvedAddresses) > 16
        ) {
            throw new TransportFailure('distribution_peer_configuration');
        }

        $approved = [];
        foreach ($approvedAddresses as $approvedAddress) {
            $approved[] = self::approvedAddress($approvedAddress, $referenceFixture);
        }
        $binary = self::approvedAddress($address, $referenceFixture);
        if (!in_array($binary, $approved, true)) {
            throw new TransportFailure('distribution_peer_unapproved');
        }
        $this->address = $binary;
    }

    public function root(int $version, int $deadline): ?string
    {
        if ($version < 1 || $version > 9_007_199_254_740_991) {
            throw new TransportFailure('distribution_root_version');
        }

        return $this->metadata('/v1/roots/' . $version, DocumentType::DistributionRoot, $deadline, allowMissing: true);
    }

    public function freshness(int $deadline): string
    {
        return $this->metadata('/v1/freshness', DocumentType::Freshness, $deadline) ?? throw new TransportFailure('distribution_http_status');
    }

    public function catalogue(string $digest, int $bytes, int $deadline): string
    {
        self::requireDigest($digest);
        if ($bytes < 1 || $bytes > DocumentType::Catalogue->bytes()) {
            throw new TransportFailure('distribution_content_length');
        }

        $body = $this->metadata('/v1/catalogues/sha256/' . $digest, DocumentType::Catalogue, $deadline, $bytes);
        if ($body === null || !hash_equals($digest, hash('sha256', $body))) {
            throw new TransportFailure('distribution_metadata_digest');
        }

        return $body;
    }

    /** @param resource $output A private, empty archive spool opened by the caller. */
    public function archive(PackageTarget $target, $output, int $deadline, #[\SensitiveParameter] ?string $bearer = null): void
    {
        if ($this->licensing !== ($bearer !== null)) {
            throw new TransportFailure('distribution_authority_mismatch');
        }
        $hash = hash_init('sha256');
        $this->request(
            '/v1/artifacts/sha256/' . $target->archiveSha256,
            PackageKind::MEDIA_TYPE,
            $target->archiveBytes,
            $target->archiveBytes,
            $deadline,
            idleSeconds: 30,
            consume: static function (string $chunk) use ($output, $hash): void {
                PackageFiles::write($output, $chunk);
                hash_update($hash, $chunk);
            },
            bearer: $bearer,
        );
        if (!hash_equals($target->archiveSha256, hash_final($hash))) {
            throw new TransportFailure('distribution_archive_digest');
        }
        PackageFiles::sync($output);
    }

    public function licensePost(string $action, string $payload, #[\SensitiveParameter] string $bearer): string
    {
        $route = match ($action) {
            'activate' => 'activations',
            'renew', 'transfer', 'status', 'deactivate', 'download-grants' => $action,
            default => throw new TransportFailure('distribution_authority_mismatch'),
        };
        if (!$this->licensing || strlen($payload) < 1 || strlen($payload) > 16_384) {
            throw new TransportFailure('distribution_authority_mismatch');
        }
        $body = '';
        $this->request(
            '/v1/licensing/' . $route,
            'application/json',
            in_array($action, ['activate', 'renew', 'transfer'], true) ? ReferenceProfile::RESPONSE_FRAME_BYTES : 16_384,
            null,
            hrtime(true) + 15_000_000_000,
            5,
            static function (string $chunk) use (&$body): void {
                $body .= $chunk;
            },
            bearer: $bearer,
            payload: $payload,
        );

        return $body;
    }

    private function metadata(string $route, DocumentType $type, int $deadline, ?int $bytes = null, bool $allowMissing = false): ?string
    {
        if ($this->licensing) {
            throw new TransportFailure('distribution_authority_mismatch');
        }
        $body = '';
        $status = $this->request(
            $route,
            'application/json',
            $type->bytes(),
            $bytes,
            min($deadline, hrtime(true) + 15_000_000_000),
            idleSeconds: 5,
            consume: static function (string $chunk) use (&$body): void {
                $body .= $chunk;
            },
            allowMissing: $allowMissing,
        );

        return $status === 404 ? null : $body;
    }

    /** @param Closure(string): void $consume */
    private function request(
        string $route,
        string $mediaType,
        int $maxBytes,
        ?int $exactBytes,
        int $deadline,
        int $idleSeconds,
        Closure $consume,
        bool $allowMissing = false,
        #[\SensitiveParameter] ?string $bearer = null,
        ?string $payload = null,
    ): int {
        $lastProgress = hrtime(true);
        $remaining = intdiv($deadline - $lastProgress, 1_000_000);
        if ($remaining < 1) {
            throw new TransportFailure('distribution_total_timeout');
        }

        $curl = curl_init('https://' . $this->hostname . ':' . $this->port . $route);
        $peer = inet_ntop($this->address);
        if ($curl === false || $peer === false) {
            throw new TransportFailure('distribution_curl_unavailable');
        }
        $resolve = strlen($this->address) === 16 ? '[' . $peer . ']' : $peer;
        $headers = new ResponseHeaders($mediaType, $maxBytes, $exactBytes, $this->licensing);
        $requestHeaders = ['Connection: close', 'Accept-Encoding: identity', 'Accept: ' . $mediaType];
        if ($bearer !== null) {
            if (!preg_match('/\A[a-f0-9]{64}\z/D', $bearer)) {
                throw new TransportFailure('distribution_authorization_invalid');
            }
            $requestHeaders[] = 'Authorization: Bearer ' . $bearer;
        }
        if ($payload !== null) {
            $requestHeaders[] = 'Content-Type: application/json';
            $requestHeaders[] = 'Expect:';
        }
        $received = 0;
        $timeout = static function () use (&$lastProgress, $idleSeconds, $deadline): void {
            $now = hrtime(true);
            if ($now >= $deadline) {
                throw new TransportFailure('distribution_total_timeout', transient: true);
            }
            if ($now - $lastProgress >= $idleSeconds * 1_000_000_000) {
                throw new TransportFailure('distribution_idle_timeout', transient: true);
            }
        };
        $options = [
            constant('CURLOPT_PROTOCOLS_STR') => 'HTTPS',
            CURLOPT_RESOLVE => [$this->hostname . ':' . $this->port . ':' . $resolve],
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CAINFO => $this->caFile,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NETRC => CURL_NETRC_IGNORED,
            CURLOPT_HTTP_CONTENT_DECODING => false,
            CURLOPT_HTTP_TRANSFER_DECODING => false,
            // Read until close so the callbacks can also reject bytes beyond Content-Length.
            CURLOPT_IGNORE_CONTENT_LENGTH => true,
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_CONNECTTIMEOUT_MS => min(5_000, $remaining),
            CURLOPT_TIMEOUT_MS => $remaining,
            CURLOPT_HEADERFUNCTION => function (CurlHandle $handle, string $line) use ($headers, &$lastProgress, $timeout, $allowMissing): int {
                $timeout();
                $this->requireConnectedPeer($handle);
                $headers->read($line);
                $lastProgress = hrtime(true);
                $status = $headers->status();
                if ($status === 404 && $allowMissing) {
                    return 0;
                }
                if ($status !== 0 && $status !== 200) {
                    throw new TransportFailure('distribution_http_' . $status, transient: $status === 429 || $status >= 500);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $_, string $chunk) use ($headers, $consume, &$received, &$lastProgress, $timeout): int {
                $timeout();
                $size = strlen($chunk);
                if ($size > PackageKind::CHUNK_BYTES || $headers->status() !== 200 || $received + $size > $headers->length) {
                    throw new TransportFailure('distribution_body_limit');
                }
                $consume($chunk);
                $received += $size;
                $lastProgress = hrtime(true);

                return $size;
            },
        ];
        if ($payload !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $payload;
        }

        if (!curl_setopt_array($curl, $options)) {
            throw new TransportFailure('distribution_curl_unavailable');
        }
        $code = self::transfer($curl, $timeout);
        if ($allowMissing && $headers->status() === 404 && $code === CURLE_WRITE_ERROR) {
            return 404;
        }
        if ($code !== CURLE_OK) {
            if ($code === CURLE_OPERATION_TIMEDOUT) {
                $timeout();
            }
            throw new TransportFailure('distribution_curl_' . $code, transient: in_array($code, [
                CURLE_COULDNT_CONNECT, CURLE_OPERATION_TIMEDOUT, CURLE_RECV_ERROR, CURLE_SEND_ERROR,
                CURLE_PARTIAL_FILE, CURLE_GOT_NOTHING,
            ], true));
        }

        $timeout();
        $this->requireConnectedPeer($curl);
        if ($headers->status() !== 200 || $received !== $headers->length) {
            throw new TransportFailure('distribution_body_truncated', transient: true);
        }

        return 200;
    }

    /** @param Closure(): void $timeout */
    private static function transfer(CurlHandle $curl, Closure $timeout): int
    {
        $multi = curl_multi_init();
        if (curl_multi_add_handle($multi, $curl) !== CURLM_OK) {
            throw new TransportFailure('distribution_curl_unavailable');
        }
        try {
            do {
                $timeout();
                if (curl_multi_exec($multi, $running) !== CURLM_OK) {
                    throw new TransportFailure('distribution_curl_unavailable');
                }
                if ($running > 0 && curl_multi_select($multi, 0.05) === -1) {
                    usleep(1_000);
                }
            } while ($running > 0);

            $result = curl_multi_info_read($multi);
            if ($result === false || $result['msg'] !== CURLMSG_DONE) {
                throw new TransportFailure('distribution_curl_unavailable');
            }

            return $result['result'];
        } finally {
            curl_multi_remove_handle($multi, $curl);
        }
    }

    private function requireConnectedPeer(CurlHandle $curl): void
    {
        $peer = curl_getinfo($curl, CURLINFO_PRIMARY_IP);
        if (!is_string($peer) || @inet_pton($peer) !== $this->address || curl_getinfo($curl, CURLINFO_PRIMARY_PORT) !== $this->port) {
            throw new TransportFailure('distribution_connected_peer');
        }
    }

    private static function approvedAddress(string $address, bool $referenceFixture): string
    {
        $binary = @inet_pton($address);
        if ($binary === false) {
            throw new TransportFailure('distribution_peer_unapproved');
        }
        if ($referenceFixture) {
            $isolated = strlen($binary) === 4 && (
                ord($binary[0]) === 10 || ord($binary[0]) === 127
                || (ord($binary[0]) === 172 && (ord($binary[1]) & 240) === 16)
                || str_starts_with($binary, "\xc0\xa8")
            );
            if ($isolated || $address === '::1') {
                return $binary;
            }
        } elseif (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false
            && (strlen($binary) === 4 || ((ord($binary[0]) & 224) === 32 && !str_starts_with($binary, "\x3f\xff")))
        ) {
            return $binary;
        }

        throw new TransportFailure('distribution_peer_unapproved');
    }

    private static function requireDigest(string $digest): void
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/D', $digest)) {
            throw new TransportFailure('distribution_digest_invalid');
        }
    }

    private static function requireCurl(): void
    {
        if (PHP_SAPI !== 'cli' || !extension_loaded('curl')) {
            throw new TransportFailure('distribution_curl_unavailable');
        }
        foreach ([
            'CURLOPT_PROTOCOLS_STR', 'CURLOPT_RESOLVE', 'CURLOPT_NETRC', 'CURLOPT_HTTP_CONTENT_DECODING',
            'CURLOPT_HTTP_TRANSFER_DECODING', 'CURLOPT_IGNORE_CONTENT_LENGTH',
            'CURLINFO_PRIMARY_IP', 'CURLINFO_PRIMARY_PORT', 'CURL_HTTP_VERSION_1_1',
        ] as $option) {
            if (!defined($option)) {
                throw new TransportFailure('distribution_curl_unavailable');
            }
        }
    }
}
