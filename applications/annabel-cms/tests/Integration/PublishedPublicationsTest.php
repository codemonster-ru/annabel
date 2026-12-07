<?php

declare(strict_types=1);

namespace Codemonster\Cms\Tests\Integration;

use Codemonster\Annabel\Application;
use Codemonster\Cms\Modules\Pages\Models\Page;
use Codemonster\Cms\Modules\Settings\Services\SiteCalendar;
use Codemonster\Cms\Support\Publications\PublishedPublications;
use Codemonster\Database\DatabaseManager;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PublishedPublicationsTest extends TestCase
{
    public function testListsOnlyPublishedArticlesAndNewsAndProtectsUnpublishedRubrics(): void
    {
        $catalogue = $this->catalogue();
        $calendar = new SiteCalendar('America/New_York', 'd.m.Y', 'g:i A');
        $cover = str_repeat('a', 32);
        db()->table('media_files')->insert(['id' => $cover, 'name' => 'cover', 'alt' => 'A cover', 'width' => 80, 'height' => 40]);
        $this->page(1, 'blog');
        $this->page(2, 'article');
        $this->page(3, 'news', ['active_from' => '2001-02-03 04:00:00']);
        $this->page(4, 'draft', ['is_active' => 0]);
        $this->page(5, 'future', ['active_from' => '2999-01-01 00:00:00']);
        $this->page(6, 'ended', ['active_until' => '1999-01-01 00:00:00']);
        foreach (['articles', 'news', 'unpublished'] as $index => $slug) {
            db()->table('publication_categories')->insert(['id' => $index + 1, 'name' => ucfirst($slug), 'slug' => $slug]);
        }
        foreach ([2 => 1, 3 => 2, 4 => 3, 5 => 3, 6 => 3] as $page => $category) {
            $this->publication($page, $category === 2 ? 'news' : 'article', $page === 2 ? $cover : null);
            db()->table('page_publication_categories')->insert(['page_id' => $page, 'category_id' => $category]);
        }

        $landing = $catalogue->listing('blog', null, null, $calendar);
        self::assertNotNull($landing);
        self::assertSame('/pages/blog', $landing['canonicalPath']);
        self::assertSame(['/pages/news', '/pages/article'], array_column($landing['cards'], 'url'));
        self::assertSame(['news', 'article'], array_column($landing['cards'], 'kind'));
        self::assertSame('2001-02-03T04:00:00+00:00', $landing['cards'][0]['date']);
        self::assertSame('02.02.2001 11:00 PM', $landing['cards'][0]['dateLabel']);
        self::assertSame(['Articles', 'News'], array_column($landing['rubrics'], 'name'));
        self::assertSame('/media/' . $cover, $landing['cards'][1]['cover']['url'] ?? null);
        self::assertSame('A cover', $catalogue->detail(2, $calendar)['cover']['alt'] ?? null);
        $detail = $catalogue->detail(3, $calendar);
        self::assertSame('Public byline', $detail['author'] ?? null);
        self::assertSame($landing['cards'][0]['dateLabel'], $detail['dateLabel'] ?? null);
        self::assertNull($catalogue->detail(4, $calendar));
        self::assertNull($catalogue->detail(5, $calendar));
        self::assertNull($catalogue->detail(6, $calendar));
        self::assertNull($catalogue->listing('blog', 'unpublished', null, $calendar));

        $news = $catalogue->listing('blog', 'news', '1', $calendar);
        self::assertNotNull($news);
        self::assertSame('/pages/blog/rubrics/news', $news['canonicalPath']);
        self::assertSame('News', $news['rubric']['name'] ?? null);
        self::assertSame(['/pages/news'], array_column($news['cards'], 'url'));
    }

    public function testPaginatesTiedDatesDeterministicallyAndCanonicalizesPageOne(): void
    {
        $catalogue = $this->catalogue();
        $calendar = new SiteCalendar();
        self::assertSame([], $catalogue->listing('blog', null, null, $calendar)['cards'] ?? null);
        for ($id = 1; $id <= 13; $id++) {
            $this->page($id, 'article-' . $id);
            $this->publication($id, 'article');
        }

        $first = $catalogue->listing('blog', null, '1', $calendar);
        self::assertNotNull($first);
        self::assertCount(12, $first['cards']);
        self::assertSame('/pages/article-13', $first['cards'][0]['url']);
        self::assertSame('/pages/blog', $first['canonicalPath']);
        self::assertSame('/pages/blog?page=2', $first['next']);
        self::assertNull($first['previous']);

        $second = $catalogue->listing('blog', null, '2', $calendar);
        self::assertNotNull($second);
        self::assertSame(['/pages/article-1'], array_column($second['cards'], 'url'));
        self::assertSame('/pages/blog?page=2', $second['canonicalPath']);
        self::assertSame('/pages/blog', $second['previous']);
        self::assertNull($second['next']);
        self::assertNull($catalogue->listing('blog', null, '3', $calendar));
        self::assertNull($catalogue->listing('blog', null, '00', $calendar));
        self::assertNull($catalogue->listing('blog', null, ['1'], $calendar));
    }

    private function catalogue(): PublishedPublications
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $manager = new DatabaseManager(['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:']]]);
        $app->getContainer()->instance(DatabaseManager::class, $manager);
        Page::setConnectionResolver(static fn () => $manager->connection());

        db()->statement('CREATE TABLE pages (id INTEGER PRIMARY KEY, title TEXT, slug TEXT, is_active INTEGER, created_at TEXT, activated_at TEXT, active_from TEXT, active_until TEXT)');
        db()->statement('CREATE TABLE page_publications (page_id INTEGER PRIMARY KEY, kind TEXT, author TEXT, excerpt TEXT, cover_media_id TEXT)');
        db()->statement('CREATE TABLE publication_categories (id INTEGER PRIMARY KEY, name TEXT, slug TEXT)');
        db()->statement('CREATE TABLE page_publication_categories (page_id INTEGER, category_id INTEGER, PRIMARY KEY (page_id, category_id))');
        db()->statement('CREATE TABLE media_files (id TEXT PRIMARY KEY, name TEXT, alt TEXT, width INTEGER, height INTEGER)');

        return $app->make(PublishedPublications::class);
    }

    /** @param array<string,mixed> $values */
    private function page(int $id, string $slug, array $values = []): void
    {
        db()->table('pages')->insert($values + ['id' => $id, 'title' => $slug, 'slug' => $slug, 'is_active' => 1,
            'created_at' => '1999-01-01 00:00:00', 'activated_at' => '2000-01-01 00:00:00']);
    }

    private function publication(int $id, string $kind, ?string $cover = null): void
    {
        db()->table('page_publications')->insert(['page_id' => $id, 'kind' => $kind, 'author' => 'Public byline',
            'excerpt' => 'A publication excerpt', 'cover_media_id' => $cover]);
    }
}
