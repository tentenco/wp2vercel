<?php

declare(strict_types=1);

namespace WP2Vercel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP2Vercel\Rewrite\PageCleanup;

final class PageCleanupTest extends TestCase
{
    public function testGeneratorTagsOfPluginsAreRemoved(): void
    {
        $html = "<head>\n<meta name=\"generator\" content=\"WPML ver:4.7.4 stt:1,62;\" />\n<meta content=\"Elementor 3.30\" name='generator'>\n<meta name=\"description\" content=\"About us\">\n</head>";

        $out = PageCleanup::apply($html);

        self::assertStringNotContainsString('WPML ver', $out);
        self::assertStringNotContainsString('Elementor 3.30', $out);
        self::assertStringContainsString('<meta name="description" content="About us">', $out);
    }

    public function testNoncesBecomeTheSameOnEveryExport(): void
    {
        $first = $this->page('a1b2c3d4e5', 'f6a7b8c9d0');
        $second = $this->page('0f9e8d7c6b', '1a2b3c4d5e');

        self::assertSame(PageCleanup::apply($first), PageCleanup::apply($second));
        self::assertStringNotContainsString('a1b2c3d4e5', PageCleanup::apply($first));
        self::assertStringNotContainsString('f6a7b8c9d0', PageCleanup::apply($first));
    }

    public function testValuesThatAreNotNoncesStayAsTheyAre(): void
    {
        $html = '<script>var cfg = {"version":"a1b2c3d4e5","nonceless":true,"id":"1234567890ab"};</script>'
            . '<input type="hidden" name="post_id" value="abcdef1234">'
            . '<a href="/page/?ref=a1b2c3d4e5">x</a>'
            . '<div data-annonce="a234567890"></div>'
            . '<script>var x = {"annonce_id":"a155550199","nonce_expires":"a1b2c3d4e5","wcStoreApiNonceTimestamp":"1764500000"};</script>'
            . '<meta data-name="generator" content="x"><meta name="description" content="Brand name = generator">';

        self::assertSame($html, PageCleanup::apply($html));
    }

    public function testOnlyTheValueOfANonceFieldChanges(): void
    {
        $html = '<input name="_wpnonce" value="a1b2c3d4e5" data-value="b234567890">';

        self::assertSame('<input name="_wpnonce" value="0000000000" data-value="b234567890">', PageCleanup::apply($html));
    }

    public function testNoncesInEncodedAttributesLinksAndEscapedJsonAreFound(): void
    {
        $html = '<a href="/x/?a=1&#038;_wpnonce=a1b2c3d4e5">x</a><a href="/y?_ajax_nonce=b1b2c3d4e5">y</a>'
            . '<div data-settings="{&quot;nonce&quot;:&quot;c1b2c3d4e5&quot;}"></div>'
            . '<script>var d="{\\\"rest_nonce\\\":\\\"d1b2c3d4e5\\\"}";var w={"wcStoreApiNonce":"e1b2c3d4e5"};</script>';

        $out = PageCleanup::apply($html);

        foreach (['a1b2c3d4e5', 'b1b2c3d4e5', 'c1b2c3d4e5', 'd1b2c3d4e5', 'e1b2c3d4e5'] as $nonce) {
            self::assertStringNotContainsString($nonce, $out);
        }
    }

    public function testAGeneratorTagWithAnAngleBracketInItsContentIsRemovedWhole(): void
    {
        self::assertSame('<p>keep</p>', PageCleanup::apply('<meta name="generator" content="a > b"><p>keep</p>'));
    }

    public function testWpmlBrowserRedirectCookieSettingsDoNotChangeTheExport(): void
    {
        $template = '<script id="wpml-browser-redirect-js-extra">var wpml_browser_redirect_params = {"cookie":{"expires":%d}};</script>'
            . '<script src="/wp-content/app.js?ver=%d" id="wpml-browser-redirect-js"></script>'
            . '<script id="theme-js">' . "document.cookie = 'theme=dark';" . '</script><a href="/zh/news/">News</a>';
        $first = PageCleanup::apply(sprintf($template, 1770000000, 1));
        self::assertSame($first, PageCleanup::apply(sprintf($template, 1770100000, 2)));
        self::assertSame('<script id="theme-js">document.cookie = \'theme=dark\';</script><a href="/zh/news/">News</a>', $first);
    }

    public function testTheWpmlLanguageCookieTimeDoesNotChangeTheExport(): void
    {
        $template = '<script id="wpml-cookie-js-extra">var wpml_cookies = {"wp-wpml_current_language":{"value":"en","expires":"%s","maxAge":86400,"path":"\\/"}};</script>';
        $first = PageCleanup::apply(sprintf($template, 'Thu, 03 Dec 2026 10:33:58 GMT'));

        self::assertSame($first, PageCleanup::apply(sprintf($template, 'Thu, 03 Dec 2026 10:47:52 GMT')));
        self::assertStringContainsString('"expires":"","maxAge":86400', $first);
        $old = '<script>var wpml_cookies = {"x":{"value":"en","expires":"Thu, 03 Dec 2026 10:33:58 GMT","path":"\\/"}};</script>';
        self::assertSame($old, PageCleanup::apply($old));
    }

    public function testAVeryLongRunOfWordsIsHandledQuickly(): void
    {
        $html = '<p>' . str_repeat('nonce-', 200000) . '</p>';
        $started = microtime(true);

        self::assertSame($html, PageCleanup::apply($html));
        self::assertLessThan(2.0, microtime(true) - $started);
    }

    private function page(string $nonce, string $other): string
    {
        return '<script>var wpApiSettings = {"root":"\/wp-json\/","nonce":"' . $nonce . '"};</script>'
            . '<script>wp.apiFetch.use( wp.apiFetch.createNonceMiddleware( "' . $nonce . '" ) );</script>'
            . '<script>var ajax = {"ajax_url":"\/x","search_nonce":"' . $other . '","data":"{\"rest_nonce\":\"' . $other . '\"}"};'
            . 'var cfg = { nonce: \'' . $nonce . '\' };</script>'
            . '<form><input type="hidden" id="_wpnonce" name="_wpnonce" value="' . $nonce . '" />'
            . '<input type="hidden" value="' . $other . '" name="my_form_nonce"></form>'
            . '<button data-nonce="' . $other . '">Load more</button>'
            . '<a href="/logout/?action=x&amp;_wpnonce=' . $nonce . '">x</a>';
    }
}
