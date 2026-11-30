<?php

declare(strict_types=1);

namespace WP2Vercel\Deploy\Git;

use WP2Vercel\Http\HttpResponse;

interface PackUpload
{
    public function streamsFromDisk(): bool;

    public function send(string $url, array $headers, string $commands, ?string $packFile, int $timeout): HttpResponse;
}
