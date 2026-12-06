<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Transport;

/** Header and body framing for one fixed-peer HTTP/1.1 response. */
final class ResponseHeaders
{
    private int $bytes = 0;
    private int $fields = 0;
    private int $status = 0;
    private bool $complete = false;
    /** @var array<string, string> */
    private array $headers = [];
    public int $length = 0;

    public function __construct(
        private readonly string $mediaType,
        private readonly int $maxBytes,
        private readonly ?int $exactBytes,
        private readonly bool $privateResponse = false,
    ) {
    }

    public function read(string $line): void
    {
        $size = strlen($line);
        $this->bytes += $size;
        if ($size > 8_192 || $this->bytes > 16_384 || $this->complete) {
            throw new TransportFailure('distribution_header_limit');
        }

        if ($this->status === 0) {
            if ($size > 256 || !preg_match('/\AHTTP\/1\.1 ([1-5][0-9]{2})(?: [\x20-\x7e]*)?\r\n\z/D', $line, $match)) {
                throw new TransportFailure('distribution_http_status');
            }
            $this->status = (int) $match[1];

            return;
        }

        if ($line === "\r\n") {
            if (in_array($this->status, [100, 102, 103], true)) {
                if (isset($this->headers['content-length'])) {
                    throw new TransportFailure('distribution_http_framing');
                }
                $this->status = 0;
                $this->headers = [];

                return;
            }

            $this->complete = true;
            if ($this->status === 200) {
                $length = $this->headers['content-length'] ?? '';
                if (!preg_match('/\A[1-9][0-9]{0,8}\z/D', $length) || (int) $length > $this->maxBytes
                    || ($this->exactBytes !== null && (int) $length !== $this->exactBytes)
                ) {
                    throw new TransportFailure('distribution_content_length');
                }
                if (($this->headers['content-type'] ?? null) !== $this->mediaType) {
                    throw new TransportFailure('distribution_media_type');
                }
                if ($this->privateResponse) {
                    $directives = array_map('trim', explode(',', strtolower($this->headers['cache-control'] ?? '')));
                    if (!in_array('private', $directives, true) || !in_array('no-store', $directives, true) || in_array('public', $directives, true)) {
                        throw new TransportFailure('distribution_private_response_required');
                    }
                }
                $this->length = (int) $length;
            }

            return;
        }

        if (++$this->fields > 64 || !preg_match('/\A([!#$%&\'*+.^_\x60|~0-9A-Za-z-]+):([\x09\x20-\x7e]*)\r\n\z/D', $line, $match)) {
            throw new TransportFailure('distribution_header_invalid');
        }
        $name = strtolower($match[1]);
        if (isset($this->headers[$name])) {
            throw new TransportFailure('distribution_header_duplicate');
        }
        if (in_array($name, ['content-encoding', 'transfer-encoding', 'content-range', 'trailer', 'upgrade'], true)) {
            throw new TransportFailure('distribution_http_framing');
        }
        $this->headers[$name] = trim($match[2], " \t");
    }

    public function status(): int
    {
        return $this->complete ? $this->status : 0;
    }
}
