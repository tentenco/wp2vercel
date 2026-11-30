<?php

declare(strict_types=1);

namespace WP2Vercel\Cli;

use Throwable;
use WP2Vercel\Build\Build;
use WP2Vercel\Build\BuildFailed;
use WP2Vercel\Build\BuildRunner;
use WP2Vercel\Crawl\Queue;
use WP2Vercel\Scan\LeakScanner;
use WP2Vercel\Secrets;
use WP2Vercel\Settings;
use WP_CLI;
use WP_CLI\Utils;

final class Command
{
    public function __construct(
        private readonly BuildRunner $runner,
        private readonly Settings $settings,
        private readonly Secrets $secrets,
    ) {
    }

    /**
     * Publishes the site as static files.
     *
     * ## OPTIONS
     *
     * [--post=<ids>]
     * : Comma-separated post IDs. Publishes only those pages into the existing output.
     *
     * [--skip-deploy]
     * : Export the files without pushing to GitHub, Vercel or Netlify.
     *
     * [--fail-on-leak]
     * : Exit with an error when the leak scan reports findings.
     *
     * ## EXAMPLES
     *
     *     wp wp2vercel publish
     *     wp wp2vercel publish --post=42,57
     *     wp wp2vercel publish --skip-deploy --fail-on-leak
     *
     * @when after_wp_load
     */
    public function publish(array $arguments, array $flags): void
    {
        $postIds = array_filter(array_map('intval', explode(',', (string) ($flags['post'] ?? ''))));
        $this->runner->logger()->listen(static function (string $level, string $message): void {
            $level === 'info' ? WP_CLI::log($message) : WP_CLI::warning($message);
        });

        try {
            $build = $this->runner->start($postIds === [] ? Build::TYPE_FULL : Build::TYPE_SINGLE, [
                'deploy' => !Utils\get_flag_value($flags, 'skip-deploy', false),
                'post_ids' => $postIds,
            ], false);
        } catch (BuildFailed $error) {
            $active = $this->runner->builds()->active();
            WP_CLI::error($active === null ? $error->getMessage() : $error->getMessage() . ' Continue it with "wp wp2vercel resume", or stop it with "wp wp2vercel cancel".');
        }

        $this->finishInForeground($build, $flags);
    }

    /**
     * Continues the publish that is still running, for example after the server or its container was stopped.
     *
     * [--fail-on-leak]
     * : Exit with an error when the leak scan reports findings.
     *
     * ## EXAMPLES
     *
     *     wp wp2vercel resume
     *
     * @when after_wp_load
     */
    public function resume(array $arguments, array $flags): void
    {
        $active = $this->runner->builds()->active();
        if ($active === null) {
            WP_CLI::error('No publish is running.');
        }
        if ($active->isWaiting()) {
            WP_CLI::error(sprintf('Publish #%d is paused and waiting: %s.', $active->id, (string) ($active->state['waiting']['reason'] ?? 'paused')));
        }
        $this->runner->logger()->listen(static function (string $level, string $message): void {
            $level === 'info' ? WP_CLI::log($message) : WP_CLI::warning($message);
        });
        WP_CLI::log(sprintf('Continuing publish #%d at the step "%s".', $active->id, $active->step));
        $this->finishInForeground($active, $flags);
    }

    private function finishInForeground(Build $build, array $flags): void
    {
        $build = $this->runner->runToCompletion($build->id);
        $this->runner->logger()->listen(null);

        if ($build->isWaiting()) {
            WP_CLI::warning(sprintf('Publish #%d is paused and waiting: %s.', $build->id, (string) ($build->state['waiting']['reason'] ?? 'paused')));
            return;
        }
        if ($build->status !== Build::STATUS_COMPLETED) {
            WP_CLI::error($build->message);
        }
        $leaks = (int) ($build->state['scan']['total'] ?? 0);
        if ($leaks > 0 && Utils\get_flag_value($flags, 'fail-on-leak', false)) {
            WP_CLI::error(sprintf('Leak scan reported %d findings.', $leaks));
        }
        WP_CLI::success($build->message);
    }

