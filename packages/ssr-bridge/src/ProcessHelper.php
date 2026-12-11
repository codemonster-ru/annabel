<?php

namespace Codemonster\Ssr;

use RuntimeException;

class ProcessHelper
{
    /**
     * @param list<string> $args
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    public static function run(string $command, array $args = [], ?string $input = null, ?string $cwd = null): array
    {
        $cmd = escapeshellcmd($command) . ' ' . implode(' ', array_map('escapeshellarg', $args));

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($cmd, $descriptors, $pipes, self::normalizeWorkingDirectory($cwd));

        if (!is_resource($process)) {
            return ['exitCode' => 1, 'stdout' => '', 'stderr' => 'Failed to start process'];
        }

        if ($input !== null) {
            fwrite($pipes[0], $input);
        }
        fclose($pipes[0]);

        $stdout = stream_get_contents($pipes[1]) ?: '';
        fclose($pipes[1]);

        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        return compact('exitCode', 'stdout', 'stderr');
    }

    /**
     * @internal
     * @param list<string> $args
     */
    public static function render(
        array $args,
        string $input,
        ?string $cwd,
        int $timeoutMs,
        int $maxInputBytes,
        int $maxOutputBytes,
    ): string {
        if (strlen($input) > $maxInputBytes) {
            throw new RuntimeException('Local SSR input limit exceeded.');
        }

        $stdin = null;
        $stdout = null;
        $process = null;
        $running = true;

        try {
            $stdin = tmpfile();
            $stdout = tmpfile();
            if ($stdin === false || $stdout === false || fwrite($stdin, $input) !== strlen($input) || !rewind($stdin)) {
                throw new RuntimeException('Unable to prepare local SSR input and output.');
            }

            // The Node launcher bounds the renderer's pipes. The PHP caller uses files on every platform.
            $deadline = hrtime(true) + ($timeoutMs + 1000.0) * 1_000_000;
            $process = @proc_open(
                ['node', __DIR__ . '/render-local.cjs', (string) $timeoutMs, (string) $maxOutputBytes, ...$args],
                [0 => $stdin, 1 => $stdout, 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']],
                $pipes,
                self::normalizeWorkingDirectory($cwd),
            );
            if ($process === false) {
                throw new RuntimeException('Unable to start local SSR.');
            }

            do {
                $status = proc_get_status($process);
                $running = $status['running'];
                if (hrtime(true) >= $deadline) {
                    throw new RuntimeException('Local SSR timed out.');
                }
                if ($running) {
                    usleep(5_000);
                }
            } while ($running);

            match ($status['exitcode']) {
                0 => null,
                10 => throw new RuntimeException('Local SSR timed out.'),
                11 => throw new RuntimeException('Local SSR output limit exceeded.'),
                default => throw new RuntimeException('Local SSR failed.'),
            };

            $output = fstat($stdout);
            if ($output === false || !rewind($stdout)) {
                throw new RuntimeException('Unable to read local SSR output.');
            }
            if ($output['size'] > $maxOutputBytes) {
                throw new RuntimeException('Local SSR output limit exceeded.');
            }

            $html = stream_get_contents($stdout, $maxOutputBytes);
            if ($html === false || strlen($html) !== $output['size']) {
                throw new RuntimeException('Unable to read local SSR output.');
            }

            return $html;
        } finally {
            if (is_resource($process)) {
                if ($running) {
                    proc_terminate($process, 9);
                }
                proc_close($process);
            }
            if (is_resource($stdin)) {
                fclose($stdin);
            }
            if (is_resource($stdout)) {
                fclose($stdout);
            }
        }
    }

    private static function normalizeWorkingDirectory(?string $cwd): ?string
    {
        if ($cwd) {
            $cwd = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $cwd);
            $cwd = rtrim($cwd, DIRECTORY_SEPARATOR);
            $cwd = preg_replace('#' . preg_quote(DIRECTORY_SEPARATOR) . '+#', DIRECTORY_SEPARATOR, $cwd);
        }

        return $cwd ?: null;
    }
}
