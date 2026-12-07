<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Unit\Support\Distribution;

use Codemonster\Cms\Support\Distribution\Protocol\ProtectedTrustStore;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

final class ProtectedTrustStoreTest extends ProtocolTestCase
{
    public function testExactInitialIntentCanResumeItsWrittenSnapshot(): void
    {
        $state = ['policyGeneration' => 1, 'policySha256' => hash('sha256', 'fixture policy')];
        $bytes = json_encode(['revision' => 1, 'state' => $state], JSON_THROW_ON_ERROR);
        $digest = hash('sha256', $bytes);
        $this->store->requireUnprovisioned();
        $file = $this->area . '/state/' . $digest . '.json';
        self::assertSame(strlen($bytes), file_put_contents($file, $bytes));
        self::assertTrue(chmod($file, 0600));

        $this->refused('trust_state_already_present', fn () => $this->store->provision($state));
        $this->refused('trust_state_recovery_mismatch', fn () => $this->store->provisionExact(['policyGeneration' => 2]));
        $snapshot = $this->store->provisionExact($state);
        self::assertSame($digest, $snapshot->sha256);
        self::assertSame($state, $snapshot->state);
        self::assertSame($digest, $this->store->provisionExact($state)->sha256);
    }

    /** @return iterable<string,array{string,int}> */
    public static function initialInterruptions(): iterable
    {
        yield 'empty snapshot temporary' => ['state', 0];
        yield 'partial snapshot write' => ['state', 19];
        yield 'empty pointer temporary' => ['anchor', 0];
        yield 'partial pointer write' => ['anchor', 19];
    }

    #[DataProvider('initialInterruptions')]
    public function testExactInitialIntentRestartsItsInterruptedWrite(string $directory, int $written): void
    {
        $state = ['policyGeneration' => 1, 'policySha256' => hash('sha256', 'fixture policy')];
        $bytes = json_encode(['revision' => 1, 'state' => $state], JSON_THROW_ON_ERROR);
        $digest = hash('sha256', $bytes);
        $pointer = json_encode(['revision' => 1, 'sha256' => $digest], JSON_THROW_ON_ERROR);
        $this->store->requireUnprovisioned();
        if ($directory === 'anchor') {
            $this->writeProtected($this->area . '/state/' . $digest . '.json', $bytes);
        }
        $temporary = $this->area . '/' . $directory . '/.pending-' . str_repeat('a', 32);
        $this->writeProtected($temporary, substr($directory === 'state' ? $bytes : $pointer, 0, $written));

        $this->refused('trust_state_already_present', fn () => $this->store->provision($state));
        $resumed = $this->store->provisionExact($state);
        self::assertSame($digest, $resumed->sha256);
        self::assertSame($state, $resumed->state);
        self::assertFileDoesNotExist($temporary);
        self::assertSame($pointer, file_get_contents($this->area . '/anchor/anchor'));
    }

    public function testExactInitialRecoveryDoesNotRemoveUnknownOrUnprotectedResidue(): void
    {
        $state = ['policyGeneration' => 1];
        $this->store->requireUnprovisioned();
        $temporary = $this->area . '/state/.pending-' . str_repeat('a', 32);
        $this->writeProtected($temporary, '{"revision":2');
        $this->refused('trust_state_recovery_mismatch', fn () => $this->store->provisionExact($state));
        self::assertSame('{"revision":2', file_get_contents($temporary));

        $this->writeProtected($temporary, '{"revision":1');
        $unexpected = $this->area . '/anchor/other';
        $this->writeProtected($unexpected, '');
        $this->refused('trust_state_recovery_mismatch', fn () => $this->store->provisionExact($state));
        self::assertFileExists($temporary);
        self::assertFileExists($unexpected);
        self::assertTrue(unlink($unexpected));

        self::assertTrue(link($temporary, $this->area . '/linked'));
        $this->refused('trust_state_path_unprotected', fn () => $this->store->provisionExact($state));
        self::assertFileExists($temporary);
        self::assertFileDoesNotExist($this->area . '/anchor/anchor');
    }

