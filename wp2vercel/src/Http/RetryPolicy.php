<?php

declare(strict_types=1);

namespace WP2Vercel\Http;

final class RetryPolicy
{
    private const CONNECTION_ERRORS = [6, 7, 16, 18, 28, 35, 52, 55, 56, 92];
    private const TRANSPORT_FAILURE = '~timed out|timeout|connect|reset|refused|empty reply~i';

    public function __construct(
        public readonly int $attempts = 6,
        private readonly int $firstDelaySeconds = 2,
        private readonly float $growth = 2.0,
        private readonly int $longestDelaySeconds = 60,
        private readonly int $longestServerDelaySeconds = 300,
        private readonly array $rateLimitCodes = [],
    ) {
    }

    public function shouldRetry(HttpResponse $response): bool
    {
        if ($response->status === 0) {
            return self::isConnectionError($response->error);
        }
        return $response->status === 408
            || $response->status === 429
            || $response->status >= 500
            || $this->hasRateLimitCode($response);
    }

    public function exhausted(int $failures): bool
    {
        return $failures >= $this->attempts;
    }

    public function delaySeconds(HttpResponse $response, int $failures, int $now): int
    {
        $asked = $this->askedSeconds($response, $now);
        if ($asked !== null) {
            return max(1, min($asked, $this->longestServerDelaySeconds));
        }
        $backoff = $this->firstDelaySeconds * $this->growth ** max(0, $failures - 1);
        return max(1, (int) ceil(min($backoff, $this->longestDelaySeconds)));
    }

    private function askedSeconds(HttpResponse $response, int $now): ?int
    {
        $retryAfter = trim($response->header('retry-after'));
        if ($retryAfter !== '') {
            if (ctype_digit($retryAfter)) {
                return (int) $retryAfter;
            }
            $at = strtotime($retryAfter);
            if ($at !== false) {
                return max(0, $at - $now);
            }
        }
        $reset = (int) $response->header('x-ratelimit-reset');
        if ($reset > $now && $this->isRateLimited($response)) {
            return $reset - $now + 1;
        }
        return null;
    }

    private function isRateLimited(HttpResponse $response): bool
    {
        return $response->status === 429
            || $response->header('x-ratelimit-remaining') === '0'
            || $this->hasRateLimitCode($response);
    }

    private function hasRateLimitCode(HttpResponse $response): bool
    {
        if ($this->rateLimitCodes === []) {
            return false;
        }
        $code = $response->json()['error']['code'] ?? null;
        return is_string($code) && in_array($code, $this->rateLimitCodes, true);
    }

    private static function isConnectionError(string $error): bool
    {
        if (preg_match('~cURL error (\d+)~i', $error, $match)) {
            return in_array((int) $match[1], self::CONNECTION_ERRORS, true);
        }
        return (bool) preg_match(self::TRANSPORT_FAILURE, $error);
    }
}
