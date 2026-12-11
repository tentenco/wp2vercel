<?php

declare(strict_types=1);

namespace WP2Vercel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP2Vercel\Crawl\UrlFilter;

final class UrlFilterTest extends TestCase
{
    public function testBuiltInExclusions(): void
    {
        $filter = new UrlFilter([], false, 'author');
        foreach ([
            '/wp-admin/', '/wp-admin/admin-ajax.php', '/wp-login.php', '/xmlrpc.php', '/wp-json/wp/v2/posts',
            '/wp-comments-post.php', '/feed/', '/category/news/feed/', '/comments/feed/atom/', '/author/admin/',
            '/.env', '/.git/config', '/hello/trackback/', '/hello/embed/', '/wp-content/debug.log',
            '/wp-content/uploads/wp2vercel-abc/current/site/index.html', '/index.php/foo',
        ] as $path) {
            self::assertFalse($filter->allows($path), $path);
        }
        foreach ([
            '/', '/about/', '/wp-content/themes/t/style.css', '/wp-includes/js/a.js', '/.well-known/security.txt',
            '/feedback/', '/authority/', '/wp-admin-guide/', '/robots.txt', '/wp-sitemap.xml',
        ] as $path) {
            self::assertTrue($filter->allows($path), $path);
        }
    }

    public function testASiteUnderAPathKeepsToItsOwnPagesAndLeavesOtherSitesOut(): void
    {
        $shop = new UrlFilter([], false, 'shop/author', '/shop', ['/', '/blog2/']);
        foreach (['/shop', '/shop/', '/shop/hello/', '/shop/wp-sitemap.xml', '/wp-content/themes/t/style.css', '/wp-includes/js/a.js', '/wp-content/uploads/sites/2/a.png', '/wp-content/uploads/sites/2/anim.json', '/blog2/a.png'] as $path) {
            self::assertTrue($shop->allows($path), $path);
        }
        foreach (['/', '/blog/hello-world/', '/sample-page/', '/wp-sitemap.xml', '/robots.txt', '/blog2/', '/shop/wp-json/wp/v2/users', '/shop/wp-admin/', '/shop/author/admin/', '/shopping/', '/wp-content/uploads/sites/2/wp2vercel-abc/current/site/index.html'] as $path) {
            self::assertFalse($shop->allows($path), $path);
        }
        $main = new UrlFilter([], false, 'author', '', ['/shop/']);
        self::assertTrue($main->allows('/blog/hello-world/'));
        self::assertTrue($main->allows('/shopping/'));
        self::assertFalse($main->allows('/shop/'));
        self::assertFalse($main->allows('/shop/hello/'));
        self::assertTrue($main->allows('/shop/wp-content/uploads/sites/3/x.jpg'));
        self::assertTrue($main->allows('/shop/wp-content/uploads/sites/3/anim.json'));
    }

    public function testASiteInsideAnotherSitesPathKeepsItsOwnPages(): void
    {
        $shop = new UrlFilter([], false, null, '/network/shop', ['/network/', '/network/blog/']);
        foreach (['/network/shop/', '/network/shop/hello/', '/network/wp-content/uploads/sites/2/a.png'] as $path) {
            self::assertTrue($shop->allows($path), $path);
        }
        foreach (['/network/', '/network/about/', '/network/blog/'] as $path) {
            self::assertFalse($shop->allows($path), $path);
        }
        $main = new UrlFilter([], false, null, '/network', ['/network/shop/', '/network/blog/']);
        self::assertTrue($main->allows('/network/about/'));
        self::assertFalse($main->allows('/network/shop/hello/'));
        self::assertFalse($main->allows('/network/blog/'));
    }

    public function testASiteAtANonLatinPathKeepsItsPages(): void
    {
        $blog = new UrlFilter([], false, '博客/author', '/博客', ['/博客/商店/']);
        foreach (['/%E5%8D%9A%E5%AE%A2/', '/%E5%8D%9A%E5%AE%A2/hello/', '/%e5%8d%9a%e5%ae%a2/%E4%BD%A0%E5%A5%BD/'] as $path) {
            self::assertTrue($blog->allows($path), $path);
        }
        foreach (['/other/', '/%E5%8D%9A%E5%AE%A2/%E5%95%86%E5%BA%97/', '/%E5%8D%9A%E5%AE%A2/author/admin/', '/%E5%8D%9A%E5%AE%A2/wp-json/'] as $path) {
            self::assertFalse($blog->allows($path), $path);
        }
    }

    public function testFilesOfAContentFolderOutsideTheSitePathAreKept(): void
    {
        $blog = new UrlFilter([], false, null, '/blog', [], ['/app/uploads', '/app/plugins']);
        self::assertTrue($blog->allows('/app/uploads/2026/11/data.json'));
        self::assertTrue($blog->allows('/app/plugins/p/feed.xsl'));
        self::assertFalse($blog->allows('/about/'));
        self::assertFalse($blog->allows('/app/'));
    }

