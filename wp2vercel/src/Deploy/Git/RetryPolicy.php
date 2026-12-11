<?php

declare(strict_types=1);

namespace WP2Vercel\Deploy\Git;

use WP2Vercel\Http\HttpResponse;

final class RetryPolicy
{
    public const MAX_FAILURES = 6;

    private const FIRST_PAUSE_SECONDS = 5;
    private const PAUSE_GROWTH = 3;
    private const LONGEST_BACKOFF_SECONDS = 300;
    private const RATE_LIMIT_PAUSE_SECONDS = 60;
    private const LONGEST_REQUESTED_PAUSE_SECONDS = 900;

    public static function isTransient(HttpResponse $response): bool
    {
        return $response->status === 0
            || $response->status === 400
            || $response->status === 408
            || $response->status === 429
            || $response->status >= 500
            || self::isRateLimited($response);
    }

    public static function isRateLimited(HttpResponse $response): bool
    {
        if ($response->status === 429) {
            return true;
        }
        if ($response->status !== 403) {
            return false;
        }
        return $response->header('x-ratelimit-remaining') === '0'
            || $response->header('retry-after') !== ''
            || stripos($response->body, 'rate limit') !== false;
    }

    public static function timedOut(HttpResponse $response): bool
    {
        return $response->status === 0
            && (str_contains($response->error, 'cURL error 28') || stripos($response->error, 'timed out') !== false);
    }

    public static function pauseSeconds(HttpResponse $response, int $failures, int $now): int
    {
        $backoff = (int) min(self::LONGEST_BACKOFF_SECONDS, self::FIRST_PAUSE_SECONDS * self::PAUSE_GROWTH ** max(0, $failures - 1));
        $retryAfter = trim($response->header('retry-after'));
        if ($retryAfter !== '') {
            $at = ctype_digit($retryAfter) ? $now + (int) $retryAfter : strtotime($retryAfter, $now);
            if ($at !== false && $at > $now) {
                return (int) min(self::LONGEST_REQUESTED_PAUSE_SECONDS, $at - $now);
            }
        }
        if (!self::isRateLimited($response)) {
            return $backoff;
        }
        $reset = (int) $response->header('x-ratelimit-reset');
        if ($response->header('x-ratelimit-remaining') === '0' && $reset > $now) {
            return min(self::LONGEST_REQUESTED_PAUSE_SECONDS, $reset - $now + 1);
        }
        return max(self::RATE_LIMIT_PAUSE_SECONDS, $backoff);
    }
}
