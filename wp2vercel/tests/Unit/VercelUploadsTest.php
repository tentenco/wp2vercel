<?php

declare(strict_types=1);

namespace WP2Vercel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP2Vercel\Build\Deadline;
use WP2Vercel\Deploy\DeployFailed;
use WP2Vercel\Deploy\VercelDeployer;
use WP2Vercel\Http\HttpClient;
use WP2Vercel\Http\HttpResponse;
use WP2Vercel\Tests\Support\FakeHttpClient;
use WP2Vercel\Tests\Support\FakeParallelHttpClient;
use WP2Vercel\Tests\Support\TemporarySite;

final class VercelUploadsTest extends TestCase
{
    private array $log = [];
    private array $slept = [];

    private function logger(): callable
    {
        return function (string $message): void {
            $this->log[] = $message;
        };
    }

    private function vercel(HttpClient $http, int $concurrency = VercelDeployer::DEFAULT_CONCURRENCY, int $roundBytes = VercelDeployer::DEFAULT_ROUND_BYTES): VercelDeployer
    {
        return new VercelDeployer($http, 'token', 'site', '', false, $concurrency, $roundBytes, null, function (int $seconds): void {
            $this->slept[] = $seconds;
        });
    }

    private function answerCreates(FakeHttpClient $http, array $missing, ?callable $first = null): void
    {
        $creates = 0;
        $http->on('POST', '~/v13/deployments~', static function () use (&$creates, $missing, $first): HttpResponse {
            $creates++;
            if ($first !== null && $creates === 1) {
                return $first();
            }
            return $missing !== [] && $creates <= ($first === null ? 1 : 2)
                ? FakeHttpClient::json(400, ['error' => ['code' => 'missing_files', 'message' => 'Missing files', 'missing' => $missing]])
                : FakeHttpClient::json(200, ['id' => 'dpl_1', 'url' => 'site-abc.vercel.app', 'inspectorUrl' => 'https://vercel.com/i']);
        });
        $http->on('GET', '~/v13/deployments/dpl_1~', static fn(): HttpResponse => FakeHttpClient::json(200, ['readyState' => 'READY', 'alias' => []]));
    }

    private function answerUploads(FakeHttpClient $http, array $answers): void
    {
        $http->on('POST', '~/v2/files~', static function () use (&$answers): HttpResponse {
            return array_shift($answers) ?? FakeHttpClient::json(200, []);
        });
    }

    private function slices(VercelDeployer $deployer, TemporarySite $site, int $limit): array
    {
        $manifest = $site->manifest();
        $state = [];
        for ($slice = 0; $slice < $limit && empty($state['done']); $slice++) {
            $state['wait_until'] = 0;
            $state = $deployer->advance($state, $manifest, new Deadline(5), $this->logger());
        }
        return $state;
    }

    public function testAnUploadCutOffByAConnectionErrorIsSentAgainInTheSameRun(): void
    {
        $site = new TemporarySite(['index.html' => 'home', 'about.html' => 'about']);
        $http = new FakeHttpClient();
        $this->answerCreates($http, [sha1('about')]);
        $this->answerUploads($http, [new HttpResponse(0, '', [], 'cURL error 52: Empty reply from server')]);

        $state = $this->vercel($http)->advance([], $site->manifest(), new Deadline(5), $this->logger());

        self::assertTrue($state['done']);
        self::assertSame(1, $state['uploaded']);
        self::assertSame([], $state['failures']);
        self::assertSame([2], $this->slept);
        $uploads = $http->sent('POST', '~/v2/files~');
        self::assertCount(2, $uploads);
        self::assertSame('about', $uploads[1]['body']);
        self::assertContains('1 upload to Vercel did not go through (cURL error 52: Empty reply from server). Trying again in 2 seconds.', $this->log);
    }

