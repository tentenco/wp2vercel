<?php

declare(strict_types=1);

namespace WP2Vercel\Deploy;

use Closure;
use WP2Vercel\Build\Deadline;
use WP2Vercel\Http\HttpClient;
use WP2Vercel\Http\HttpRequest;
use WP2Vercel\Http\HttpResponse;
use WP2Vercel\Http\ParallelHttpClient;
use WP2Vercel\Http\RetryPolicy;
use WP2Vercel\Output\Manifest;

final class VercelDeployer implements Deployer
{
    public const DEFAULT_CONCURRENCY = 8;
    public const DEFAULT_ROUND_BYTES = 32 * 1024 * 1024;

    private const API = 'https://api.vercel.com';
    private const MAX_FILE_BYTES = 100 * 1024 * 1024;
    private const MAX_CREATE_ATTEMPTS = 4;
    private const MAX_POLLS = 120;
    private const POLL_INTERVAL_SECONDS = 3;
    private const FAILED_STATES = ['ERROR', 'CANCELED'];
    private const MOST_CONCURRENT = 16;
    private const RATE_LIMIT_CODES = ['rate_limited'];
    private const SHORTEST_UPLOAD_TIMEOUT = 60;
    private const LONGEST_UPLOAD_TIMEOUT = 300;
    private const UPLOAD_BYTES_PER_SECOND = 128 * 1024;
    private const SLEEP_MARGIN_SECONDS = 1.0;