    private function writeProtected(string $path, string $bytes): void
    {
        self::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        self::assertTrue(chmod($path, 0600));
    }

    public function testStateRestoreCannotLowerExistingProtectedAnchor(): void
    {
        $foundation = $this->provision();
        $old = $this->store->load();
        $catalogue = $this->catalogue([$this->release()]);
        $foundation->acceptFreshness($this->freshness($catalogue), true);
        $sameAnchor = $this->store->load();
        $newFile = $this->area . '/state/' . $sameAnchor->sha256 . '.json';
        $oldBytes = file_get_contents($this->area . '/state/' . $old->sha256 . '.json');
        $newBytes = file_get_contents($newFile);

        // A stale state restore with the newer anchor cannot grant work.
        file_put_contents($newFile, $oldBytes);
        $this->refused('trust_state_anchor_mismatch', fn () => $this->store->load());
        $this->refused('trust_state_anchor_mismatch', fn () => $foundation->acceptFreshness($this->freshness($catalogue), true));
        file_put_contents($newFile, $newBytes);
        self::assertSame($sameAnchor->sha256, $this->store->load()->sha256);

        unlink($this->area . '/anchor/anchor');
        $this->refused('trust_anchor_missing', fn () => $this->store->load());
        $this->refused('trust_state_already_present', fn () => $this->store->provision($old->state));
    }