    public function testCreatingAndCheckingTheDeploymentAreRetriedAfterServerErrors(): void
    {
        $site = new TemporarySite(['index.html' => 'home']);
        $http = new FakeHttpClient();
        $polls = 0;
        $http->on('GET', '~/v13/deployments/dpl_1~', static function () use (&$polls): HttpResponse {
            $polls++;
            return $polls === 1 ? FakeHttpClient::json(503, []) : FakeHttpClient::json(200, ['readyState' => 'READY']);
        });
        $this->answerCreates($http, [], static fn(): HttpResponse => FakeHttpClient::json(502, ['error' => ['message' => 'Bad Gateway']]));
        $deployer = $this->vercel($http);

        $before = time();
        $state = $deployer->advance([], $site->manifest(), new Deadline(5), $this->logger());
        self::assertSame([2], $this->slept);
        self::assertSame('poll', $state['phase']);
        self::assertSame(['poll' => 1], $state['failures']);
        self::assertSame(0, $state['polls']);
        self::assertGreaterThanOrEqual($before + 3, $state['wait_until']);
        self::assertStringContainsString('Vercel did not answer as expected (HTTP 502: Bad Gateway). Trying again in 2 seconds.', implode("\n", $this->log));

        $state['wait_until'] = 0;
        $state = $deployer->advance($state, $site->manifest(), new Deadline(5), $this->logger());
        self::assertTrue($state['done']);
        self::assertSame([], $state['failures']);
        self::assertCount(2, $http->sent('POST', '~/v13/deployments\?~'));
        self::assertSame(1, $state['attempts']);
    }

    public function testRetryAfterIsHonouredWithinTheSliceOrAcrossSlicesUpToACap(): void
    {
        $site = new TemporarySite(['index.html' => 'home']);
        $sha = sha1('home');
        $http = new FakeHttpClient();
        $this->answerCreates($http, [$sha]);
        $this->answerUploads($http, [
            FakeHttpClient::json(429, ['error' => ['code' => 'rate_limited', 'message' => 'Slow down']], ['retry-after' => '1']),
            FakeHttpClient::json(429, ['error' => ['code' => 'rate_limited', 'message' => 'Slow down']], ['retry-after' => '30']),
            FakeHttpClient::json(503, [], ['retry-after' => '86400']),
        ]);
        $deployer = $this->vercel($http);
        $manifest = $site->manifest();

        $before = time();
        $state = $deployer->advance([], $manifest, new Deadline(5), $this->logger());
        self::assertSame([1], $this->slept);
        self::assertSame('upload', $state['phase']);
        self::assertSame([$sha], $state['missing']);
        self::assertSame(['upload:' . $sha => 2], $state['failures']);
        self::assertGreaterThanOrEqual($before + 30, $state['wait_until']);
        self::assertLessThanOrEqual(time() + 30, $state['wait_until']);

        $state['wait_until'] = 0;
        $before = time();
        $state = $deployer->advance($state, $manifest, new Deadline(5), $this->logger());
        self::assertGreaterThanOrEqual($before + 300, $state['wait_until']);
        self::assertLessThanOrEqual(time() + 300, $state['wait_until']);
        self::assertSame(3, $state['failures']['upload:' . $sha]);

        $state['wait_until'] = 0;
        $state = $deployer->advance($state, $manifest, new Deadline(5), $this->logger());
        self::assertTrue($state['done']);
        self::assertCount(4, $http->sent('POST', '~/v2/files~'));
    }

    public function testARateLimitAnswerWaitsUntilTheLimitResetsInsteadOfFailing(): void
    {
        $site = new TemporarySite(['index.html' => 'home']);
        $http = new FakeHttpClient();
        $reset = time() + 45;
        $this->answerCreates($http, [], static fn(): HttpResponse => FakeHttpClient::json(
            403,
            ['error' => ['code' => 'rate_limited', 'message' => 'Too many deployments']],
            ['x-ratelimit-reset' => (string) $reset, 'x-ratelimit-remaining' => '0']
        ));

        $state = $this->vercel($http)->advance([], $site->manifest(), new Deadline(5), $this->logger());

        self::assertSame('create', $state['phase']);
        self::assertSame(['create' => 1], $state['failures']);
        self::assertSame(0, $state['attempts']);
        self::assertGreaterThanOrEqual($reset + 1, $state['wait_until']);
        self::assertLessThanOrEqual($reset + 2, $state['wait_until']);
        self::assertSame([], $this->slept);
    }

