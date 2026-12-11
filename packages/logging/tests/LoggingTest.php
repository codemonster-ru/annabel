<?php

namespace Codemonster\Logging\Tests;

use Codemonster\DateTime\FrozenClock;
use Codemonster\Logging\FileLogger;
use Codemonster\Logging\LoggerManager;
use JsonSerializable;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;

class LoggingTest extends TestCase
{
    public function test_file_logger_writes_interpolated_messages(): void
    {
        $path = sys_get_temp_dir() . '/annabel-logging-' . bin2hex(random_bytes(6)) . '/app.log';
        $clock = new FrozenClock(new \DateTimeImmutable('2026-07-31 12:30:00 UTC'));
        $logger = new FileLogger($path, $clock);

        try {
            $logger->info('User {id} registered', [
                'id' => 42,
                'role' => 'admin',
            ]);

            $contents = (string) file_get_contents($path);

            self::assertStringStartsWith('[2026-07-31 12:30:00]', $contents);
            self::assertStringContainsString('INFO: User 42 registered', $contents);
            self::assertStringContainsString('"role":"admin"', $contents);
        } finally {
            if (is_file($path)) {
                @unlink($path);
            }

            $directory = dirname($path);
            if (is_dir($directory)) {
                @rmdir($directory);
            }
        }
    }

    public function test_manager_resolves_configured_channels(): void
    {
        $path = sys_get_temp_dir() . '/annabel-logging-manager-' . bin2hex(random_bytes(6)) . '/app.log';
        $manager = new LoggerManager([
            'default' => 'file',
            'channels' => [
                'file' => [
                    'driver' => 'file',
                    'path' => $path,
                ],
                'null' => [
                    'driver' => 'null',
                ],
            ],
        ], new FrozenClock(new \DateTimeImmutable('2026-07-31 12:30:00 UTC')));

        try {
            $manager->channel()->warning('Careful');

            self::assertSame(['file', 'null'], $manager->channels());
            self::assertInstanceOf(LoggerInterface::class, $manager->channel('null'));
            $contents = (string) file_get_contents($path);

            self::assertStringStartsWith('[2026-07-31 12:30:00]', $contents);
            self::assertStringContainsString('WARNING: Careful', $contents);
        } finally {
            if (is_file($path)) {
                @unlink($path);
            }

            $directory = dirname($path);
            if (is_dir($directory)) {
                @rmdir($directory);
            }
        }
    }

    public function test_broken_context_values_do_not_interrupt_logging(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'annabel-logging-context-');
        self::assertIsString($path);
        $clock = new FrozenClock(new \DateTimeImmutable('2026-07-31 12:30:00 UTC'));
        $logger = new FileLogger($path, $clock);
        $stringable = new class implements Stringable
        {
            public function __toString(): string
            {
                throw new RuntimeException('Unexpected interpolation details');
            }
        };
        $serializable = new class implements JsonSerializable
        {
            public function jsonSerialize(): mixed
            {
                throw new RuntimeException('Unexpected serialization details');
            }
        };
        $recursive = [];
        $recursive['self'] = &$recursive;

        try {
            $logger->info('First {bad} {healthy}', ['bad' => $stringable, 'healthy' => 42]);
            $logger->info('Second {healthy}', [
                'healthy' => ['nested' => 'ok'],
                'bad' => $serializable,
                'recursive' => $recursive,
            ]);

            $contents = (string) file_get_contents($path);

            self::assertStringContainsString('INFO: First {bad} 42', $contents);
            self::assertStringContainsString('"healthy":42', $contents);
            self::assertStringContainsString('INFO: Second {healthy} {"healthy":{"nested":"ok"}}', $contents);
            self::assertStringNotContainsString('Unexpected interpolation details', $contents);
            self::assertStringNotContainsString('Unexpected serialization details', $contents);
        } finally {
            unlink($path);
        }
    }

    public function test_ordinary_structured_context_retains_its_format(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'annabel-logging-context-');
        self::assertIsString($path);
        $clock = new FrozenClock(new \DateTimeImmutable('2026-07-31 12:30:00 UTC'));
        $logger = new FileLogger($path, $clock);
        $exception = new RuntimeException('Example');

        try {
            $logger->info('User {id}', ['id' => 42, 'role' => 'a/b', 'exception' => $exception]);
            $json = json_encode([
                'id' => 42,
                'role' => 'a/b',
                'exception' => [
                    'class' => RuntimeException::class,
                    'message' => 'Example',
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            self::assertSame("[2026-07-31 12:30:00] INFO: User 42 {$json}\n", file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    public function test_protected_context_formatter_preserves_lists_and_numeric_object_keys(): void
    {
        $logger = new class ('unused.log') extends FileLogger
        {
            /** @param array<array-key, mixed> $context */
            public function formattedContext(array $context): string
            {
                return $this->formatContext($context);
            }
        };
        $broken = new class implements JsonSerializable
        {
            public function jsonSerialize(): mixed
            {
                throw new RuntimeException('Unexpected serialization details');
            }
        };

        self::assertSame('[1,2]', $logger->formattedContext([1, 2]));
        self::assertSame('{"2":3,"healthy":42}', $logger->formattedContext([2 => 3, 'healthy' => 42]));
        self::assertSame('[1,null,2]', $logger->formattedContext([1, $broken, 2]));
        self::assertSame('', $logger->formattedContext([]));
    }
}