    private readonly RetryPolicy $retry;
    private readonly Closure $sleep;
    private readonly int $concurrency;

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $token,
        private readonly string $project,
        private readonly string $teamId,
        private readonly bool $production,
        int $concurrency = self::DEFAULT_CONCURRENCY,
        private readonly int $roundBytes = self::DEFAULT_ROUND_BYTES,
        ?RetryPolicy $retry = null,
        ?Closure $sleep = null,
    ) {
        $this->concurrency = max(1, min(self::MOST_CONCURRENT, $concurrency));
        $this->retry = $retry ?? new RetryPolicy(rateLimitCodes: self::RATE_LIMIT_CODES);
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    public function configurationError(): ?string
    {
        if ($this->token === '') {
            return __('Add a Vercel access token before publishing to Vercel.', 'wp2vercel');
        }
        if ($this->project === '') {
            return __('Enter the Vercel project name before publishing to Vercel.', 'wp2vercel');
        }
        return null;
    }

    public function testConnection(): string
    {
        $response = $this->http->request('GET', $this->url('/v9/projects/' . rawurlencode($this->project)), $this->headers());
        if ($response->status === 404) {
            return sprintf('Token accepted. Project "%s" does not exist yet and will be created on the first publish.', $this->project);
        }
        if (!$response->ok()) {
            throw new DeployFailed($this->connectionProblem($response));
        }
        return sprintf('Connected to Vercel project "%s".', (string) ($response->json()['name'] ?? $this->project));
    }

    private function connectionProblem(HttpResponse $response): string
    {
        $answer = $response->describe();
        return match ($response->status) {
            0 => sprintf(__('Vercel could not be reached (%s). Check that this server can open api.vercel.com.', 'wp2vercel'), $answer),
            401, 403 => sprintf(
                __('Vercel did not accept the access token (%s). Check the token. When the project belongs to a team, fill in the Team ID and use a token that can reach that team.', 'wp2vercel'),
                $answer
            ),
            default => 'Vercel rejected the request (' . $answer . ').',
        };
    }

    public function advance(array $state, Manifest $manifest, Deadline $deadline, callable $log): array
    {
        $state += ['phase' => 'create', 'missing' => [], 'attempts' => 0, 'polls' => 0, 'uploaded' => 0, 'failures' => []];

        while (!$deadline->passed()) {
            if (time() < (int) ($state['wait_until'] ?? 0)) {
                return $state;
            }
            switch ($state['phase']) {
                case 'create':
                    $state = $this->create($state, $manifest, $deadline, $log);
                    break;
                case 'upload':
                    $state = $this->upload($state, $manifest, $deadline, $log);
                    break;
                case 'poll':
                    return $this->poll($state, $log);
            }
        }
        return $state;
    }

    private function create(array $state, Manifest $manifest, Deadline $deadline, callable $log): array
    {
        if ($state['attempts'] >= self::MAX_CREATE_ATTEMPTS) {
            throw new DeployFailed('Vercel kept reporting missing files after several uploads.');
        }
        $files = [];
        foreach ($manifest->entries() as $entry) {
            if ($entry['size'] > self::MAX_FILE_BYTES) {
                throw new DeployFailed(sprintf('%s is larger than 100 MB and cannot be deployed to Vercel.', $entry['path']));
            }
            $files[] = ['file' => $entry['path'], 'sha' => $entry['sha1'], 'size' => $entry['size']];
        }

        $payload = [
            'name' => $this->project,
            'project' => $this->project,
            'files' => $files,
            'projectSettings' => ['framework' => null, 'buildCommand' => null, 'installCommand' => null, 'outputDirectory' => null],
            'meta' => ['source' => 'wp2vercel'],
        ];
        if ($this->production) {
            $payload['target'] = 'production';
        }

        $response = $this->http->request(
            'POST',
            $this->url('/v13/deployments', ['skipAutoDetectionConfirmation' => '1']),
            $this->headers() + ['Content-Type' => 'application/json'],
            (string) wp_json_encode($payload),
            120
        );
        $data = $response->json();

        if (($data['error']['code'] ?? '') !== 'missing_files' && $this->retry->shouldRetry($response)) {
            $failures = $this->countFailure($state, 'create');
            if ($this->retry->exhausted($failures)) {
                throw new DeployFailed(sprintf(
                    __('Vercel could not create the deployment: the request failed %1$d times in a row (%2$s). Publish again later; Vercel keeps the files that were already uploaded.', 'wp2vercel'),
                    $failures,
                    $response->describe()
                ));
            }
            $delay = $this->retry->delaySeconds($response, $failures, time());
            return $this->retryLater($state, $delay, $deadline, $log, $this->retryMessage($response, $delay));
        }
        unset($state['failures']['create']);
        $state['attempts']++;

        if (($data['error']['code'] ?? '') === 'missing_files') {
            $state['missing'] = array_values((array) ($data['error']['missing'] ?? []));
            $state['phase'] = 'upload';
            $log(sprintf('Vercel needs %d of %d files.', count($state['missing']), count($files)));
            return $state;
        }
        if (!$response->ok() || empty($data['id'])) {
            throw new DeployFailed(
                in_array($response->status, [0, 401, 403], true)
                    ? $this->connectionProblem($response)
                    : 'Vercel did not accept the deployment (' . $response->describe() . ').'
            );
        }

        $state['id'] = (string) $data['id'];
        $state['url'] = 'https://' . (string) ($data['url'] ?? '');
        $state['inspector_url'] = (string) ($data['inspectorUrl'] ?? '');
        $state['phase'] = 'poll';
        $log('Vercel deployment created: ' . $state['url']);
        return $state;
    }

    private function upload(array $state, Manifest $manifest, Deadline $deadline, callable $log): array
    {
        $paths = $manifest->pathBySha1();
        if ($state['missing'] !== []) {
            $round = $this->nextRound($state['missing'], $paths, $manifest);
            $responses = $this->send($round);
            $sent = [];
            $delays = [];
            $problem = null;
            foreach (array_keys($round) as $sha) {
                $response = $responses[$sha] ?? new HttpResponse(0, '', [], 'No answer');
                if ($response->ok()) {
                    $sent[] = $sha;
                    unset($state['failures']['upload:' . $sha]);
                    continue;
                }
                if (!$this->retry->shouldRetry($response)) {
                    throw new DeployFailed(sprintf('Uploading %s to Vercel failed (%s).', $paths[$sha], $response->describe()));
                }
                $failures = $this->countFailure($state, 'upload:' . $sha);
                if ($this->retry->exhausted($failures)) {
                    throw new DeployFailed(sprintf(
                        __('Uploading %1$s to Vercel failed %2$d times in a row (%3$s). Publish again later; Vercel keeps the files that were already uploaded, so the next publish sends only the rest.', 'wp2vercel'),
                        $paths[$sha],
                        $failures,
                        $response->describe()
                    ));
                }
                $delays[] = $this->retry->delaySeconds($response, $failures, time());
                $problem ??= $response;
            }
            $state['missing'] = array_values(array_diff($state['missing'], $sent));
            $state['uploaded'] += count($sent);
            if ($problem !== null) {
                $delay = max($delays);
                return $this->retryLater($state, $delay, $deadline, $log, sprintf(
                    _n(
                        '%1$d upload to Vercel did not go through (%2$s). Trying again in %3$d seconds.',
                        '%1$d uploads to Vercel did not go through (%2$s). Trying again in %3$d seconds.',
                        count($delays),
                        'wp2vercel'
                    ),
                    count($delays),
                    $problem->describe(),
                    $delay
                ));
            }
        }
        if ($state['missing'] === []) {
            $log(sprintf('Uploaded %d files to Vercel.', $state['uploaded']));
            $state['phase'] = 'create';
        }
        return $state;
    }

    private function nextRound(array $missing, array $paths, Manifest $manifest): array
    {
        $limit = $this->http instanceof ParallelHttpClient ? $this->concurrency : 1;
        $round = [];
        $bytes = 0;
        foreach ($missing as $sha) {
            $sha = (string) $sha;
            if (!isset($paths[$sha])) {
                throw new DeployFailed('Vercel asked for a file that is not part of this build.');
            }
            $file = $manifest->absolutePath($paths[$sha]);
            $size = is_readable($file) ? filesize($file) : false;
            if ($size === false) {
                throw new DeployFailed('Could not read ' . $paths[$sha]);
            }
            if ($round !== [] && $bytes + $size > $this->roundBytes) {
                break;
            }
            $round[$sha] = HttpRequest::uploadingFile('POST', $this->url('/v2/files'), $this->headers() + [
                'Content-Type' => 'application/octet-stream',
                'Content-Length' => (string) $size,
                'x-vercel-digest' => $sha,
            ], $file, self::uploadTimeout($size));
            $bytes += $size;
            if (count($round) >= $limit || $bytes >= $this->roundBytes) {
                break;
            }
        }
        return $round;
    }

    private function send(array $round): array
    {
        if ($this->http instanceof ParallelHttpClient) {
            return $this->http->requestAll($round);
        }
        return array_map(fn(HttpRequest $request): HttpResponse => $request->sendWith($this->http), $round);
    }

    private static function uploadTimeout(int $size): int
    {
        return min(self::LONGEST_UPLOAD_TIMEOUT, self::SHORTEST_UPLOAD_TIMEOUT + intdiv($size, self::UPLOAD_BYTES_PER_SECOND));
    }

    private function poll(array $state, callable $log): array
    {
        $response = $this->http->request('GET', $this->url('/v13/deployments/' . rawurlencode((string) $state['id'])), $this->headers());
        if ($this->retry->shouldRetry($response)) {
            $failures = $this->countFailure($state, 'poll');
            if ($this->retry->exhausted($failures)) {
                throw new DeployFailed(sprintf(
                    __('Vercel did not report the state of the deployment %1$d times in a row (%2$s). Check %3$s', 'wp2vercel'),
                    $failures,
                    $response->describe(),
                    $state['inspector_url'] ?: $state['url']
                ));
            }
            $delay = max(self::POLL_INTERVAL_SECONDS, $this->retry->delaySeconds($response, $failures, time()));
            $log($this->retryMessage($response, $delay));
            $state['wait_until'] = time() + $delay;
            return $state;
        }
        unset($state['failures']['poll']);

        $data = $response->json();
        $readyState = (string) ($data['readyState'] ?? $data['status'] ?? '');
        $state['polls']++;

        if ($readyState === 'READY') {
            $state['done'] = true;
            $state['ready_state'] = $readyState;
            $state['aliases'] = array_values(array_map(static fn($alias): string => 'https://' . $alias, (array) ($data['alias'] ?? [])));
            $log('Vercel deployment is ready: ' . $state['url']);
            return $state;
        }
        if (in_array($readyState, self::FAILED_STATES, true)) {
            throw new DeployFailed('Vercel reported the deployment as ' . $readyState . '. ' . (string) ($data['errorMessage'] ?? ''));
        }
        if ($state['polls'] >= self::MAX_POLLS) {
            throw new DeployFailed('Vercel did not finish the deployment in time. Check ' . ($state['inspector_url'] ?: $state['url']));
        }
        $state['wait_until'] = time() + self::POLL_INTERVAL_SECONDS;
        return $state;
    }

    private function countFailure(array &$state, string $request): int
    {
        $state['failures'][$request] = (int) ($state['failures'][$request] ?? 0) + 1;
        return $state['failures'][$request];
    }

    private function retryLater(array $state, int $seconds, Deadline $deadline, callable $log, string $message): array
    {
        $log($message);
        if ($seconds + self::SLEEP_MARGIN_SECONDS < $deadline->remaining()) {
            ($this->sleep)($seconds);
            return $state;
        }
        $state['wait_until'] = time() + $seconds;
        return $state;
    }

    private function retryMessage(HttpResponse $response, int $seconds): string
    {
        return sprintf(__('Vercel did not answer as expected (%1$s). Trying again in %2$d seconds.', 'wp2vercel'), $response->describe(), $seconds);
    }

    private function headers(): array
    {
        return ['Authorization' => 'Bearer ' . $this->token];
    }

    private function url(string $path, array $query = []): string
    {
        if ($this->teamId !== '') {
            $query['teamId'] = $this->teamId;
        }
        return self::API . $path . ($query === [] ? '' : '?' . http_build_query($query));
    }
}