    public function testOptionalContentAndUserPatterns(): void
    {
        $filter = new UrlFilter(['/members/', '~^/tag/[a-z]+/page/~', '~broken[regex~'], true, null);
        self::assertTrue($filter->allows('/feed/'));
        self::assertTrue($filter->allows('/author/admin/'));
        self::assertFalse($filter->allows('/area/members/list/'));
        self::assertFalse($filter->allows('/tag/news/page/2/'));
        self::assertTrue($filter->allows('/tag/news/'));
        self::assertFalse($filter->allows('/x/~broken[regex~/'));
    }

    public function testALanguagePrefixDoesNotOpenTheRestApiAdminOrAuthorArchives(): void
    {
        $filter = new UrlFilter([], false, 'news/author');
        foreach ([
            '/zh/wp-json/', '/zh/wp-json/wp/v2/users', '/zh-hant/wp-json/wp/v2/posts', '/en/wp-admin/admin-ajax.php',
            '/news/author/admin/', '/zh/news/author/admin/', '/pt-br/news/author/admin/',
            '/author-sitemap.xml', '/zh/author-sitemap.xml', '/author-sitemap2.xml', '/wp-sitemap-users-1.xml',
        ] as $path) {
            self::assertFalse($filter->allows($path), $path);
        }
        foreach (['/zh/', '/zh/news/hello/', '/news/authors-we-love/', '/zh/wp-admin-guide/', '/post-sitemap.xml', '/zh/page-sitemap.xml'] as $path) {
            self::assertTrue($filter->allows($path), $path);
        }
        $shop = new UrlFilter([], false, 'shop/news/author', '/shop');
        self::assertFalse($shop->allows('/shop/zh/news/author/admin/'));
        self::assertFalse($shop->allows('/shop/zh/wp-json/wp/v2/users'));
        self::assertTrue($shop->allows('/shop/zh/news/hello/'));
    }

    public function testPagesThatOnlyMentionTheRestApiOrAnAuthorAreKept(): void
    {
        $filter = new UrlFilter([], false, 'author', '', [], [], ['english', 'zh-hant-tw']);
        foreach (['/tag/wp-admin/', '/category/wp-json/', '/docs/wp-json/', '/faq/author/', '/books/author/jane/'] as $path) {
            self::assertTrue($filter->allows($path), $path);
        }
        foreach (['/english/author/admin/', '/zh-hant-tw/author/admin/', '/de-formal/author/admin/', '/english/wp-json/wp/v2/users'] as $path) {
            self::assertFalse($filter->allows($path), $path);
        }
    }

    public function testTheWordPressInstallPathAndRestPrefixAreReserved(): void
    {
        $filter = new UrlFilter([], true, null, '', [], [], ['traditional'], '/wp', 'site-api');
        foreach (['/wp/site-api/wp/v2/posts', '/zh/wp/wp-json/wp/v2/posts', '/wp/traditional/wp-json', '/wp/zh/wp-admin/admin-ajax.php', '/zh/%77p-json/wp/v2/posts', '/wp/site-api/wp/v2/posts/index.json', '/_wp2vercel-api/news.json'] as $path) {
            self::assertFalse($filter->allows($path), $path);
        }
        self::assertTrue($filter->allows('/traditional/news/'));
        self::assertTrue($filter->allows('/wp/wp-includes/js/script.js'));
    }

    public function testAnAuthorBaseThatIsEmptyStillLeavesOutAuthorSitemaps(): void
    {
        $blog = new UrlFilter([], false, '', '/blog');
        self::assertTrue($blog->allows('/blog/blog/hello/'));
        self::assertTrue($blog->allows('/blog/jane/'));
        self::assertFalse($blog->allows('/blog/author-sitemap.xml'));
        self::assertFalse($blog->allows('/blog/wp-sitemap-users-1.xml'));
    }

    public function testAuthorSitemapsStayWhenAuthorArchivesArePublished(): void
    {
        $filter = new UrlFilter([], false, null);
        self::assertTrue($filter->allows('/author-sitemap.xml'));
        self::assertTrue($filter->allows('/zh/news/author/admin/'));
        self::assertFalse($filter->allows('/zh/wp-json/wp/v2/users'));
    }

    public function testRegularExpressionsMayCarryFlags(): void
    {
        $filter = new UrlFilter(['~/wp-json(?:/|$)~i', '~^/PRIVATE/~i', '~^/Case/~'], true, null);
        self::assertFalse($filter->allows('/private/report/'));
        self::assertFalse($filter->allows('/Private/report/'));
        self::assertFalse($filter->allows('/Case/a/'));
        self::assertTrue($filter->allows('/case/a/'));
        self::assertSame(['~broken[regex~', '~(unclosed~i', '~^/tag/~g'], UrlFilter::invalidRegexLines(['/members/', '~^/ok/~i', '~broken[regex~', '~(unclosed~i', '', '~^/tag/~g']));
    }
}
