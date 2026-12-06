<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Distribution\Package;

use Codemonster\Cms\Support\Distribution\Package\PackageExtractor;
use Codemonster\Cms\Support\Distribution\Package\PackageTarget;
use Codemonster\View\Locator\LocatorInterface;
use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

final class PackageProcessTest extends PackageTestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function substitutions(): iterable
    {
        yield 'author source' => ['author', 'package_source_changed'];
        yield 'intake after verification' => ['intake', 'package_intake_changed'];
        yield 'extracted tree' => ['extracted', 'package_candidate_changed'];
        yield 'symlink inserted as an extraction parent' => ['parent', 'package_directory_untrusted'];
    }

    #[DataProvider('substitutions')]
    public function testProcessRefusesSubstitutionAndPreservesUnrelatedFiles(string $point, string $failure): void
    {
        $built = $this->minimal();
        $target = $this->target($this->projection($built));
        $source = $this->area . '/author';
        $outside = $this->directory('outside');
        file_put_contents($outside . '/keep', 'untouched');
        file_put_contents($this->staging . '/unrelated', 'preserve');
        self::copy(self::fixtures() . '/modules-v2/minimal', $source);

        $mode = $point === 'author' ? 'build' : 'extract';
        [$process, $pipes] = $this->worker($point, $mode, $mode === 'build' ? $source : $built['path'], $target);
        try {
            $stopped = self::checkpoint($pipes[1]);
            switch ($point) {
                case 'author':
                    file_put_contents($source . '/module.json', ' ', FILE_APPEND);
                    break;
                case 'intake':
                    chmod($stopped, 0600);
                    $bytes = file_get_contents($stopped);
                    file_put_contents($stopped, substr_replace($bytes, '[', 2048, 1));
                    chmod($stopped, 0400);
                    break;
                case 'extracted':
                    file_put_contents(dirname($stopped) . '/artifact/module.json', ' ', FILE_APPEND);
                    break;
                case 'parent':
                    rmdir($stopped);
                    symlink($outside, $stopped);
                    break;
            }
            fwrite($pipes[0], "\n");
            self::assertSame($failure, self::message($pipes[1]));
        } finally {
            self::finish($process, $pipes);
        }
        self::assertSame(['.', '..', 'keep'], scandir($outside));
        self::assertSame('untouched', file_get_contents($outside . '/keep'));
        self::assertSame('preserve', file_get_contents($this->staging . '/unrelated'));
        self::assertFileDoesNotExist($this->staging . '/' . $target->slot);
        self::assertSame([], glob($this->staging . '/.attempt-*'));
        self::assertSame([], glob($this->output . '/.attempt-*'));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function interruptions(): iterable
    {
        yield 'extraction before completion' => ['extracting', false];
        yield 'seal before atomic rename' => ['sealing', false];
        yield 'seal after atomic rename' => ['published', true];
    }

    #[DataProvider('interruptions')]
    public function testTerminatedProcessDoesNotPublishPartialCandidate(string $point, bool $visible): void
    {
        $built = $this->minimal();
        $target = $this->target($this->projection($built));
        [$process, $pipes] = $this->worker($point, 'extract', $built['path'], $target);
        try {
            self::checkpoint($pipes[1]);
        } finally {
            $terminated = proc_terminate($process, 9);
            self::finish($process, $pipes);
        }

        self::assertTrue($terminated);
        self::assertSame($visible, is_dir($this->staging . '/' . $target->slot));
        $abandoned = glob($this->staging . '/.attempt-*');
        self::assertCount(1, $abandoned);
        $after = (new PackageExtractor())->extract($built['path'], $target, $this->staging);
        self::assertSame($visible, $after['existing']);
        self::assertSame($abandoned, glob($this->staging . '/.attempt-*'));
        self::assertSame($target->canonical, file_get_contents($after['path'] . '/target.json'));
        self::assertFileExists($after['path'] . '/artifact/src/.gitkeep');
    }

    public function testConcurrentProcessesPublishOneCandidateAndRevalidateTheOther(): void
    {
        $built = $this->minimal();
        $target = $this->target($this->projection($built));
        $first = $this->worker('concurrent', 'extract', $built['path'], $target);
        $second = $this->worker('concurrent', 'extract', $built['path'], $target);
        try {
            self::checkpoint($first[1][1]);
            self::checkpoint($second[1][1]);
            fwrite($first[1][0], "\n");
            fwrite($second[1][0], "\n");
            $outcomes = [self::message($first[1][1]), self::message($second[1][1])];
            sort($outcomes, SORT_STRING);
            self::assertSame(['existing', 'sealed'], $outcomes);
        } finally {
            self::finish(...$first);
            self::finish(...$second);
        }

        self::assertSame(['.', '..', '.g2-lock', $target->slot], scandir($this->staging));
        self::assertSame($target->canonical, file_get_contents($this->staging . '/' . $target->slot . '/target.json'));
    }

    /** @return array{resource, array{resource, resource, resource}} */
    private function worker(string $point, string $mode, string $source, PackageTarget $target): array
    {
        $vendor = array_key_first(ClassLoader::getRegisteredLoaders());
        $locator = (new ReflectionClass(LocatorInterface::class))->getFileName();
        self::assertIsString($vendor);
        self::assertIsString($locator);
        $targetPath = $this->area . '/pin.json';
        file_put_contents($targetPath, $target->canonical);
        $proc = proc_open(
            [PHP_BINARY, '-r', self::WORKER, $vendor . '/autoload.php', dirname(__DIR__, 5), dirname($locator, 2),
                $point, $mode, $source, $targetPath, $mode === 'build' ? $this->output : $this->staging],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($proc);

        return [$proc, $pipes];
    }

    /** @param resource $stdout */
    private static function checkpoint($stdout): string
    {
        $message = self::message($stdout);
        self::assertStringStartsWith('checkpoint ', $message);

        return substr($message, strlen('checkpoint '));
    }

    /** @param resource $stdout */
    private static function message($stdout): string
    {
        $read = [$stdout];
        $write = $except = null;
        self::assertSame(1, stream_select($read, $write, $except, 10));
        $line = fgets($stdout);
        self::assertIsString($line);

        return rtrim($line, "\r\n");
    }

    /**
     * @param resource $process
     * @param array{resource, resource, resource} $pipes
     */
    private static function finish($process, array $pipes): void
    {
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);
    }

    // Hooks pause a separate PHP process around its real local filesystem calls.
    private const WORKER = <<<'PHP'
        namespace Codemonster\Cms\Support\Distribution\Package;

        function checkpoint(string $point, string $path): void {
            if ($GLOBALS['argv'][4] === $point) {
                fwrite(STDOUT, "checkpoint " . $path . "\n");
                fgets(STDIN);
            }
        }

        function fsync($handle): bool {
            $ok = \fsync($handle);
            if ($ok) {
                $uri = stream_get_meta_data($handle)['uri'];
                if (str_ends_with($uri, '/output.tar')) { checkpoint('author', $uri); }
                if (str_ends_with($uri, '/candidate/target.json')) { checkpoint('extracted', $uri); }
                if (str_ends_with($uri, '/candidate/artifact/module.json')) { checkpoint('extracting', $uri); }
            }
            return $ok;
        }

        function rewind($handle): bool {
            $uri = stream_get_meta_data($handle)['uri'];
            if (str_ends_with($uri, '/intake.tar')) { checkpoint('intake', $uri); }
            return \rewind($handle);
        }

        function flock($handle, int $operation): bool {
            if ($operation === LOCK_EX) { checkpoint('concurrent', stream_get_meta_data($handle)['uri']); }
            return \flock($handle, $operation);
        }

        function mkdir(string $path, int $permissions): bool {
            $made = \mkdir($path, $permissions);
            if ($made && str_ends_with($path, '/candidate/artifact/src')) { checkpoint('parent', $path); }
            return $made;
        }

        function rename(string $from, string $to): bool {
            if (str_ends_with($from, '/candidate')) { checkpoint('sealing', $from); }
            $renamed = \rename($from, $to);
            if ($renamed && str_ends_with($from, '/candidate')) { checkpoint('published', $to); }
            return $renamed;
        }

        $loader = require $argv[1];
        $loader->addPsr4('Codemonster\\Cms\\Support\\', $argv[2] . '/app/Support');
        $loader->addPsr4('Codemonster\\Cms\\Modules\\', $argv[2] . '/app/Modules');
        $loader->addPsr4('Codemonster\\View\\', $argv[3]);
        try {
            if ($argv[5] === 'build') {
                (new PackageBuilder())->build($argv[6], $argv[8], PackageKind::Module, 'codemonster/minimal');
                fwrite(STDOUT, "built\n");
            } else {
                $raw = file_get_contents($argv[7]);
                $target = new PackageTarget($raw, hash('sha256', $raw));
                $result = (new PackageExtractor())->extract($argv[6], $target, $argv[8]);
                fwrite(STDOUT, $result['existing'] ? "existing\n" : "sealed\n");
            }
        } catch (PackageError $error) {
            fwrite(STDOUT, $error->getMessage() . "\n");
        }
        PHP;
}
