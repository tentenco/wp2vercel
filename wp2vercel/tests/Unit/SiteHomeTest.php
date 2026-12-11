<?php

declare(strict_types=1);

namespace WP2Vercel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP2Vercel\Crawl\UrlFilter;
use WP2Vercel\Url\SiteHome;

final class SiteHomeTest extends TestCase
{
    public function testJoinsPathsOntoTheSavedHome(): void
    {
        self::assertSame('https://cms.example.com/', SiteHome::join('https://cms.example.com'));
        self::assertSame('https://cms.example.com/', SiteHome::join('https://cms.example.com/', '/'));
        self::assertSame('https://cms.example.com/sitemap_index.xml', SiteHome::join('https://cms.example.com', '/sitemap_index.xml'));
        self::assertSame('https://example.com/blog/robots.txt', SiteHome::join('https://example.com/blog/', 'robots.txt'));
    }

    public function testEveryLanguageBelongsToTheSiteWhenTheHomeHasNoLanguageFolder(): void
    {
        $site = new UrlFilter([], false, null, '', [], [], ['en', 'zh']);
        self::assertTrue($site->allows('/en/about/'));
        self::assertTrue($site->allows('/zh/about/'));

        $oneLanguage = new UrlFilter([], false, null, '/zh', [], [], ['en', 'zh']);
        self::assertFalse($oneLanguage->allows('/en/about/'));
    }

    public function testTheRootRedirectIsRememberedBetweenPublishes(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'w2v-meta');
        $meta = \WP2Vercel\Output\SiteMeta::load($file);
        $meta->setHome('/zh/');
        $meta->save();

        self::assertSame('/zh/', \WP2Vercel\Output\SiteMeta::load($file)->home());
        $config = (new \WP2Vercel\Redirects\VercelConfig(true, [], [], '/zh/'))->toArray();
        self::assertSame(['source' => '/', 'destination' => '/zh/', 'statusCode' => 307], $config['redirects'][0]);
        unlink($file);
    }
}