    public function testInterruptedPublicationRequiresAnIndependentExactConfirmation(): void
    {
        $foundation = $this->provision();
        $catalogue = $this->catalogue([]);
        $fresh = $this->freshness($catalogue);
        $previousAnchor = file_get_contents($this->area . '/anchor/anchor');

        $foundation->acceptFreshness($fresh, true);
        $nextAnchor = file_get_contents($this->area . '/anchor/anchor');

        // Fault fixture at the boundary between two atomic pointer renames.
        file_put_contents($this->area . '/anchor/pending', $nextAnchor);
        chmod($this->area . '/anchor/pending', 0600);
        file_put_contents($this->area . '/anchor/anchor', $previousAnchor);
        $this->refused('trust_state_interrupted', fn () => $this->store->load());
        $this->refused('trust_state_interrupted', fn () => $foundation->acceptCatalogue($catalogue, $fresh, true));
        $this->refused('trust_state_recovery_mismatch', fn () => $this->store->recoverInterrupted(json_decode($previousAnchor, true, flags: JSON_THROW_ON_ERROR)));
        $after = $this->store->recoverInterrupted(json_decode($nextAnchor, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(hash('sha256', $fresh), $after->state['freshness']['stamp']['sha256']);
        self::assertFileDoesNotExist($this->area . '/anchor/pending');

        // Crash after the new anchor was committed, before the marker was removed.
        file_put_contents($this->area . '/anchor/pending', $nextAnchor);
        chmod($this->area . '/anchor/pending', 0600);
        self::assertSame($after->sha256, $this->store->load()->sha256);
        self::assertFileDoesNotExist($this->area . '/anchor/pending');
        self::assertSame(hash('sha256', $catalogue), $this->foundation()->acceptCatalogue($catalogue, $fresh, true)['sha256']);
    }

    public function testAnOlderRunningProcessCannotOverwriteAcceptedFreshness(): void
    {
        $foundation = $this->provision();
        [$process, $pipes] = $this->openWriter('concurrent');
        try {
            self::assertSame("loaded\n", self::readWriter($pipes[1]));
            $fresh = $this->freshness($this->catalogue([]));
            $foundation->acceptFreshness($fresh, true);
            fwrite($pipes[0], "\n");
            self::assertSame("trust_state_stale_writer\n", self::readWriter($pipes[1]));
            self::assertSame(hash('sha256', $fresh), $this->store->load()->state['freshness']['stamp']['sha256']);
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            self::assertSame(0, proc_close($process));
        }
    }

    public function testTerminatedWriterLeavesAnInterruptedCommitForRecovery(): void
    {
        $this->provision();
        $before = $this->store->load();
        $state = $before->state;
        ++$state['clockFloor'];
        $revision = $before->revision + 1;
        $bytes = json_encode(['revision' => $revision, 'state' => $state], JSON_THROW_ON_ERROR);
        $expected = ['revision' => $revision, 'sha256' => hash('sha256', $bytes)];
        $anchor = file_get_contents($this->area . '/anchor/anchor');

        [$process, $pipes] = $this->openWriter('interrupt');
        try {
            self::assertSame("loaded\n", self::readWriter($pipes[1]));
            fwrite($pipes[0], "\n");
            self::assertSame("pending synced\n", self::readWriter($pipes[1]));
        } finally {
            $terminated = proc_terminate($process, 9);
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }

        self::assertTrue($terminated);
        self::assertSame($anchor, file_get_contents($this->area . '/anchor/anchor'));
        $restarted = new ProtectedTrustStore($this->area . '/state', $this->area . '/anchor');
        $this->refused('trust_state_interrupted', fn () => $restarted->load());
        $recovered = $restarted->recoverInterrupted($expected);
        self::assertSame($expected['sha256'], $recovered->sha256);
        self::assertSame($state, $recovered->state);
        self::assertFileDoesNotExist($this->area . '/anchor/pending');
    }

    /** @return array{resource, array{resource, resource, resource}} */
    private function openWriter(string $mode): array
    {
        $source = dirname((new ReflectionClass(ProtectedTrustStore::class))->getFileName());
        $program = <<<'PHP'
            namespace Codemonster\Cms\Support\Distribution\Protocol;

            function fsync($handle): bool {
                $synced = \fsync($handle);
                $path = $GLOBALS['argv'][3];
                if ($synced && $GLOBALS['argv'][4] === 'interrupt'
                    && stream_get_meta_data($handle)['uri'] === $path && is_file($path . '/pending')
                ) {
                    fwrite(STDOUT, "pending synced\n");
                    fgets(STDIN);
                }

                return $synced;
            }

            spl_autoload_register(static function (string $class) use ($argv): void {
                $prefix = 'Codemonster\\Cms\\Support\\Distribution\\Protocol\\';
                if (str_starts_with($class, $prefix)) {
                    require $argv[1] . '/' . substr($class, strlen($prefix)) . '.php';
                }
            });
            $store = new ProtectedTrustStore($argv[2], $argv[3]);
            $previous = $store->load();
            fwrite(STDOUT, "loaded\n");
            fgets(STDIN);
            try {
                $next = $previous->state;
                $next['clockFloor'] += 1;
                $store->advance($previous, $next);
                fwrite(STDOUT, "committed\n");
            } catch (ProtocolError $e) {
                fwrite(STDOUT, $e->getMessage() . "\n");
            }
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-r', $program, $source, $this->area . '/state', $this->area . '/anchor', $mode],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        return [$process, $pipes];
    }

    /** @param resource $stdout */
    private static function readWriter($stdout): string|false
    {
        $read = [$stdout];
        $write = $except = null;
        self::assertSame(1, stream_select($read, $write, $except, 10), 'The independent writer did not respond.');

        return fgets($stdout);
    }

    public function testProtectedPathRejectsSymlinkAndGroupContribution(): void
    {
        $this->provision();
        $lock = $this->area . '/anchor/lock';
        link($lock, $lock . '-alias');
        $this->refused('trust_state_path_unprotected', fn () => $this->store->load());
        unlink($lock . '-alias');
        chmod($this->area . '/anchor/anchor', 0660);
        $this->refused('trust_state_path_unprotected', fn () => $this->store->load());
        rename($this->area . '/anchor/anchor', $this->area . '/pointer');
        symlink($this->area . '/pointer', $this->area . '/anchor/anchor');
        $this->refused('trust_state_path_unprotected', fn () => $this->store->load());
    }
}
