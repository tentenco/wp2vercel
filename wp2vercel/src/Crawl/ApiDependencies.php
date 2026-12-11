<?php

declare(strict_types=1);

namespace WP2Vercel\Crawl;

use WP2Vercel\Url\Origin;

final class ApiDependencies
{
    private const URL = '~(?<![\w./:%-])(?:(?:https?:)?//[^/\s"\'<>()\x60]+)?/(?!/)[^\s"\'<>()\x60\\\]*|(?<![\w./:%-])\?rest_route=[^\s"\'<>()\x60\\\]*~i';

    public static function find(string $body, Origin $origin, UrlFilter $filter): array
    {
        $body = html_entity_decode(str_replace('\\/', '/', $body), ENT_QUOTES | ENT_HTML5);
        $found = [];
        if (preg_match('~\bwp\s*\.\s*apiFetch\s*\(~', $body)) {
            $found['REST API'] = true;
        }
        preg_match_all(self::URL, $body, $matches);
        foreach ($matches[0] as $reference) {
            $parts = parse_url($reference);
            if (!is_array($parts) || (isset($parts['host']) && !$origin->matchesAuthority($parts['scheme'] ?? $origin->scheme, $parts['host'], $parts['port'] ?? null))) {
                continue;
            }
            $path = rawurldecode($parts['path'] ?? '');
            if ($filter->isRestPath($path) || preg_match('~(?:^|&)rest_route=~i', $parts['query'] ?? '')) {
                $found['REST API'] = true;
            }
            if (preg_match('~(?:^|/)wp-admin/admin-ajax\.php(?:/|$)~i', $path)) {
                $found['admin-ajax'] = true;
            }
        }
        return array_keys($found);
    }
}
