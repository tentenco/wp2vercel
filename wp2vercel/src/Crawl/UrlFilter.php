<?php

declare(strict_types=1);

namespace WP2Vercel\Crawl;

final class UrlFilter
{
    private const ALWAYS_EXCLUDED = [
        '~/xmlrpc\.php~i',
        '~\.(?:php\d?|phtml|phar)(?:/|$)~i',
        '~(?:^|/)\.(?!well-known/)[^/]~',
        '~/trackback/?$~i',
        '~/embed/?$~i',
        '~/wp-content/uploads/(?:sites/\d+/)?wp2vercel-~i',
        '~\.(?:log|sql|sqlite|bak|env|ini)$~i',
        '~^/_wp2vercel-api(?:/|$)~',
    ];

    private const FEED = '~(?:^|/)feed(?:/(?:rss2?|atom|rdf))?/?$~i';
    private const LANGUAGE_TAG = '[a-z]{2}(?:[-_][a-z0-9]{2,8}){0,2}';
    private const AUTHOR_SITEMAPS = '~(?:^|/)(?:author-sitemap\d*\.xml|wp-sitemap-users-\d+\.xml)$~i';
    private const REGEX_LINE = '~^\~.+\~[A-Za-z\s]{0,8}$~s';

    private const PAGE_EXTENSIONS = ['', 'html', 'htm', 'xml', 'xsl', 'txt', 'json'];

    private const ASSET_FOLDER = '~/wp-(?:content|includes)/~i';

    private array $patterns;
    private array $literals = [];
    private string $homePath;
    private array $innerSites = [];
    private array $assetPaths = [];
    private string $restPath;

    public function __construct(array $userPatterns, bool $includeFeeds, ?string $authorBase, string $homePath = '', array $otherSitePaths = [], array $assetPaths = [], array $languagePrefixes = [], string $installPath = '', string $restPrefix = 'wp-json')
    {
        $this->patterns = self::ALWAYS_EXCLUDED;
        $this->homePath = self::normalized($homePath);
        $language = self::languageSegment($languagePrefixes);
        $bases = array_unique(['', $this->homePath, self::normalized($installPath)]);
        $routePrefixes = array_unique(['wp-json', trim(rawurldecode($restPrefix), '/')]);
        $routes = implode('|', array_map(static fn(string $prefix): string => preg_quote($prefix, '~'), array_filter($routePrefixes)));
        $privateBases = [];
        foreach ($bases as $base) {
            $base = preg_quote(rawurldecode($base), '~');
            $privateBases[] = $base . $language;
            $privateBases[] = $language . $base;
        }
        $privateBase = '(?:' . implode('|', array_unique($privateBases)) . ')';
        $this->restPath = '~^' . $privateBase . '/(?:' . $routes . ')(?:/|$)|/(?:' . $routes . ')/wp/v2/users(?:/|$)~i';
        $this->patterns[] = '~^' . $privateBase . '/wp-admin(?:/|$)~i';
        foreach ($otherSitePaths as $otherPath) {
            $otherPath = self::normalized((string) $otherPath);
            if ($otherPath !== '' && str_starts_with($otherPath, $this->homePath . '/')) {
                $this->innerSites[$otherPath] = true;
            }
        }
        foreach ($assetPaths as $assetPath) {
            $assetPath = self::normalized((string) $assetPath);
            if ($assetPath !== '') {
                $this->assetPaths[] = $assetPath . '/';
            }
        }
        if (!$includeFeeds) {
            $this->patterns[] = self::FEED;
        }
        if ($authorBase !== null) {
            $base = $this->withoutHomePath(self::normalized($authorBase));
            if ($base !== '') {
                $this->patterns[] = '~^' . preg_quote($this->homePath, '~') . $language . preg_quote($base, '~') . '/~i';
            }
            $this->patterns[] = self::AUTHOR_SITEMAPS;
        }
        foreach ($userPatterns as $pattern) {
            $pattern = trim((string) $pattern);
            if ($pattern === '') {
                continue;
            }
            if (self::isRegex($pattern)) {
                $this->patterns[] = $pattern;
                continue;
            }
            $this->literals[] = $pattern;
        }
    }

    public static function invalidRegexLines(array $userPatterns): array
    {
        $invalid = [];
        foreach ($userPatterns as $pattern) {
            $pattern = trim((string) $pattern);
            if ($pattern !== '' && preg_match(self::REGEX_LINE, $pattern) === 1 && !self::isRegex($pattern)) {
                $invalid[] = $pattern;
            }
        }
        return $invalid;
    }

    private static function isRegex(string $pattern): bool
    {
        return preg_match(self::REGEX_LINE, $pattern) === 1 && @preg_match($pattern, '') !== false;
    }

    private function withoutHomePath(string $path): string
    {
        if ($this->homePath !== '' && str_starts_with($path, $this->homePath . '/')) {
            return substr($path, strlen($this->homePath));
        }
        return $path === $this->homePath ? '' : $path;
    }

    private static function languageSegment(array $prefixes): string
    {
        $known = [];
        foreach ($prefixes as $prefix) {
            $prefix = trim(self::normalized((string) $prefix), '/');
            if ($prefix !== '' && !str_contains($prefix, '/')) {
                $known[] = preg_quote(rawurldecode($prefix), '~');
            }
        }
        return '(?:/(?:' . implode('|', array_merge($known, [self::LANGUAGE_TAG])) . '))?';
    }

    public function allows(string $path): bool
    {
        if ($this->isRestPath($path) || !$this->belongsToSite($path)) {
            return false;
        }
        $decoded = rawurldecode($path);
        foreach ($this->patterns as $pattern) {
            if (preg_match($pattern, $path) || ($decoded !== $path && preg_match($pattern, $decoded))) {
                return false;
            }
        }
        foreach ($this->literals as $literal) {
            if (stripos($path, $literal) !== false) {
                return false;
            }
        }
        return true;
    }

    public function isRestPath(string $path): bool
    {
        return preg_match($this->restPath, rawurldecode($path)) === 1;
    }

    private function belongsToSite(string $path): bool
    {
        if (!$this->isPage($path)) {
            return true;
        }
        $lower = strtolower($path);
        if ($this->homePath !== '' && $lower !== $this->homePath && !str_starts_with($lower, $this->homePath . '/')) {
            return false;
        }
        return !$this->insideAnotherSite($lower);
    }

    private function isPage(string $path): bool
    {
        if (!in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::PAGE_EXTENSIONS, true) || preg_match(self::ASSET_FOLDER, $path)) {
            return false;
        }
        $lower = strtolower($path);
        foreach ($this->assetPaths as $assetPath) {
            if (str_starts_with($lower, $assetPath)) {
                return false;
            }
        }
        return true;
    }

    private function insideAnotherSite(string $lowerPath): bool
    {
        if ($this->innerSites === []) {
            return false;
        }
        $prefix = '';
        foreach (explode('/', trim($lowerPath, '/')) as $segment) {
            $prefix .= '/' . $segment;
            if (isset($this->innerSites[$prefix])) {
                return true;
            }
        }
        return false;
    }

    private static function normalized(string $path): string
    {
        $path = trim($path, '/');
        if ($path === '') {
            return '';
        }
        $segments = array_map(static fn(string $segment): string => rawurlencode(rawurldecode($segment)), explode('/', $path));
        return '/' . strtolower(implode('/', $segments));
    }
}
