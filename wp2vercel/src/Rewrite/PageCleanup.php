<?php

declare(strict_types=1);

namespace WP2Vercel\Rewrite;

final class PageCleanup
{
    public const PLACEHOLDER = '0000000000';

    private const QUOTE = '(?:\\\\{0,7}["\']|&quot;|&#0?34;|&#0?39;)';
    private const NONCE_KEY = '(?:(?:[A-Za-z0-9_\-]{0,40}[_\-])?(?:nonce|Nonce|NONCE)|_?wpnonce|[A-Za-z0-9]{0,40}[a-z0-9]Nonce)';
    private const NONCE_VALUE = '(?=[0-9]{0,9}[a-f])[0-9a-f]{10}';
    private const META_TAG = '~<meta\b(?:\s+[^\s=>/]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+))?)*+\s*/?>[ \t]*\r?\n?~i';
    private const GENERATOR_NAME = '~\sname\s*=\s*(["\']?)generator\1(?=[\s/>])~i';
    private const INPUT_TAG = '~<input\b(?:\s+[^\s=>/]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+))?)*+\s*/?>~i';
    private const NONCE_NAME = '~\sname\s*=\s*(["\']?)' . self::NONCE_KEY . '\1(?=[\s/>])~';
    private const INPUT_VALUE = '~(\svalue\s*=\s*(["\']?))' . self::NONCE_VALUE . '(?=\2(?:[\s/>]|$))~';
    private const NONCE_MIDDLEWARE = '~(createNonceMiddleware\(\s*["\'])' . self::NONCE_VALUE . '(?=["\'])~';
    private const NONCE_QUERY = '~((?:[?&]|&amp;|&#0?38;)(?:_wpnonce|_ajax_nonce|nonce)=)' . self::NONCE_VALUE . '(?![0-9a-f])~';
    private const WPML_BROWSER_REDIRECT = '~<script\b[^>]*\sid\s*=\s*(["\'])wpml-browser-redirect-js(?:-extra|-before|-after)?\1[^>]*>.*?</script\s*>[ \t]*\r?\n?~is';

    private const WPML_COOKIE_EXPIRES = '~("expires":)"[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT"(?=,"maxAge":\d+[,}])~';

    public static function apply(string $html): string
    {
        $html = preg_replace(self::WPML_BROWSER_REDIRECT, '', $html) ?? $html;
        if (str_contains($html, 'wpml_cookies')) {
            $html = preg_replace(self::WPML_COOKIE_EXPIRES, '${1}""', $html) ?? $html;
        }
        $html = preg_replace_callback(
            self::META_TAG,
            static fn(array $match): string => preg_match(self::GENERATOR_NAME, $match[0]) === 1 ? '' : $match[0],
            $html
        ) ?? $html;
        if (stripos($html, 'nonce') === false) {
            return $html;
        }
        $html = preg_replace(self::keyedValue(), '${1}' . self::PLACEHOLDER, $html) ?? $html;
        $html = preg_replace_callback(
            self::INPUT_TAG,
            static fn(array $match): string => preg_match(self::NONCE_NAME, $match[0]) === 1
                ? (preg_replace(self::INPUT_VALUE, '${1}' . self::PLACEHOLDER, $match[0], 1) ?? $match[0])
                : $match[0],
            $html
        ) ?? $html;
        $html = preg_replace(self::NONCE_MIDDLEWARE, '${1}' . self::PLACEHOLDER, $html) ?? $html;
        return preg_replace(self::NONCE_QUERY, '${1}' . self::PLACEHOLDER, $html) ?? $html;
    }

    private static function keyedValue(): string
    {
        return '~((?<![A-Za-z0-9_\-])' . self::QUOTE . '?' . self::NONCE_KEY . self::QUOTE . '?\s{0,3}[:=]\s{0,3}' . self::QUOTE . ')'
            . self::NONCE_VALUE . '(?=' . self::QUOTE . ')~';
    }
}
