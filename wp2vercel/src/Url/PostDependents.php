<?php

declare(strict_types=1);

namespace WP2Vercel\Url;

use WP_Post;
use WP_Term;

/**
 * Pages that show a post besides its own page: lists, term archives, the home page and recent posts
 * that carry "latest" boxes. Links are made in the post's own language, so a background publish
 * refreshes the English list for an English post.
 */
final class PostDependents
{
    public const RECENT = 5;

    public static function urls(WP_Post $post, bool $authorArchive = false): array
    {
        return self::inLanguage($post, static function () use ($post, $authorArchive): array {
            // The home page in the post's language, which often lists the latest posts.
            $urls = [(string) apply_filters('wpml_home_url', home_url('/'))];
            $archive = get_post_type_archive_link($post->post_type);
            if (is_string($archive)) {
                $urls[] = $archive;
            }
            foreach (get_object_taxonomies($post->post_type, 'names') as $taxonomy) {
                if (!is_taxonomy_viewable($taxonomy)) {
                    continue;
                }
                $terms = get_the_terms($post, $taxonomy);
                foreach (is_array($terms) ? $terms : [] as $term) {
                    $link = $term instanceof WP_Term ? get_term_link($term) : null;
                    if (is_string($link)) {
                        $urls[] = $link;
                    }
                }
            }
            if ($authorArchive) {
                $urls[] = get_author_posts_url((int) $post->post_author);
            }
            foreach (self::recent($post) as $recent) {
                $link = get_permalink($recent);
                if (is_string($link)) {
                    $urls[] = $link;
                }
            }
            return array_values(array_unique(array_filter($urls, static fn(string $url): bool => $url !== '')));
        });
    }

    /**
     * The post's own address, made in its language. Under WPML a background publish runs in the default
     * language, where get_permalink() can return the translation's address instead of this post's.
     */
    public static function permalink(WP_Post $post): string
    {
        $link = self::inLanguage($post, static fn() => get_permalink($post));
        return is_string($link) ? $link : '';
    }

    /**
     * Sitemap addresses under each language's own home, such as /en/sitemap_index.xml, which the
     * root sitemap does not always list.
     */
    public static function languageSitemaps(array $homes, string $siteHome): array
    {
        $siteHome = rtrim($siteHome, '/') . '/';
        $urls = [];
        foreach ($homes as $home) {
            $home = rtrim((string) $home, '/') . '/';
            if ($home === '/' || $home === $siteHome || !str_starts_with($home, $siteHome)) {
                continue;
            }
            foreach (['sitemap_index.xml', 'wp-sitemap.xml', 'sitemap.xml'] as $file) {
                $urls[] = $home . $file;
            }
        }
        return array_values(array_unique($urls));
    }

    /**
     * The home address of every active WPML language, when WPML is active.
     */
    public static function languageHomes(): array
    {
        $languages = apply_filters('wpml_active_languages', null, ['skip_missing' => 0]);
        $homes = [];
        foreach (is_array($languages) ? $languages : [] as $language) {
            if (is_array($language) && isset($language['url']) && is_string($language['url'])) {
                $homes[] = $language['url'];
            }
        }
        return $homes;
    }

    public static function termUrls(array $termTaxonomyIds, string $taxonomy, ?WP_Post $post = null): array
    {
        if (!is_taxonomy_viewable($taxonomy) || $termTaxonomyIds === []) {
            return [];
        }
        $collect = static function () use ($termTaxonomyIds, $taxonomy): array {
            $urls = [];
            foreach ($termTaxonomyIds as $termTaxonomyId) {
                $term = get_term_by('term_taxonomy_id', (int) $termTaxonomyId, $taxonomy);
                $link = $term instanceof WP_Term ? get_term_link($term) : null;
                if (is_string($link)) {
                    $urls[] = $link;
                }
            }
            return $urls;
        };
        return $post instanceof WP_Post ? self::inLanguage($post, $collect) : $collect();
    }

    /**
     * Runs $callback with WPML switched to the post's language, when WPML is active.
     */
    public static function inLanguage(WP_Post $post, callable $callback): mixed
    {
        $details = apply_filters('wpml_post_language_details', null, $post->ID);
        $language = is_array($details) ? (string) ($details['language_code'] ?? '') : '';
        $current = apply_filters('wpml_current_language', null);
        if ($language === '' || !is_string($current) || $current === $language) {
            return $callback();
        }
        do_action('wpml_switch_language', $language);
        try {
            return $callback();
        } finally {
            do_action('wpml_switch_language', $current);
        }
    }

    private static function recent(WP_Post $post): array
    {
        $ids = get_posts([
            'post_type' => $post->post_type,
            'post_status' => 'publish',
            'posts_per_page' => self::RECENT,
            'orderby' => 'date',
            'order' => 'DESC',
            'fields' => 'ids',
            'post__not_in' => [$post->ID],
            'suppress_filters' => false,
        ]);
        return is_array($ids) ? array_map('intval', $ids) : [];
    }
}
