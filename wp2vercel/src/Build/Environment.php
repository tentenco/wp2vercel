<?php

declare(strict_types=1);

namespace WP2Vercel\Build;

use WP2Vercel\Crawl\Fetcher;
use WP2Vercel\Crawl\LocalAssets;
use WP2Vercel\Crawl\Queue;
use WP2Vercel\Crawl\RenderContext;
use WP2Vercel\Crawl\UrlFilter;
use WP2Vercel\Deploy\Deployer;
use WP2Vercel\Deploy\GitHubDeployer;
use WP2Vercel\Deploy\NetlifyDeployer;
use WP2Vercel\Deploy\VercelDeployer;
use WP2Vercel\Extract\LinkExtractor;
use WP2Vercel\Http\WordPressHttpClient;
use WP2Vercel\Http\WordPressParallelHttpClient;
use WP2Vercel\Output\Manifest;
use WP2Vercel\Output\SiteDirectory;
use WP2Vercel\Rewrite\UrlRewriter;
use WP2Vercel\Secrets;
use WP2Vercel\Settings;
use WP2Vercel\Url\ContentKind;
use WP2Vercel\Url\Origin;
use WP2Vercel\Url\PathMapper;
use WP2Vercel\Url\SiteHome;
use WP2Vercel\Url\UrlResolver;

final class Environment
{
    public readonly Origin $origin;
    public readonly Origin $fetchOrigin;
    public readonly ?Origin $production;
    public readonly UrlResolver $resolver;
    public readonly PathMapper $pathMapper;
    public readonly LinkExtractor $extractor;
    public readonly UrlRewriter $rewriter;
    public readonly SiteDirectory $directory;
    public readonly Queue $queue;

    private ?UrlFilter $filter = null;
    private ?LocalAssets $localAssets = null;

    public function __construct(
        public readonly Settings $settings,
        public readonly Secrets $secrets,
        public readonly BuildLogger $logger,
    ) {
        $this->origin = new Origin(SiteHome::url());
        $fetchUrl = $settings->string('fetch_url');
        $this->fetchOrigin = $fetchUrl === '' ? $this->origin : new Origin($fetchUrl);
        $productionUrl = $settings->string('production_url');
        $this->production = $productionUrl === '' ? null : new Origin($productionUrl);
        $this->resolver = new UrlResolver($this->origin);
        $this->pathMapper = new PathMapper();
        $this->extractor = new LinkExtractor($this->origin);
        $this->rewriter = new UrlRewriter($this->origin, $productionUrl);
        $this->directory = SiteDirectory::fromUploads();
        $this->queue = new Queue();
    }

    public function root(Build $build): string
    {
        return $this->directory->root($build->id, $build->usesStaging());
    }

    public function manifest(Build $build): Manifest
    {
        $root = $this->root($build);
        return new Manifest($this->directory->manifestFile($root), $this->directory->site($root));
    }

    public function homePath(): string
    {
        return rtrim((string) wp_parse_url(SiteHome::url(), PHP_URL_PATH), '/');
    }

    public function homeFolder(): string
    {
        return self::folderOf($this->pathMapper, $this->homePath());
    }

    public static function folderOf(PathMapper $mapper, string $urlPath): string
    {
        $index = $mapper->map(rtrim($urlPath, '/') . '/', ContentKind::Html)?->file ?? ContentKind::Html->indexFileName();
        return trim(dirname('/' . $index), '/');
    }

    public function filter(): UrlFilter
    {
        if ($this->filter === null) {
            global $wp_rewrite;
            $authorBase = $this->settings->bool('include_author_archives') ? null : self::authorArchiveBase($wp_rewrite);
            $this->filter = new UrlFilter(
                $this->settings->lines('exclude_patterns'),
                $this->settings->bool('include_feeds'),
                $authorBase,
                $this->homePath(),
                self::otherSitePaths(),
                array_keys($this->assetFolders()),
                self::languagePrefixes(),
                (string) wp_parse_url(site_url('/'), PHP_URL_PATH),
                rest_get_url_prefix()
            );
        }
        return $this->filter;
    }

    private static function authorArchiveBase(mixed $rewrite): string
    {
        $permastruct = is_object($rewrite) && method_exists($rewrite, 'get_author_permastruct') ? (string) $rewrite->get_author_permastruct() : '';
        $base = str_contains($permastruct, '%author%')
            ? (string) strstr($permastruct, '%author%', true)
            : (string) ($rewrite->author_base ?? 'author');
        return trim($base, '/');
    }

