<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Integration;

use Codemonster\Cms\Modules\Pages\Controllers\SitemapController;
use Codemonster\Cms\Modules\Pages\Models\Page;
use Codemonster\Database\Connection;
use Codemonster\Http\Request;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SitemapTest extends TestCase
{
    public function testListsCanonicalPublishedPagesUsingTheLiveWindow(): void
    {
        $database = $this->pages();
        foreach ([
            ['slug' => 'home', 'is_active' => 1, 'active_from' => null, 'active_until' => null],
            ['slug' => 'news-feature', 'is_active' => 1, 'active_from' => '2000-01-01 00:00:00', 'active_until' => null],
            ['slug' => 'draft', 'is_active' => 0, 'active_from' => null, 'active_until' => null],
            ['slug' => 'future', 'is_active' => 1, 'active_from' => '2999-01-01 00:00:00', 'active_until' => null],
            ['slug' => 'expired', 'is_active' => 1, 'active_from' => null, 'active_until' => '2000-01-01 00:00:00'],
            ['slug' => '../bad?name', 'is_active' => 1, 'active_from' => null, 'active_until' => null],
        ] as $row) {
            $database->table('pages')->insert($row);
        }
        $controller = new SitemapController();
        $response = $controller->index(new Request('GET', '/sitemap.xml', headers: ['Host' => 'wrong.example.test']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/xml; charset=UTF-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame([
            'https://cms.example.test/',
            'https://cms.example.test/pages/news-feature',
        ], $this->locations((string) $response->getContent()));

        config(['cms.origin' => 'https://cms.example.test/path']);
        self::assertSame(503, $controller->index(new Request('GET', '/sitemap.xml'))->getStatusCode());
    }

    public function testShardsLargeSitemapsWithoutDroppingPublishedPages(): void
    {
        $database = $this->pages();
        for ($number = 1; $number <= 5_001; $number++) {
            $database->table('pages')->insert(['slug' => 'entry-' . $number, 'is_active' => 1]);
        }
        $controller = new SitemapController();
        $index = $controller->index(new Request('GET', '/sitemap.xml'));
        self::assertStringContainsString('<sitemapindex ', (string) $index->getContent());
        self::assertSame([
            'https://cms.example.test/sitemap.xml?part=1',
            'https://cms.example.test/sitemap.xml?part=2',
        ], $this->locations((string) $index->getContent()));

        $first = $controller->index(new Request('GET', '/sitemap.xml', query: ['part' => '1']));
        self::assertCount(5_000, $this->locations((string) $first->getContent()));
        $second = $controller->index(new Request('GET', '/sitemap.xml', query: ['part' => '2']));
        self::assertSame(['https://cms.example.test/pages/entry-5001'], $this->locations((string) $second->getContent()));
        self::assertSame(404, $controller->index(new Request('GET', '/sitemap.xml', query: ['part' => '3']))->getStatusCode());
        self::assertSame(404, $controller->index(new Request('GET', '/sitemap.xml', query: ['part' => ['1']]))->getStatusCode());
    }

    private function pages(): Connection
    {
        require dirname(__DIR__, 2) . '/bootstrap/app.php';
        config(['cms.origin' => 'https://cms.example.test']);
        $database = new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
        $database->statement('CREATE TABLE pages (id INTEGER PRIMARY KEY, slug TEXT, is_active INTEGER, active_from TEXT, active_until TEXT)');
        Page::setConnectionResolver(static fn () => $database);

        return $database;
    }

    /** @return list<string> */
    private function locations(string $xml): array
    {
        preg_match_all('~<loc>(.*?)</loc>~', $xml, $matches);

        return $matches[1];
    }
}
