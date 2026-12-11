<?php

declare(strict_types=1);

namespace WP2Vercel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP2Vercel\Crawl\ApiDependencies;
use WP2Vercel\Crawl\UrlFilter;
use WP2Vercel\Url\Origin;
use WP2Vercel\Url\UrlResolver;

final class ApiDependenciesTest extends TestCase
{
    public function testLocalAjaxAndEscapedRestPathsAreReported(): void
    {
        $filter = new UrlFilter([], true, null, '', [], [], [], '/wp', 'site-api');
        $origin = new Origin('https://cms.example.test');
        $source = '<script>fetch("\/zh\/wp\/site-api\/wp\/v2\/posts?page=2");</script>'
            . '<form action="https://cms.example.test/wp/wp-admin/admin-ajax.php?action=more&amp;page=2"></form>';
        self::assertSame(['REST API', 'admin-ajax'], ApiDependencies::find($source, $origin, $filter));
        self::assertSame(['REST API'], ApiDependencies::find('fetch("/?rest_route=%2Fwp%2Fv2%2Fposts")', $origin, $filter));
        self::assertSame(['REST API'], ApiDependencies::find('wp.apiFetch({path: "/wp/v2/posts"});', $origin, $filter));
    }

    public function testExternalAndStaticUrlsDoNotTriggerWarnings(): void
    {
        $filter = new UrlFilter([], true, null);
        $origin = new Origin('https://cms.example.test');
        $source = 'fetch("https://public.example.test/wp-json/wp/v2/posts");fetch("//api.example.test/wp-admin/admin-ajax.php");'
            . 'fetch("/_wp2vercel-api/news-page-2.json");fetch("/docs/wp-json/");';
        self::assertSame([], ApiDependencies::find($source, $origin, $filter));
    }

    public function testRestQueriesAreNotReducedToAssetUrls(): void
    {
        $resolver = new UrlResolver(new Origin('https://cms.example.test'));
        self::assertNull($resolver->resolve('/data.json?rest%5Froute=/wp/v2/posts'));
        self::assertSame('https://cms.example.test/data.json', $resolver->resolve('/data.json?ver=1'));
    }
}
