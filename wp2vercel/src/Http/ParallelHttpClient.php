<?php

declare(strict_types=1);

namespace WP2Vercel\Http;

interface ParallelHttpClient extends HttpClient
{
    public function requestAll(array $requests): array;
}