    /**
     * Shows the most recent publish runs.
     *
     * [--format=<format>]
     * : table, json, csv or yaml.
     *
     * @when after_wp_load
     */
    public function status(array $arguments, array $flags): void
    {
        $queue = new Queue();
        $rows = [];
        foreach ($this->runner->builds()->latest(10) as $build) {
            $counts = $queue->counts($build->id);
            $rows[] = [
                'id' => $build->id,
                'type' => $build->type,
                'status' => $build->status,
                'step' => $build->step,
                'saved' => $counts[Queue::FETCHED],
                'failed' => $counts[Queue::FAILED],
                'leaks' => (int) ($build->state['scan']['total'] ?? 0),
                'message' => $build->idleSeconds(time()) >= 600
                    ? sprintf('No progress for %d minutes. Continue it with "wp wp2vercel resume" or stop it with "wp wp2vercel cancel".', intdiv($build->idleSeconds(time()), 60))
                    : $build->message,
            ];
        }
        Utils\format_items($flags['format'] ?? 'table', $rows, ['id', 'type', 'status', 'step', 'saved', 'failed', 'leaks', 'message']);
    }

    /**
     * Lists leak scan findings of the latest publish run.
     *
     * [--summary]
     * : Totals by type instead of single findings.
     *
     * [--all]
     * : Scan the files of the latest publish again and list every finding, not only the first 100.
     *
     * [--format=<format>]
     * : table, json, csv or yaml.
     *
     * @when after_wp_load
     */
    public function leaks(array $arguments, array $flags): void
    {
        $build = $this->runner->builds()->latest(1)[0] ?? null;
        $format = $flags['format'] ?? 'table';
        $scan = (array) ($build?->state['scan'] ?? []);
        $total = (int) ($scan['total'] ?? 0);
        $findings = Utils\get_flag_value($flags, 'all', false) && $build !== null ? $this->rescan($build) : (array) ($scan['findings'] ?? []);

        if (Utils\get_flag_value($flags, 'summary', false)) {
            $counts = (array) ($scan['by_type'] ?? []);
            if ($counts === [] || Utils\get_flag_value($flags, 'all', false)) {
                $counts = array_count_values(array_map(static fn(array $finding): string => (string) ($finding['type'] ?? ''), $findings));
            }
            arsort($counts);
            $rows = [];
            foreach ($counts as $type => $count) {
                $rows[] = ['type' => $type, 'findings' => $count];
            }
            Utils\format_items($format, $rows, ['type', 'findings']);
            return;
        }

        Utils\format_items($format, $findings, ['type', 'file', 'line', 'excerpt']);
        if ($format === 'table' && count($findings) < $total) {
            WP_CLI::log(sprintf('Showing %d of %d findings. Use --all for every finding, or --summary for totals by type.', count($findings), $total));
        }
    }

    private function rescan(Build $build): array
    {
        $environment = $this->runner->environment();
        $root = $environment->root($build);
        if (!is_dir($environment->directory->site($root))) {
            $root = $environment->directory->root(0, false);
        }
        $site = $environment->directory->site($root);
        $scanner = new LeakScanner($environment->privateOrigins(), PHP_INT_MAX, (array) apply_filters('wp2vercel_scan_rules', [], $build));
        $findings = [];
        foreach ($environment->directory->files($root) as $file) {
            foreach ($scanner->scanFile($file, $site . '/' . $file) as $finding) {
                $reported = apply_filters('wp2vercel_scan_finding', $finding->toArray(), $build);
                if (is_array($reported)) {
                    $findings[] = $reported;
                }
            }
        }
        return $findings;
    }

    /**
     * Lists URLs that failed in the latest publish run.
     *
     * [--format=<format>]
     * : table, json, csv or yaml.
     *
     * @when after_wp_load
     */
    public function failures(array $arguments, array $flags): void
    {
        $build = $this->runner->builds()->latest(1)[0] ?? null;
        $rows = $build === null ? [] : (new Queue())->listByStatus($build->id, Queue::FAILED, 500);
        Utils\format_items($flags['format'] ?? 'table', $rows, ['url', 'http_status', 'note', 'found_on']);
    }