    public function testTheRetryStateIsCarriedToTheNextSlice(): void
    {
        $site = new TemporarySite(['index.html' => 'home']);
        $http = new FakeHttpClient();
        $this->answerCreates($http, [sha1('home')]);
        $this->answerUploads($http, [FakeHttpClient::json(500, ['error' => ['message' => 'Internal error']])]);
        $deployer = $this->vercel($http);
        $manifest = $site->manifest();

        $state = $deployer->advance([], $manifest, new Deadline(2.5), $this->logger());
        self::assertSame([], $this->slept);
        self::assertSame('upload', $state['phase']);
        self::assertSame(['upload:' . sha1('home') => 1], $state['failures']);
        self::assertGreaterThan(time(), $state['wait_until']);

        $sent = count($http->requests);
        $stored = json_decode((string) json_encode($state), true);
        self::assertSame($state, $deployer->advance($stored, $manifest, new Deadline(5), $this->logger()));
        self::assertCount($sent, $http->requests);

        $stored['wait_until'] = time() - 1;
        $state = $deployer->advance($stored, $manifest, new Deadline(5), $this->logger());
        self::assertTrue($state['done']);
        self::assertSame([], $state['failures']);
        self::assertCount(2, $http->sent('POST', '~/v2/files~'));
    }

    public function testTheSameUploadFailingSixTimesInARowAcrossSlicesStopsThePublish(): void
    {
        $site = new TemporarySite(['index.html' => 'home', 'about/index.html' => 'about']);
        $http = new FakeHttpClient();
        $this->answerCreates($http, [sha1('about')]);
        $http->on('POST', '~/v2/files~', static fn(): HttpResponse => FakeHttpClient::json(503, ['error' => ['message' => 'Service Unavailable']]));
        $deployer = $this->vercel($http);

        try {
            $this->slices($deployer, $site, 20);
            self::fail('Expected the publish to stop.');
        } catch (DeployFailed $error) {
            self::assertSame(
                'Uploading about/index.html to Vercel failed 6 times in a row (HTTP 503: Service Unavailable). Publish again later; Vercel keeps the files that were already uploaded, so the next publish sends only the rest.',
                $error->getMessage()
            );
        }
        self::assertCount(6, $http->sent('POST', '~/v2/files~'));
        self::assertSame([2], $this->slept);
    }

    public function testAnswersThatAnotherTryCannotFixStopThePublishAtOnce(): void
    {
        $site = new TemporarySite(['index.html' => 'home']);
        $refused = new FakeHttpClient();
        $refused->on('POST', '~/v13/deployments~', static fn(): HttpResponse => FakeHttpClient::json(401, ['error' => ['code' => 'forbidden', 'message' => 'Invalid token']]));
        try {
            $this->vercel($refused)->advance([], $site->manifest(), new Deadline(5), $this->logger());
            self::fail('Expected the deployment to fail.');
        } catch (DeployFailed $error) {
            self::assertStringContainsString('Vercel did not accept the access token (HTTP 401: Invalid token)', $error->getMessage());
        }
        self::assertCount(1, $refused->requests);

        $missing = new FakeHttpClient();
        $this->answerCreates($missing, [sha1('home')]);
        $this->answerUploads($missing, [FakeHttpClient::json(404, ['error' => ['message' => 'Not Found']])]);
        try {
            $this->vercel($missing)->advance([], $site->manifest(), new Deadline(5), $this->logger());
            self::fail('Expected the upload to fail.');
        } catch (DeployFailed $error) {
            self::assertSame('Uploading index.html to Vercel failed (HTTP 404: Not Found).', $error->getMessage());
        }
        self::assertCount(1, $missing->sent('POST', '~/v2/files~'));
        self::assertSame([], $this->slept);
    }

