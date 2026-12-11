<?php

declare(strict_types=1);

namespace WP2Vercel\Url;

/**
 * The site's own home address, as saved in Settings → General.
 *
 * home_url() can carry a language folder (WPML adds /zh/ for the admin language),
 * which would make one language look like the whole site.
 */
final class SiteHome
{
    public static function url(string $path = '/'): string
    {
        return self::join((string) get_option('home'), $path);
    }

    public static function join(string $home, string $path = '/'): string
    {
        return rtrim($home, '/') . '/' . ltrim($path, '/');
    }
}
