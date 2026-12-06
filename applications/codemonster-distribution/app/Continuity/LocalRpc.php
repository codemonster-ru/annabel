<?php

declare(strict_types=1);

namespace Codemonster\Distribution\Continuity;

use Closure;
use Codemonster\Cms\Support\Distribution\Protocol\ProtocolError;
use Throwable;

/** Private Unix socket between roles of one deployment. Socket directory and groups are provisioned by the operator. */
final readonly class LocalRpc
{
    private const LIMIT = 16384;

    public function __construct(private string $socket)
    {
        if (!str_starts_with($socket, '/') || strlen($socket) > 100 || str_contains($socket, "\0")) {
            throw new ProtocolError('continuity_unavailable');
        }
    }

    /** @param array<string,mixed> $call */
    public function call(#[\SensitiveParameter] array $call): mixed
    {
        $stream = @stream_socket_client('unix://' . $this->socket, timeout: 2);
        if ($stream === false) {
            throw new ProtocolError('continuity_unavailable');
        }
        stream_set_timeout($stream, 5);
        try {
            self::write($stream, $call);
            $reply = self::read($stream);
            if (($reply['ok'] ?? null) !== true) {
                throw new ProtocolError(($reply['error'] ?? null) === 'not_allowed' ? 'not_allowed' : 'continuity_unavailable');
            }

            return $reply['result'] ?? null;
        } finally {
            fclose($stream);
        }
    }

    /** @param Closure(array<string,mixed>): mixed $handler */
    public function serve(Closure $handler): never
    {
        $previousMask = umask(0117);
        $server = @stream_socket_server('unix://' . $this->socket);
        umask($previousMask);
        if ($server === false) {
            throw new ProtocolError('continuity_unavailable');
        }
        while (true) {
            $stream = @stream_socket_accept($server, -1);
            if ($stream === false) {
                throw new ProtocolError('continuity_unavailable');
            }
            stream_set_timeout($stream, 2);
            try {
                try {
                    $reply = ['ok' => true, 'result' => $handler(self::read($stream))];
                } catch (Throwable $error) {
                    $reply = ['ok' => false, 'error' => $error instanceof ProtocolError && $error->getMessage() === 'not_allowed'
                        ? 'not_allowed' : 'continuity_unavailable'];
                }
                self::write($stream, $reply);
            } catch (Throwable) {
                // Client disappeared. An already committed authorization remains consumed.
            } finally {
                fclose($stream);
            }
        }
    }

    /**
     * @param resource $stream
     * @return array<string,mixed>
     */
    private static function read($stream): array
    {
        $bytes = fgets($stream, self::LIMIT + 1);
        if ($bytes === false || !str_ends_with($bytes, "\n")) {
            throw new ProtocolError('continuity_unavailable');
        }
        $reply = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($reply) || array_is_list($reply)) {
            throw new ProtocolError('continuity_unavailable');
        }

        return $reply;
    }

    /**
     * @param resource $stream
     * @param array<string,mixed> $reply
     */
    private static function write($stream, #[\SensitiveParameter] array $reply): void
    {
        $bytes = json_encode($reply, JSON_THROW_ON_ERROR) . "\n";
        $length = strlen($bytes);
        if ($length > self::LIMIT) {
            throw new ProtocolError('continuity_unavailable');
        }
        for ($offset = 0; $offset < $length; $offset += $written) {
            $written = @fwrite($stream, substr($bytes, $offset));
            if ($written === false || $written === 0) {
                throw new ProtocolError('continuity_unavailable');
            }
        }
    }
}
