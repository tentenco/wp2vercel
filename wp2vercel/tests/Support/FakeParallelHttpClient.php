<?php

declare(strict_types=1);

namespace WP2Vercel\Tests\Support;

use WP2Vercel\Http\HttpRequest;
use WP2Vercel\Http\HttpResponse;
use WP2Vercel\Http\ParallelHttpClient;

final class FakeParallelHttpClient implements ParallelHttpClient
{
    public array $rounds = [];

    public function __construct(public readonly FakeHttpClient $inner = new FakeHttpClient())
    {
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30): HttpResponse
    {
        return $this->inner->request($method, $url, $headers, $body, $timeout);
    }

    public function requestAll(array $requests): array
    {
        $this->rounds[] = array_map(
            static fn(HttpRequest $request): int => $request->bodyFile === null ? strlen((string) $request->body) : (int) filesize($request->bodyFile),
            $requests
        );
        return array_map(fn(HttpRequest $request): HttpResponse => $request->sendWith($this->inner), $requests);
    }
}