    /**
     * Cancels the running publish.
     *
     * @when after_wp_load
     */
    public function cancel(): void
    {
        $build = $this->runner->cancel();
        $build === null ? WP_CLI::log('Nothing is running.') : WP_CLI::success(sprintf('Cancelled publish #%d.', $build->id));
    }

    /**
     * Reads or changes a setting.
     *
     * ## OPTIONS
     *
     * <action>
     * : get, set or list.
     *
     * [<key>]
     * : Setting name. Secrets: github_token, vercel_token, netlify_token, fetch_basic_auth_password.
     *
     * [<value>]
     * : New value for set. For a secret, - reads the value from standard input.
     *
     * ## EXAMPLES
     *
     *     wp wp2vercel config list
     *     wp wp2vercel config set production_url https://www.example.com
     *     wp wp2vercel config set deploy_target vercel
     *     wp wp2vercel config set github_token - < token.txt
     *
     * @when after_wp_load
     */
    public function config(array $arguments): void
    {
        [$action, $key, $value] = $arguments + [null, null, null];

        if ($action === 'list') {
            $rows = [];
            foreach ($this->settings->all() as $name => $current) {
                $rows[] = ['key' => $name, 'value' => is_bool($current) ? ($current ? 'true' : 'false') : str_replace("\n", ' | ', (string) $current)];
            }
            foreach (Secrets::NAMES as $name) {
                $rows[] = ['key' => $name, 'value' => $this->secrets->has($name) ? '(set)' : '(empty)'];
            }
            Utils\format_items('table', $rows, ['key', 'value']);
            return;
        }
        if ($key === null) {
            WP_CLI::error('Name a setting. `wp wp2vercel config list` shows all of them.');
        }
        $isSecret = in_array($key, Secrets::NAMES, true);
        if (!$isSecret && !array_key_exists($key, $this->settings->all())) {
            WP_CLI::error('Unknown setting: ' . $key);
        }
        if ($action === 'get') {
            WP_CLI::log($isSecret ? ($this->secrets->has($key) ? '(set)' : '(empty)') : self::shown($this->settings->all()[$key]));
            return;
        }
        if ($action !== 'set' || $value === null) {
            WP_CLI::error('Usage: wp wp2vercel config set <key> <value>');
        }
        if (($running = $this->runner->runningPublish()) !== null) {
            WP_CLI::error(BuildRunner::settingsWaitMessage($running->id));
        }
        if ($isSecret) {
            $secret = $value === '-' ? trim((string) stream_get_contents(STDIN)) : $value;
            if ($secret === '') {
                WP_CLI::error($key . ' was not changed: nothing was read from standard input.');
            }
            $this->secrets->set($key, $secret);
            WP_CLI::success($key . ' saved.');
            return;
        }
        if (Settings::rejected([$key => $value]) !== []) {
            WP_CLI::error(sprintf('%1$s was not changed: %2$s is not a valid value.', $key, self::shown($value)));
        }
        $saved = $this->settings->update([$key => $value]);
        WP_CLI::success($key . ' = ' . self::shown($saved[$key]));
    }

    private static function shown(mixed $value): string
    {
        return (string) wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Checks the GitHub, Vercel or Netlify credentials.
     *
     * @when after_wp_load
     */
    public function test(): void
    {
        $deployer = $this->runner->environment()->deployer($this->settings->string('deploy_target'));
        if ($deployer === null) {
            WP_CLI::error('No publish target is configured.');
        }
        if (($problem = $deployer->configurationError()) !== null) {
            WP_CLI::error($problem);
        }
        try {
            WP_CLI::success($deployer->testConnection());
        } catch (Throwable $error) {
            WP_CLI::error($error->getMessage());
        }
    }
}
