<?php

declare(strict_types=1);

namespace WP2Vercel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP2Vercel\Url\PostDependents;

final class LanguageSitemapsTest extends TestCase
{
    public function testEachLanguageFolderGetsItsSitemaps(): void
    {
        $urls = PostDependents::languageSitemaps(
            ['https://example.com/en/', 'https://example.com/zh', 'https://example.com/'],
            'https://example.com/'
        );

        self::assertSame([
            'https://example.com/en/sitemap_index.xml',
            'https://example.com/en/wp-sitemap.xml',
            'https://example.com/en/sitemap.xml',
            'https://example.com/zh/sitemap_index.xml',
            'https://example.com/zh/wp-sitemap.xml',
            'https://example.com/zh/sitemap.xml',
        ], $urls);
    }

    public function testOtherSitesAndTheRootAreLeftOut(): void
    {
        self::assertSame([], PostDependents::languageSitemaps(['https://other.example/en/', '', 'https://example.com'], 'https://example.com'));
        self::assertSame([], PostDependents::languageSitemaps([], 'https://example.com/'));
    }
}