    public static function languagePrefixes(): array
    {
        $prefixes = [];
        $wpml = apply_filters('wpml_active_languages', null, ['skip_missing' => 0]);
        if (is_array($wpml)) {
            $prefixes = array_merge($prefixes, array_keys($wpml));
        }
        if (function_exists('pll_languages_list')) {
            $prefixes = array_merge($prefixes, (array) pll_languages_list(['fields' => 'slug']));
        }
        $translatePress = get_option('trp_settings');
        if (is_array($translatePress) && is_array($translatePress['url-slugs'] ?? null)) {
            $prefixes = array_merge($prefixes, array_values($translatePress['url-slugs']));
        }
        return array_values(array_unique(array_filter(array_map('strval', $prefixes))));
    }

    private static function otherSitePaths(): array
    {
        if (!is_multisite() || is_subdomain_install()) {
            return [];
        }
        $current = get_site();
        if (!$current instanceof \WP_Site) {
            return [];
        }
        $paths = [];
        foreach (get_sites(['domain' => $current->domain, 'site__not_in' => [(int) $current->blog_id], 'number' => 0]) as $site) {
            $paths[] = $site->path;
        }
        return $paths;
    }

    public function localAssets(): LocalAssets
    {
        if ($this->localAssets === null) {
            $this->localAssets = new LocalAssets($this->assetFolders(), $this->directory->base());
        }
        return $this->localAssets;
    }

    private function assetFolders(): array
    {
        $pathOf = static fn(string $url): string => rtrim((string) wp_parse_url($url, PHP_URL_PATH), '/');
        $uploads = wp_upload_dir(null, false);
        return [
            $pathOf(site_url('/')) . '/wp-includes' => ABSPATH . WPINC,
            $pathOf(get_theme_root_uri()) => get_theme_root(),
            $pathOf(plugins_url()) => WP_PLUGIN_DIR,
            $pathOf(WPMU_PLUGIN_URL) => WPMU_PLUGIN_DIR,
            $pathOf($uploads['baseurl']) => $uploads['basedir'],
        ];
    }

    public function homeFetchAddress(): string
    {
        return $this->fetchOrigin->base() . $this->homePath() . '/';
    }

    public function fetcher(string $renderToken, ?int $timeout = null, bool $useBasicAuth = true): Fetcher
    {
        return new Fetcher(
            $this->origin,
            $this->fetchOrigin,
            $renderToken,
            $timeout ?? $this->settings->int('fetch_timeout'),
            $this->settings->bool('fetch_ssl_verify'),
            $useBasicAuth ? $this->settings->string('fetch_basic_auth_user') : '',
            $useBasicAuth ? $this->secrets->get('fetch_basic_auth_password') : ''
        );
    }

    public function privateOrigins(): array
    {
        $private = [];
        foreach ([$this->origin, $this->fetchOrigin] as $candidate) {
            if ($this->production !== null && $candidate->sameAuthorityAs($this->production)) {
                continue;
            }
            $private[$candidate->authority] = $candidate;
        }
        return array_values($private);
    }

    public function deployer(string $target): ?Deployer
    {
        $http = new WordPressHttpClient();
        return match ($target) {
            Settings::TARGET_GITHUB => new GitHubDeployer(
                $http,
                $this->secrets->get('github_token'),
                $this->settings->string('github_repository'),
                $this->settings->string('github_branch'),
                $this->settings->string('github_base_branch'),
                $this->settings->string('github_directory')
            ),
            Settings::TARGET_VERCEL => new VercelDeployer(
                new WordPressParallelHttpClient($http),
                $this->secrets->get('vercel_token'),
                $this->settings->string('vercel_project'),
                $this->settings->string('vercel_team_id'),
                $this->settings->bool('vercel_production'),
                (int) apply_filters('wp2vercel_vercel_upload_concurrency', VercelDeployer::DEFAULT_CONCURRENCY)
            ),
            Settings::TARGET_NETLIFY => new NetlifyDeployer(
                $http,
                $this->secrets->get('netlify_token'),
                $this->settings->string('netlify_site'),
                $this->settings->bool('netlify_production')
            ),
            default => null,
        };
    }

    public function usesTrailingSlash(): bool
    {
        return str_ends_with((string) get_option('permalink_structure'), '/');
    }

    public function revokeRenderToken(): void
    {
        RenderContext::revokeToken();
    }
}
