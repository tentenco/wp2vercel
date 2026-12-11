<?php

declare(strict_types=1);

namespace WP2Vercel\Deploy;

use Closure;
use Throwable;
use WP2Vercel\Build\Deadline;
use WP2Vercel\Deploy\Git\CurlPackUpload;
use WP2Vercel\Deploy\Git\GitObject;
use WP2Vercel\Deploy\Git\GitProtocolError;
use WP2Vercel\Deploy\Git\HttpClientPackUpload;
use WP2Vercel\Deploy\Git\PackFile;
use WP2Vercel\Deploy\Git\PackUpload;
use WP2Vercel\Deploy\Git\PackWriter;
use WP2Vercel\Deploy\Git\ReceivePack;
use WP2Vercel\Deploy\Git\RefAdvertisement;
use WP2Vercel\Deploy\Git\RemoteTree;
use WP2Vercel\Deploy\Git\ReportStatus;
use WP2Vercel\Deploy\Git\RetryPolicy;
use WP2Vercel\Deploy\Git\TransientFailure;
use WP2Vercel\Deploy\Git\TreeBuilder;
use WP2Vercel\Http\HttpClient;
use WP2Vercel\Http\HttpResponse;
use WP2Vercel\Output\Manifest;

final class GitHubDeployer implements Deployer
{
    public const MAX_FILE_BYTES = 100 * 1024 * 1024;
    public const LARGE_FILE_BYTES = 50 * 1024 * 1024;
    public const STREAMED_PACK_BYTES = 40 * 1024 * 1024;
    public const BUFFERED_PACK_BYTES = 8 * 1024 * 1024;

    private const API = 'https://api.github.com';
    private const SMALLEST_PACK_BYTES = 2 * 1024 * 1024;
    private const SHORTEST_PUSH_SECONDS = 90;
    private const LONGEST_PUSH_SECONDS = 900;
    private const SLOWEST_UPLINK_BYTES_PER_SECOND = 256 * 1024;
    private const SECONDS_AROUND_A_PUSH = 90;
    private const CLEANUP_TIMEOUT_SECONDS = 30;
    private const UPLOAD_REF_PREFIX = 'refs/wp2vercel/upload/';
    private const ABANDONED_UPLOAD_SECONDS = 7 * 86400;
    private const ABANDONED_UPLOADS_CHECKED = 10;
    private const PACK_FILE = 'github-push.pack';
    private const OFFERED_CAPABILITIES = ['report-status', 'side-band-64k', 'quiet', 'atomic', 'delete-refs', 'agent'];
    private const FALLBACK_AUTHOR_EMAIL = 'noreply@wp2vercel.com';
    private const UNUSABLE_NAME = '~(?:^|/)(?:\.{1,2}|\.git[. ]*|git\~1)?(?:/|$)~i';
    private const PASSING_REF_FAILURE = '~cannot lock ref|failed to (?:update|lock) ref|unable to (?:update|lock)|could not lock|atomic transaction failed~i';
    private const BUFFERED_COPIES = 4;

