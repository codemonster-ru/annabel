<?php

declare(strict_types=1);

namespace Codemonster\Razor\Tests;

use Codemonster\Razor\Compiler;
use Codemonster\Razor\Components\ComponentRegistry;
use Codemonster\Razor\Exceptions\RazorException;
use Codemonster\Razor\RazorEngine;
use Codemonster\View\Contracts\SupportsInspectionInterface;
use Codemonster\View\Locator\DefaultLocator;
use Error;
use PHPUnit\Framework\TestCase;

final class ViewCompatibilityTest extends TestCase
{
    public function testEngineReportsTheExistingViewInspectionRequirement(): void
    {
        if (interface_exists(SupportsInspectionInterface::class)) {
            $locator = new DefaultLocator(sys_get_temp_dir());
            $engine = new RazorEngine($locator);
            self::assertSame($locator, $engine->getLocator());
            self::assertSame(['razor.php'], $engine->getExtensions());

            return;
        }

        $this->expectException(Error::class);
        $this->expectExceptionMessage('RazorEngine requires codemonster-ru/view 2.1.0 or later');
        class_exists(RazorEngine::class);
    }

    public function testStandaloneCompilerReportsOriginalSourceWithoutViewInspection(): void
    {
        $root = (realpath(sys_get_temp_dir()) ?: sys_get_temp_dir()) . '/razor-compat-' . bin2hex(random_bytes(6));
        mkdir($root, 0700);
        $source = $root . '/view.razor.php';

        try {
            $compiler = new Compiler($root, new ComponentRegistry());
            file_put_contents($source, '<p>{{ $title }}</p>');
            $compiled = $compiler->compile($source);
            self::assertFileExists($compiled);

            file_put_contents($source, "lead\n@if()");
            $this->expectException(RazorException::class);
            $this->expectExceptionMessage($source . ':2');
            $compiler->compile($source);
        } finally {
            foreach (glob($root . '/*.php') ?: [] as $file) {
                unlink($file);
            }
            rmdir($root);
        }
    }
}
