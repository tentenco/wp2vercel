<?php

declare(strict_types=1);

namespace WP2Vercel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP2Vercel\Http\HttpResponse;
use WP2Vercel\Http\RetryPolicy;
use WP2Vercel\Tests\Support\FakeHttpClient;

final class RetryPolicyTest extends TestCase
{
    public function testOnlyAnswersThatAnotherTryCanFixAreRetried(): void
    {
        $policy = new RetryPolicy(rateLimitCodes: ['rate_limited']);
        $offline = static fn(string $error): HttpResponse => new HttpResponse(0, '', [], $error);

        foreach ([6, 7, 28, 35, 52, 55, 56] as $code) {
            self::assertTrue($policy->shouldRetry($offline('cURL error ' . $code . ': failed')), 'cURL error ' . $code);
        }
        self::assertTrue($policy->shouldRetry($offline('fsockopen(): Unable to connect to ssl://api.vercel.com:443 (Connection refused)')));
        self::assertFalse($policy->shouldRetry($offline('cURL error 60: SSL certificate problem: unable to get local issuer certificate')));
        self::assertFalse($policy->shouldRetry($offline('Could not read /site/index.html')));

        foreach ([408, 429, 500, 502, 503, 504] as $status) {
            self::assertTrue($policy->shouldRetry(FakeHttpClient::json($status, [])), 'HTTP ' . $status);
        }
        foreach ([400, 401, 402, 403, 404, 409, 413, 422] as $status) {
            self::assertFalse($policy->shouldRetry(FakeHttpClient::json($status, ['error' => ['code' => 'forbidden']])), 'HTTP ' . $status);
        }

        $limited = FakeHttpClient::json(403, ['error' => ['code' => 'rate_limited', 'message' => 'Too many requests']]);
        self::assertTrue($policy->shouldRetry($limited));
        self::assertFalse((new RetryPolicy())->shouldRetry($limited));
    }

    public function testWaitsLongerAfterEachFailureUpToTheLongestDelayAndThenGivesUp(): void
    {
        $policy = new RetryPolicy();
        $busy = FakeHttpClient::json(503, []);
        $now = time();

        self::assertSame([2, 4, 8, 16, 32, 60, 60], array_map(static fn(int $failures): int => $policy->delaySeconds($busy, $failures, $now), range(1, 7)));
        self::assertFalse($policy->exhausted(5));
        self::assertTrue($policy->exhausted(6));

        $steady = new RetryPolicy(attempts: 21, firstDelaySeconds: 10, growth: 1.0);
        self::assertSame(10, $steady->delaySeconds($busy, 15, $now));
        self::assertFalse($steady->exhausted(20));
        self::assertTrue($steady->exhausted(21));
    }

    public function testHonoursWhatTheServerAsksForUpToTheCap(): void
    {
        $policy = new RetryPolicy(rateLimitCodes: ['rate_limited']);
        $now = 1_800_000_000;

        self::assertSame(7, $policy->delaySeconds(FakeHttpClient::json(429, [], ['retry-after' => '7']), 1, $now));
        self::assertSame(20, $policy->delaySeconds(FakeHttpClient::json(503, [], ['retry-after' => gmdate('D, d M Y H:i:s', $now + 20) . ' GMT']), 1, $now));
        self::assertSame(1, $policy->delaySeconds(FakeHttpClient::json(503, [], ['retry-after' => '0']), 3, $now));
        self::assertSame(300, $policy->delaySeconds(FakeHttpClient::json(429, [], ['retry-after' => '86400']), 1, $now));
        self::assertSame(41, $policy->delaySeconds(FakeHttpClient::json(429, [], ['x-ratelimit-reset' => (string) ($now + 40)]), 1, $now));
        self::assertSame(41, $policy->delaySeconds(FakeHttpClient::json(403, ['error' => ['code' => 'rate_limited']], ['x-ratelimit-reset' => (string) ($now + 40)]), 1, $now));
        self::assertSame(300, $policy->delaySeconds(FakeHttpClient::json(429, [], ['x-ratelimit-reset' => (string) ($now + 7200)]), 1, $now));

        $notLimited = FakeHttpClient::json(502, [], ['x-ratelimit-reset' => (string) ($now + 3000), 'x-ratelimit-remaining' => '87']);
        self::assertSame(4, $policy->delaySeconds($notLimited, 2, $now));
    }
}