    public function testFilesGoUpSeveralAtATimeAndOnlyTheFailedOnesAreSentAgain(): void
    {
        $files = [];
        for ($page = 1; $page <= 10; $page++) {
            $files['page-' . $page . '.html'] = '<p>' . $page . '</p>';
        }
        $site = new TemporarySite($files);
        $missing = array_map('sha1', array_values($files));
        $parallel = new FakeParallelHttpClient();
        $this->answerCreates($parallel->inner, $missing);
        $tries = [];
        $parallel->inner->on('POST', '~/v2/files~', static function (array $request) use (&$tries): HttpResponse {
            $sha = $request['headers']['x-vercel-digest'];
            $tries[$sha] = ($tries[$sha] ?? 0) + 1;
            if ($sha !== sha1((string) $request['body']) || $request['headers']['Content-Length'] !== (string) strlen((string) $request['body'])) {
                return FakeHttpClient::json(400, ['error' => ['message' => 'Digest mismatch']]);
            }
            return match (true) {
                $sha === sha1('<p>3</p>') && $tries[$sha] === 1 => new HttpResponse(0, '', [], 'cURL error 28: Operation timed out'),
                $sha === sha1('<p>7</p>') && $tries[$sha] === 1 => FakeHttpClient::json(502, ['error' => ['message' => 'Bad Gateway']]),
                default => FakeHttpClient::json(200, []),
            };
        });

        $state = $this->vercel($parallel, 4)->advance([], $site->manifest(), new Deadline(5), $this->logger());

        self::assertTrue($state['done']);
        self::assertSame(10, $state['uploaded']);
        self::assertSame([], $state['failures']);
        self::assertSame([2, 2], $this->slept);
        self::assertSame([
            [$missing[0], $missing[1], $missing[2], $missing[3]],
            [$missing[2], $missing[4], $missing[5], $missing[6]],
            [$missing[6], $missing[7], $missing[8], $missing[9]],
        ], array_map('array_keys', $parallel->rounds));
        $expected = array_fill_keys($missing, 1);
        $expected[sha1('<p>3</p>')] = 2;
        $expected[sha1('<p>7</p>')] = 2;
        self::assertSame($expected, $tries);
    }

    public function testRoundsStayWithinTheByteCapAndBigFilesGoAlone(): void
    {
        $files = [
            'a.html' => str_repeat('a', 400),
            'b.html' => str_repeat('b', 400),
            'big.bin' => str_repeat('z', 2000),
            'c.html' => str_repeat('c', 300),
            'd.html' => str_repeat('d', 300),
        ];
        $site = new TemporarySite($files);
        $parallel = new FakeParallelHttpClient();
        $this->answerCreates($parallel->inner, array_map('sha1', array_values($files)));
        $this->answerUploads($parallel->inner, []);

        $state = $this->vercel($parallel, 8, 1000)->advance([], $site->manifest(), new Deadline(5), $this->logger());

        self::assertTrue($state['done']);
        self::assertSame([[400, 400], [2000], [300, 300]], array_map('array_values', $parallel->rounds));
    }

    public function testAClientWithoutParallelRequestsUploadsOneFileAtATime(): void
    {
        $files = ['one.html' => 'one', 'two.html' => 'two', 'three.html' => 'three'];
        $site = new TemporarySite($files);
        $http = new FakeHttpClient();
        $this->answerCreates($http, array_map('sha1', array_values($files)));
        $this->answerUploads($http, [FakeHttpClient::json(504, [])]);

        $state = $this->vercel($http, 8)->advance([], $site->manifest(), new Deadline(5), $this->logger());

        self::assertTrue($state['done']);
        self::assertSame(3, $state['uploaded']);
        self::assertSame([2], $this->slept);
        self::assertSame(['one', 'one', 'two', 'three'], array_column($http->sent('POST', '~/v2/files~'), 'body'));
        self::assertSame(['3', '3', '3', '5'], array_map(static fn(array $request): string => $request['headers']['Content-Length'], $http->sent('POST', '~/v2/files~')));
    }
}