    private readonly ReceivePack $git;
    private readonly int $packLimit;
    private readonly Closure $sleep;

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $token,
        private readonly string $repository,
        private readonly string $branch,
        private readonly string $baseBranch,
        private readonly string $directory,
        ?PackUpload $upload = null,
        ?int $packLimit = null,
        ?Closure $sleep = null,
        private readonly ?string $workDirectory = null,
    ) {
        $upload ??= CurlPackUpload::available() ? CurlPackUpload::forWordPress() : new HttpClientPackUpload($http);
        $this->git = new ReceivePack($http, $upload, $repository, $token);
        $this->packLimit = max(1, $packLimit ?? ($upload->streamsFromDisk() ? self::STREAMED_PACK_BYTES : self::BUFFERED_PACK_BYTES));
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    public function configurationError(): ?string
    {
        if ($this->token === '') {
            return __('Add a GitHub access token before publishing to GitHub.', 'wp2vercel');
        }
        if ($this->repository === '') {
            return __('Enter the GitHub repository as owner/name before publishing to GitHub.', 'wp2vercel');
        }
        if ($this->branch === '') {
            return __('Enter the branch that receives published files.', 'wp2vercel');
        }
        if (!function_exists('deflate_init')) {
            return __('Publishing to GitHub needs the zlib extension of PHP. Ask your host to turn it on.', 'wp2vercel');
        }
        if ($this->directory !== '' && preg_match(self::UNUSABLE_NAME, $this->directory) === 1) {
            return sprintf(__('GitHub does not accept "%s" as a folder in the repository. Enter a folder name such as public, or leave the field empty.', 'wp2vercel'), $this->directory);
        }
        return null;
    }

    public function testConnection(): string
    {
        $response = $this->api('GET', '');
        if (!$response->ok()) {
            throw new DeployFailed($this->connectionProblem($response));
        }
        $data = $response->json();
        if (empty($data['permissions']['push'])) {
            throw new DeployFailed('The token can read ' . $this->repository . ' but cannot push to it.');
        }
        return sprintf('Connected to %s (default branch: %s).', $this->repository, (string) ($data['default_branch'] ?? ''));
    }

    private function connectionProblem(HttpResponse $response): string
    {
        $answer = $response->describe();
        return match ($response->status) {
            0 => sprintf(__('GitHub could not be reached (%s). Check that this server can open api.github.com.', 'wp2vercel'), $answer),
            401 => sprintf(__('GitHub did not accept the access token (%s). It may be mistyped, expired or revoked. Create a new token and paste it again.', 'wp2vercel'), $answer),
            403 => sprintf(
                __('GitHub refused the request for %1$s (%2$s). When this is about permissions: the token needs read and write access to Contents on this repository, and in an organization with single sign-on it has to be authorized for that organization.', 'wp2vercel'),
                $this->repository,
                $answer
            ),
            404 => sprintf(
                __('GitHub cannot find %1$s with this access token (%2$s). Check the repository name, and that the token was given access to this repository. A fine-grained token for an organization may still be waiting for the approval of an organization owner: GitHub then lists it as pending. A token only reaches repositories of the owner it was created for.', 'wp2vercel'),
                $this->repository,
                $answer
            ),
            default => 'GitHub rejected the request (' . $answer . ').',
        };
    }

    public function advance(array $state, Manifest $manifest, Deadline $deadline, callable $log): array
    {
        $state += ['phase' => 'user', 'failures' => []];

        while (empty($state['done']) && !$deadline->passed()) {
            if (time() < (int) ($state['wait_until'] ?? 0)) {
                return $state;
            }
            unset($state['wait_until']);
            $phase = (string) $state['phase'];
            try {
                $state = match ($phase) {
                    'user' => $this->identify($state, $log),
                    'refs' => $this->readBranches($state, $log),
                    'plan' => $this->plan($state, $manifest, $log),
                    'upload' => $this->upload($state, $manifest, $deadline, $log),
                    'cleanup' => $this->cleanUp($state, $deadline, $log),
                    default => ['phase' => 'user', 'failures' => []],
                };
            } catch (TransientFailure $failure) {
                $state = $this->retryLater($failure->state ?? $state, $failure, $deadline, $log);
            }
            if ($phase !== 'cleanup' && ($state['phase'] ?? '') === 'cleanup') {
                return $state;
            }
        }
        return $state;
    }

    private function retryLater(array $state, TransientFailure $failure, Deadline $deadline, callable $log): array
    {
        $failures = (int) ($state['failures'][$failure->step] ?? 0) + 1;
        if ($failures >= RetryPolicy::MAX_FAILURES) {
            $landed = $failure->step === 'push' ? $this->lastPushLanded($state, $log) : null;
            if ($landed !== null) {
                return $landed;
            }
            throw new DeployFailed($this->givingUp($failure->step, $failures, $failure->response->describe()));
        }
        $state['failures'][$failure->step] = $failures;
        $seconds = RetryPolicy::pauseSeconds($failure->response, $failures, time());
        $log(sprintf(
            __('GitHub did not answer as expected (%1$s). Trying again in %2$d seconds, attempt %3$d of %4$d.', 'wp2vercel'),
            $failure->response->describe(),
            $seconds,
            $failures + 1,
            RetryPolicy::MAX_FAILURES
        ));
        if ($seconds < $deadline->remaining()) {
            ($this->sleep)($seconds);
        } else {
            $state['wait_until'] = time() + $seconds;
        }
        return $state;
    }

    private function lastPushLanded(array $state, callable $log): ?array
    {
        if (empty($state['flight'])) {
            return null;
        }
        try {
            $checked = $this->recheck($state, $log);
        } catch (TransientFailure) {
            return null;
        }
        return isset($checked['failures']['push']) ? null : $checked;
    }

    private function givingUp(string $step, int $failures, string $answer): string
    {
        return match ($step) {
            'user' => sprintf(__('GitHub did not say who owns the access token, %1$d times in a row (%2$s). Publish again later.', 'wp2vercel'), $failures, $answer),
            'refs' => sprintf(__('Could not read branch "%1$s" from GitHub, %2$d times in a row (%3$s). Check that this server can open github.com, then publish again.', 'wp2vercel'), $this->branch, $failures, $answer),
            'tree' => sprintf(__('Could not list the files of %1$s on GitHub, %2$d times in a row (%3$s). Publish again later.', 'wp2vercel'), $this->repository, $failures, $answer),
            default => sprintf(__('Pushing to GitHub failed %1$d times in a row (%2$s). The files sent so far stay on GitHub, so the next publish continues from there.', 'wp2vercel'), $failures, $answer),
        };
    }

    private function identify(array $state, callable $log): array
    {
        $response = $this->http->request('GET', self::API . '/user', $this->apiHeaders(), null, 30);
        $user = $response->ok() ? $response->json() : [];
        $login = is_string($user['login'] ?? null) ? $user['login'] : '';
        $id = (int) ($user['id'] ?? 0);
        if ($login !== '' && $id > 0) {
            $name = is_string($user['name'] ?? null) && trim($user['name']) !== '' ? $user['name'] : $login;
            $state['author'] = GitObject::person($name, $id . '+' . $login . '@users.noreply.github.com');
        } elseif (!$response->ok() && RetryPolicy::isTransient($response)) {
            throw new TransientFailure('user', $response);
        } elseif ($response->status === 401) {
            throw new DeployFailed($this->connectionProblem($response));
        } else {
            $state['author'] = GitObject::person('WP2Vercel', self::FALLBACK_AUTHOR_EMAIL);
            $log(sprintf(
                __('GitHub did not say which user owns the access token (%s), so the commit is signed as WP2Vercel. Vercel may not match that author to a member of your team.', 'wp2vercel'),
                $response->describe()
            ));
        }
        unset($state['failures']['user']);
        $state['phase'] = 'refs';
        return $state;
    }

    private function readBranches(array $state, callable $log): array
    {
        $refs = $this->advertisement('refs', null);
        if (!$refs->supports('report-status')) {
            throw new DeployFailed(__('GitHub did not offer to report the result of a push, so nothing was sent.', 'wp2vercel'));
        }
        $head = $refs->id($this->branchRef());
        $base = $this->baseBranch === '' || $this->baseBranch === $this->branch ? '' : $refs->id('refs/heads/' . $this->baseBranch);
        if ($head !== '') {
            $parent = $head;
        } elseif ($base !== '') {
            $parent = $base;
            $log(sprintf(__('Branch %1$s does not exist yet, so it starts from %2$s.', 'wp2vercel'), $this->branch, $this->baseBranch));
        } elseif (!$refs->hasBranches()) {
            $parent = '';
            $log(sprintf(__('The repository has no commits yet; the first commit creates branch %s.', 'wp2vercel'), $this->branch));
        } else {
            throw new DeployFailed(sprintf(
                __('Branch "%1$s" does not exist and base branch "%2$s" was not found in %3$s either. Enter an existing branch as the base branch.', 'wp2vercel'),
                $this->branch,
                $this->baseBranch,
                $this->repository
            ));
        }

        $state['head'] = $head;
        $state['parent'] = $parent;
        $state['upload_ref'] = $refs->id($this->uploadRef());
        $state['other_uploads'] = array_slice(
            array_diff_key($refs->under(self::UPLOAD_REF_PREFIX), [$this->uploadRef() => true]),
            0,
            self::ABANDONED_UPLOADS_CHECKED,
            true
        );
        $state['capabilities'] = array_values(array_filter(self::OFFERED_CAPABILITIES, [$refs, 'supports']));
        unset($state['failures']['refs']);
        $state['phase'] = 'plan';
        return $state;
    }

    private function plan(array $state, Manifest $manifest, callable $log): array
    {
        $parent = (string) $state['parent'];
        $baseTree = $parent === '' ? '' : $this->treeOf($parent);
        $remote = $baseTree === '' ? null : RemoteTree::read($baseTree, $this->lister());
        if ($remote !== null && !$remote->complete()) {
            $log(__('The repository holds too many files to list in one answer, so every file of the site is sent.', 'wp2vercel'));
        }
        $earlier = $state['upload_ref'] === '' ? [] : array_fill_keys($this->uploadedBlobs((string) $state['upload_ref']), true);

        $known = ($remote?->blobs() ?? []) + $earlier;
        [$files, $skipped] = $this->publishable($manifest);
        $largest = $this->largestFile();
        foreach ($files as $path => $file) {
            if ($file['size'] > $largest && !isset($known[$file['id']])) {
                $skipped[] = ['path' => $file['source'], 'size' => $file['size'], 'reason' => 'memory'];
                unset($files[$path]);
            }
        }
        $state['left_out'] = array_values(array_map(static fn(array $file): string => $file['path'], array_filter($skipped, static fn(array $file): bool => $file['reason'] === 'memory')));
        foreach ($skipped as $file) {
            $log(match ($file['reason']) {
                'size' => sprintf(__('Skipped %1$s (%2$s): GitHub does not accept files of 100 MB or more, so this file is not on the static site. Offload it to media storage, or exclude it and link to it elsewhere.', 'wp2vercel'), $file['path'], self::megabytes($file['size'])),
                'memory' => sprintf(
                    __('Skipped %1$s (%2$s): PHP on this server has no cURL extension, so the upload has to be held in memory, and this file does not fit in the PHP memory limit (%3$s). Turn on cURL or raise memory_limit to publish it.', 'wp2vercel'),
                    $file['path'],
                    self::megabytes($file['size']),
                    (string) ini_get('memory_limit')
                ),
                default => sprintf(__('Skipped %s: GitHub does not accept a file or folder with this name.', 'wp2vercel'), $file['path']),
            });
        }
        foreach ($files as $file) {
            if ($file['size'] >= self::LARGE_FILE_BYTES && !isset($known[$file['id']])) {
                $log(sprintf(
                    __('Large file %1$s (%2$s): GitHub warns about files over 50 MB and refuses files of 100 MB or more. Consider offloading large media.', 'wp2vercel'),
                    $file['source'],
                    self::megabytes($file['size'])
                ));
            }
        }
        $kept = $remote?->kept($this->directory, fn(string $relative): bool => $this->isProtectedPath($relative)) ?? [];
        $root = $this->tree($kept, $files)->write();

        $pending = [];
        $pushed = [];
        $unchanged = 0;
        foreach ($files as $file) {
            if (!isset($known[$file['id']]) && $root !== $baseTree) {
                $pending[$file['id']] = $file['size'];
                continue;
            }
            $unchanged++;
            if (isset($earlier[$file['id']])) {
                $pushed[$file['id']] = true;
            }
        }

        $state = array_merge($state, [
            'base_tree' => $baseTree,
            'root' => $root,
            'kept' => $kept,
            'pending' => array_map('strval', array_keys($pending)),
            'pushed' => array_map('strval', array_keys($pushed)),
            'skipped' => $skipped,
            'uploaded' => 0,
            'packs' => 0,
            'bytes' => 0,
        ]);
        unset($state['failures']['tree']);

        if ($root === $baseTree && $state['head'] !== '') {
            $log('GitHub already has this exact output; no commit was needed.');
            return $this->cleanUpAfter($state, $this->finished($state, $parent, false), true);
        }
        $state['reuse_parent'] = $root === $baseTree;

        $summary = sprintf(
            __('GitHub diff: %1$d files to upload (%2$s), %3$d unchanged.', 'wp2vercel'),
            count($files) - $unchanged,
            self::megabytes(array_sum($pending)),
            $unchanged
        );
        if ($remote !== null && $remote->complete()) {
            $summary .= ' ' . sprintf(__('%d files to delete.', 'wp2vercel'), $this->removedCount($remote, $files));
        }
        $log($summary);
        if ($pushed !== []) {
            $log(sprintf(__('%d files were sent by an earlier publish that did not finish, so they are not sent again.', 'wp2vercel'), count($pushed)));
        }
        $state['phase'] = 'upload';
        return $state;
    }

    private function removedCount(RemoteTree $remote, array $files): int
    {
        $prefix = $this->prefix();
        $removed = 0;
        foreach (array_keys($remote->files()) as $path) {
            $path = (string) $path;
            if (($prefix === '' || str_starts_with($path, $prefix)) && !isset($files[$path]) && !$this->isProtectedPath(substr($path, strlen($prefix)))) {
                $removed++;
            }
        }
        return $removed;
    }

    private function upload(array $state, Manifest $manifest, Deadline $deadline, callable $log): array
    {
        if (!empty($state['recheck'])) {
            $state = $this->recheck($state, $log);
            if (!empty($state['done']) || $state['phase'] === 'cleanup') {
                return $state;
            }
        }
        [$files] = $this->publishable($manifest, (array) ($state['left_out'] ?? []));
        $byId = [];
        foreach ($files as $file) {
            $byId[$file['id']] ??= $file;
        }
        $limit = (int) ($state['pack_limit'] ?? $this->packLimit);
        $waiting = 0;
        foreach ($state['pending'] as $id) {
            $waiting += $this->fileFor($byId, $id)['size'];
        }
        if ($waiting <= $limit) {
            return $this->pushFinalPack($state, $manifest, $files, $byId, $deadline, $log);
        }
        $batch = $this->nextBatch($state['pending'], $byId, $limit);
        return $this->pushUploadPack($state, $manifest, $byId, $batch, $deadline, $log);
    }

    private function pushUploadPack(array $state, Manifest $manifest, array $byId, array $batch, Deadline $deadline, callable $log): array
    {
        $timeout = $this->pushTimeout($this->bytesOf($byId, $batch));
        if (!$this->holdWorker($deadline, $timeout)) {
            return $this->lostWorker($state, $log);
        }
        $everything = array_values(array_unique(array_merge($state['pushed'], $batch)));
        $tree = TreeBuilder::content(array_map(static fn(string $id): array => [TreeBuilder::FILE_MODE, $id, $id], $everything));
        $commit = GitObject::commit(
            GitObject::id('tree', $tree),
            $state['upload_ref'] === '' ? [] : [$state['upload_ref']],
            $state['author'],
            time(),
            sprintf('WP2Vercel upload in progress for %s (%d files)', $this->branch, count($everything))
        );
        $flight = ['final' => false, 'id' => GitObject::id('commit', $commit), 'blobs' => $batch];
        $pack = $this->writePack($manifest, $byId, $batch, [['tree', $tree], ['commit', $commit]]);
        return $this->deliver($state, [ReceivePack::update($this->uploadRef(), $state['upload_ref'], $flight['id'])], $pack, $flight, $timeout, $deadline, $log);
    }

    private function pushFinalPack(array $state, Manifest $manifest, array $files, array $byId, Deadline $deadline, callable $log): array
    {
        $timeout = $this->pushTimeout($this->bytesOf($byId, $state['pending']));
        if (!$this->holdWorker($deadline, $timeout)) {
            return $this->lostWorker($state, $log);
        }
        $builder = $this->tree($state['kept'], $files);
        if ($builder->write() !== $state['root']) {
            throw new DeployFailed(__('The site files changed while publishing. Publish again.', 'wp2vercel'));
        }
        $objects = [];
        $target = (string) $state['parent'];
        if (empty($state['reuse_parent'])) {
            foreach ($builder->objects() as $content) {
                $objects[] = ['tree', $content];
            }
            $commit = GitObject::commit(
                $state['root'],
                $target === '' ? [] : [$target],
                $state['author'],
                time(),
                sprintf('Publish static site from WP2Vercel (%s)', gmdate('Y-m-d H:i') . ' UTC')
            );
            $objects[] = ['commit', $commit];
            $target = GitObject::id('commit', $commit);
        }
        $updates = [ReceivePack::update($this->branchRef(), $state['head'], $target)];
        if ($state['upload_ref'] !== '' && $this->supports($state, 'atomic') && $this->supports($state, 'delete-refs')) {
            $updates[] = ReceivePack::update($this->uploadRef(), $state['upload_ref'], '');
        }
        $flight = ['final' => true, 'id' => $target, 'blobs' => $state['pending']];
        $pack = $this->writePack($manifest, $byId, $state['pending'], $objects);
        return $this->deliver($state, $updates, $pack, $flight, $timeout, $deadline, $log);
    }

    private function pushTimeout(int $bytes): int
    {
        return (int) min(self::LONGEST_PUSH_SECONDS, max(self::SHORTEST_PUSH_SECONDS, 60 + intdiv($bytes, self::SLOWEST_UPLINK_BYTES_PER_SECOND)));
    }

    private function bytesOf(array $byId, array $ids): int
    {
        $bytes = 0;
        foreach ($ids as $id) {
            $bytes += $this->fileFor($byId, (string) $id)['size'];
        }
        return $bytes;
    }

    private function holdWorker(Deadline $deadline, int $timeout): bool
    {
        $seconds = $timeout + self::SECONDS_AROUND_A_PUSH;
        if (!$deadline->holdWorkerFor($seconds)) {
            return false;
        }
        if (function_exists('set_time_limit') && (int) ini_get('max_execution_time') > 0) {
            @set_time_limit($seconds);
        }
        return true;
    }

    private function lostWorker(array $state, callable $log): array
    {
        $log(__('Another run of this publish took over, so this one stops before sending more to GitHub.', 'wp2vercel'));
        $state['wait_until'] = time() + self::SHORTEST_PUSH_SECONDS;
        return $state;
    }

    private function deliver(array $state, array $updates, PackFile $pack, array $flight, int $timeout, Deadline $deadline, callable $log): array
    {
        $started = microtime(true);
        try {
            $response = $this->git->push($updates, $this->capabilitiesFor($state, count($updates)), $pack->path, $timeout);
        } finally {
            $pack->discard();
        }
        $deadline->holdWorkerFor(self::SECONDS_AROUND_A_PUSH);
        $state['flight'] = $flight + ['bytes' => $pack->bytes, 'seconds' => round(microtime(true) - $started, 1)];
        $state['recheck'] = true;

        if (!$response->ok()) {
            if (!RetryPolicy::isTransient($response)) {
                throw new DeployFailed($this->connectionProblem($response));
            }
            if (RetryPolicy::timedOut($response)) {
                $limit = (int) ($state['pack_limit'] ?? $this->packLimit);
                $state['pack_limit'] = max(min(self::SMALLEST_PACK_BYTES, $limit), intdiv($limit, 2));
            }
            throw new TransientFailure('push', $response, $state);
        }
        try {
            $report = ReportStatus::parse($response->body, $this->supports($state, 'side-band-64k'));
        } catch (GitProtocolError $error) {
            throw TransientFailure::because('push', 'unreadable answer: ' . $error->getMessage(), $state);
        }
        if (!$report->unpacked()) {
            throw new DeployFailed(sprintf(
                __('GitHub could not unpack the files that were sent (%s), so nothing was changed on the branch. Publish again. If the same happens again, send the publish log with your support request.', 'wp2vercel'),
                $report->summary()
            ));
        }
        if (!$report->accepted()) {
            $state['flight']['reason'] = $report->summary();
            $state['flight']['passing'] = preg_match(self::PASSING_REF_FAILURE, $report->summary()) === 1;
            return $this->recheck($state, $log);
        }
        if ($report->messages !== []) {
            $log(sprintf(__('GitHub said: %s', 'wp2vercel'), implode(' ', $report->messages)));
        }
        return $this->landed($state, $state['flight'], $log);
    }

    private function recheck(array $state, callable $log): array
    {
        $asked = $state;
        $refs = $this->advertisement('push', $state);
        $flight = (array) ($state['flight'] ?? []);
        $reason = (string) ($flight['reason'] ?? '');
        $head = $refs->id($this->branchRef());
        $upload = $refs->id($this->uploadRef());
        unset($state['recheck'], $state['flight']);

        if ($flight !== [] && ($flight['final'] ? $head : $upload) === $flight['id']) {
            if ($reason === '') {
                $log(__('GitHub had stored the last push although its answer did not arrive, so it is not sent again.', 'wp2vercel'));
            }
            return $this->landed($state, $flight, $log);
        }
        $moved = $head !== '' && $head !== $state['head'];
        if ($moved && $flight !== [] && $flight['final'] && $reason === '' && empty($state['reuse_parent']) && $this->branchContains($head, (string) $flight['id'], $asked)) {
            $log(sprintf(
                __('GitHub had stored the last push although its answer did not arrive. Branch %1$s has moved on since, to %2$s.', 'wp2vercel'),
                $this->branch,
                self::shortId($head)
            ));
            return $this->landed($state, $flight, $log);
        }
        if ($moved && $this->treeOrRetry($head, $asked) === $state['root']) {
            $log(sprintf(__('Branch %1$s already holds exactly this publish, at %2$s.', 'wp2vercel'), $this->branch, self::shortId($head)));
            return $this->landed($state, ['final' => true, 'id' => $head, 'blobs' => $state['pending']] + $flight, $log);
        }
        if ($head !== $state['head']) {
            throw new DeployFailed(sprintf(
                __('The branch moved while publishing, so the commit was not applied and nothing was overwritten: %1$s is now at %2$s, not at %3$s. Publish again.', 'wp2vercel'),
                $this->branch,
                self::shortId($head),
                self::shortId((string) $state['head'])
            ));
        }
        if ($upload !== $state['upload_ref']) {
            $state['pending'] = array_values(array_unique(array_merge($state['pending'], $state['pushed'])));
            $state['pushed'] = [];
            $state['upload_ref'] = $upload;
            $log(sprintf(__('Someone else changed %s on GitHub while publishing, so the files are sent again.', 'wp2vercel'), $this->uploadRef()));
            if ($reason !== '') {
                throw TransientFailure::because('push', $reason, $state);
            }
            return $state;
        }
        if ($reason !== '' && !empty($flight['passing'])) {
            throw TransientFailure::because('push', $reason, $state);
        }
        if ($reason !== '') {
            throw new DeployFailed(sprintf(__('GitHub refused the push (%s).', 'wp2vercel'), $reason));
        }
        return $state;
    }

    private function branchContains(string $head, string $commit, array $asked): bool
    {
        $response = $this->api('GET', '/compare/' . $commit . '...' . $head, null, 30);
        if (!$response->ok() && RetryPolicy::isTransient($response)) {
            throw new TransientFailure('push', $response, $asked);
        }
        return $response->ok() && in_array($response->json()['status'] ?? '', ['ahead', 'identical'], true);
    }

    private function treeOrRetry(string $commit, array $asked): string
    {
        try {
            return $this->treeOf($commit);
        } catch (TransientFailure $failure) {
            throw new TransientFailure('push', $failure->response, $asked);
        }
    }

    private function landed(array $state, array $flight, callable $log): array
    {
        $sent = array_fill_keys($flight['blobs'], true);
        $state['pending'] = array_values(array_filter($state['pending'], static fn(string $id): bool => !isset($sent[$id])));
        $state['pushed'] = array_values(array_unique(array_merge($state['pushed'], $flight['blobs'])));
        $state['uploaded'] += count($flight['blobs']);
        $state['packs']++;
        $state['bytes'] += (int) ($flight['bytes'] ?? 0);
        unset($state['failures']['push'], $state['flight'], $state['recheck']);
        $log(sprintf(
            __('Sent pack %1$d to GitHub: %2$d files, %3$s, in %4$.1f seconds; %5$d files left.', 'wp2vercel'),
            $state['packs'],
            count($flight['blobs']),
            self::megabytes((int) ($flight['bytes'] ?? 0)),
            (float) ($flight['seconds'] ?? 0),
            count($state['pending'])
        ));

        if (!$flight['final']) {
            $state['upload_ref'] = $flight['id'];
            return $state;
        }
        $created = !empty($state['reuse_parent']) && $flight['id'] === $state['parent'];
        if ($created) {
            $log(sprintf('Created branch %s from %s.', $this->branch, $this->baseBranch));
        } else {
            $log(sprintf('Pushed commit %s to %s (%d files uploaded).', substr($flight['id'], 0, 7), $this->branch, $state['uploaded']));
        }
        return $this->cleanUpAfter($state, $this->finished($state, $flight['id'], !$created), !$this->supports($state, 'atomic'));
    }

    private function cleanUpAfter(array $state, array $result, bool $removeUploadRef): array
    {
        return [
            'phase' => 'cleanup',
            'result' => $result,
            'remove_upload_ref' => $removeUploadRef && (string) ($state['upload_ref'] ?? '') !== '',
            'upload_ref' => (string) ($state['upload_ref'] ?? ''),
            'other_uploads' => (array) ($state['other_uploads'] ?? []),
            'capabilities' => (array) ($state['capabilities'] ?? []),
            'failures' => [],
        ];
    }

    private function cleanUp(array $state, Deadline $deadline, callable $log): array
    {
        if (!empty($state['remove_upload_ref'])) {
            $this->removeUploadRef($state, $log);
        }
        $this->removeAbandonedUploads($state, $deadline, $log);
        return (array) $state['result'];
    }

    private function finished(array $state, string $commit, bool $committed): array
    {
        $result = [
            'done' => true,
            'branch' => $this->branch,
            'url' => 'https://github.com/' . $this->repository . '/tree/' . $this->branch,
            'commit' => $commit,
            'uploaded' => (int) ($state['uploaded'] ?? 0),
            'packs' => (int) ($state['packs'] ?? 0),
            'bytes' => (int) ($state['bytes'] ?? 0),
            'skipped' => (array) ($state['skipped'] ?? []),
        ];
        if ($committed) {
            $result['commit_url'] = 'https://github.com/' . $this->repository . '/commit/' . $commit;
        }
        return $result;
    }

    private function removeUploadRef(array $state, callable $log): void
    {
        if ((string) ($state['upload_ref'] ?? '') === '' || !$this->supports($state, 'delete-refs')) {
            return;
        }
        $response = $this->git->push(
            [ReceivePack::update($this->uploadRef(), (string) $state['upload_ref'], '')],
            $this->capabilitiesFor($state, 1),
            null,
            self::CLEANUP_TIMEOUT_SECONDS
        );
        try {
            $removed = $response->ok() && ReportStatus::parse($response->body, $this->supports($state, 'side-band-64k'))->accepted();
        } catch (GitProtocolError) {
            $removed = false;
        }
        if (!$removed) {
            $log(sprintf(
                __('The unfinished upload %1$s could not be removed from GitHub (%2$s). It does no harm; the next publish reuses or removes it.', 'wp2vercel'),
                $this->uploadRef(),
                $response->describe()
            ));
        }
    }

    private function removeAbandonedUploads(array $state, Deadline $deadline, callable $log): void
    {
        if (!$this->supports($state, 'delete-refs')) {
            return;
        }
        $updates = [];
        foreach ((array) ($state['other_uploads'] ?? []) as $ref => $id) {
            if ($deadline->passed()) {
                break;
            }
            if ($this->committedBefore((string) $id, time() - self::ABANDONED_UPLOAD_SECONDS)) {
                $updates[] = ReceivePack::update((string) $ref, (string) $id, '');
            }
        }
        if ($updates === []) {
            return;
        }
        $response = $this->git->push($updates, $this->capabilitiesFor($state, 1), null, self::CLEANUP_TIMEOUT_SECONDS);
        try {
            $removed = $response->ok() ? count($updates) - count(ReportStatus::parse($response->body, $this->supports($state, 'side-band-64k'))->rejections()) : 0;
        } catch (GitProtocolError) {
            $removed = 0;
        }
        if ($removed > 0) {
            $log(sprintf(__('Removed %d unfinished uploads older than a week from GitHub.', 'wp2vercel'), $removed));
        }
    }

    private function committedBefore(string $commit, int $moment): bool
    {
        $response = $this->api('GET', '/git/commits/' . $commit, null, 30);
        $date = $response->ok() ? strtotime((string) ($response->json()['committer']['date'] ?? '')) : false;
        return $date !== false && $date < $moment;
    }

    private function advertisement(string $step, ?array $state): RefAdvertisement
    {
        $response = $this->git->discover();
        if (!$response->ok()) {
            throw RetryPolicy::isTransient($response)
                ? new TransientFailure($step, $response, $state)
                : new DeployFailed($this->connectionProblem($response));
        }
        try {
            return RefAdvertisement::parse($response->body);
        } catch (GitProtocolError $error) {
            throw TransientFailure::because($step, 'unreadable answer: ' . $error->getMessage(), $state);
        }
    }

    private function treeOf(string $commit): string
    {
        $response = $this->api('GET', '/git/commits/' . $commit);
        $tree = $response->ok() ? (string) ($response->json()['tree']['sha'] ?? '') : '';
        if ($tree !== '') {
            return $tree;
        }
        throw $this->restFailure($response, __('Could not read the latest commit (%s).', 'wp2vercel'));
    }

    private function lister(): Closure
    {
        return function (string $tree, bool $recursive): array {
            $response = $this->api('GET', '/git/trees/' . $tree . ($recursive ? '?recursive=1' : ''));
            if ($response->ok()) {
                return $response->json();
            }
            throw $this->restFailure($response, __('Could not list the repository tree (%s).', 'wp2vercel'));
        };
    }

    private function uploadedBlobs(string $commit): array
    {
        $ids = [];
        foreach ((array) (($this->lister())($this->treeOf($commit), false)['tree'] ?? []) as $node) {
            if (($node['type'] ?? '') === 'blob' && is_string($node['sha'] ?? null)) {
                $ids[] = $node['sha'];
            }
        }
        return $ids;
    }

    private function restFailure(HttpResponse $response, string $problem): Throwable
    {
        if (!$response->ok() && RetryPolicy::isTransient($response)) {
            return new TransientFailure('tree', $response);
        }
        if (in_array($response->status, [401, 403, 404], true)) {
            return new DeployFailed($this->connectionProblem($response));
        }
        return new DeployFailed(sprintf($problem, $response->describe()));
    }

    private function publishable(Manifest $manifest, array $leftOut = []): array
    {
        $prefix = $this->prefix();
        $leftOut = array_fill_keys(array_map('strval', $leftOut), true);
        $files = [];
        $skipped = [];
        foreach ($manifest->entries() as $entry) {
            $path = (string) $entry['path'];
            $size = (int) $entry['size'];
            $reason = match (true) {
                preg_match(self::UNUSABLE_NAME, $path) === 1 => 'name',
                $size >= self::MAX_FILE_BYTES => 'size',
                isset($leftOut[$path]) => 'memory',
                default => '',
            };
            if ($reason !== '') {
                $skipped[] = ['path' => $path, 'size' => $size, 'reason' => $reason];
                continue;
            }
            $files[$prefix . $path] = ['id' => (string) $entry['git'], 'size' => $size, 'source' => $path];
        }
        return [$files, $skipped];
    }

    private function largestFile(): int
    {
        if ($this->git->streamsFromDisk()) {
            return self::MAX_FILE_BYTES;
        }
        $limit = self::bytes((string) ini_get('memory_limit'));
        if ($limit <= 0) {
            return self::MAX_FILE_BYTES;
        }
        return (int) max(self::BUFFERED_PACK_BYTES, min(self::MAX_FILE_BYTES, intdiv($limit - memory_get_usage(true), self::BUFFERED_COPIES)));
    }

    private static function bytes(string $setting): int
    {
        $setting = trim($setting);
        $number = (int) $setting;
        return match (strtolower(substr($setting, -1))) {
            'g' => $number * 1073741824,
            'm' => $number * 1048576,
            'k' => $number * 1024,
            default => $number,
        };
    }

    private function tree(array $kept, array $files): TreeBuilder
    {
        $builder = new TreeBuilder();
        foreach ($kept as [$path, $mode, $id]) {
            $builder->add((string) $path, (string) $mode, (string) $id);
        }
        foreach ($files as $path => $file) {
            $builder->add((string) $path, TreeBuilder::FILE_MODE, $file['id']);
        }
        return $builder;
    }

    private function nextBatch(array $pending, array $byId, int $limit): array
    {
        $batch = [];
        $bytes = 0;
        foreach ($pending as $id) {
            $size = $this->fileFor($byId, $id)['size'];
            if ($batch === [] || $bytes + $size <= $limit) {
                $batch[] = $id;
                $bytes += $size;
            }
        }
        return $batch;
    }

    private function fileFor(array $byId, string $id): array
    {
        return $byId[$id] ?? throw new DeployFailed(__('The site files changed while publishing. Publish again.', 'wp2vercel'));
    }

    private function writePack(Manifest $manifest, array $byId, array $blobs, array $objects): PackFile
    {
        $writer = new PackWriter($this->packPath($manifest), count($blobs) + count($objects));
        try {
            foreach ($blobs as $id) {
                $file = $this->fileFor($byId, $id);
                $writer->addFile($manifest->absolutePath($file['source']), $file['size'], $id, $file['source']);
            }
            foreach ($objects as [$type, $content]) {
                $writer->addObject($type, $content);
            }
            return $writer->finish();
        } catch (Throwable $error) {
            $writer->abandon();
            throw $error;
        }
    }

    private function packPath(Manifest $manifest): string
    {
        $site = rtrim($manifest->absolutePath(''), '/');
        $folder = $this->workDirectory ?? dirname($site);
        if (is_dir($folder) && is_writable($folder)) {
            return rtrim($folder, '/') . '/' . self::PACK_FILE;
        }
        return rtrim(sys_get_temp_dir(), '/') . '/wp2vercel-' . substr(md5($site), 0, 12) . '-' . self::PACK_FILE;
    }

    private function capabilitiesFor(array $state, int $updates): array
    {
        $wanted = ['report-status'];
        foreach (['side-band-64k', 'quiet'] as $capability) {
            if ($this->supports($state, $capability)) {
                $wanted[] = $capability;
            }
        }
        if ($updates > 1 && $this->supports($state, 'atomic')) {
            $wanted[] = 'atomic';
        }
        if ($this->supports($state, 'agent')) {
            $wanted[] = 'agent=wp2vercel/' . (defined('WP2VERCEL_VERSION') ? WP2VERCEL_VERSION : 'dev');
        }
        return $wanted;
    }

    private function supports(array $state, string $capability): bool
    {
        return in_array($capability, (array) ($state['capabilities'] ?? []), true);
    }

    private function isProtectedPath(string $relative): bool
    {
        return (bool) preg_match('~^(?:\.git|\.github/|\.vercel/|README(?:\.md)?$|LICENSE(?:\.md)?$|\.vercelignore$)~i', $relative);
    }

    private function prefix(): string
    {
        return $this->directory === '' ? '' : $this->directory . '/';
    }

    private function branchRef(): string
    {
        return 'refs/heads/' . $this->branch;
    }

    private function uploadRef(): string
    {
        return self::UPLOAD_REF_PREFIX . $this->branch;
    }

    private static function shortId(string $id): string
    {
        return $id === '' ? __('no commit', 'wp2vercel') : substr($id, 0, 7);
    }

    private static function megabytes(int $bytes): string
    {
        return sprintf('%.1f MB', $bytes / 1048576);
    }

    private function apiHeaders(): array
    {
        return [
            'Authorization' => 'Bearer ' . $this->token,
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
            'Content-Type' => 'application/json',
        ];
    }

    private function api(string $method, string $path, ?array $payload = null, int $timeout = 60): HttpResponse
    {
        return $this->http->request(
            $method,
            self::API . '/repos/' . $this->repository . $path,
            $this->apiHeaders(),
            $payload === null ? null : (string) wp_json_encode($payload),
            $timeout
        );
    }
}
