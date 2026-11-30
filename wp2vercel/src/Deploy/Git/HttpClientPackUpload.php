<?php

declare(strict_types=1);

namespace WP2Vercel\Deploy\Git;

use WP2Vercel\Http\HttpClient;
use WP2Vercel\Http\HttpResponse;

final class HttpClientPackUpload implements PackUpload
{
    private const CHUNK_BYTES = 1048576;

    public function __construct(private readonly HttpClient $http)
    {
    }

    public function streamsFromDisk(): bool
    {
        return false;
    }

    public function send(string $url, array $headers, string $commands, ?string $packFile, int $timeout): HttpResponse
    {
        $body = $commands;
        if ($packFile !== null) {
            $handle = @fopen($packFile, 'rb');
            if ($handle === false) {
                return new HttpResponse(0, '', [], 'Could not read the upload file ' . $packFile);
            }
            try {
                while (!feof($handle)) {
                    $chunk = fread($handle, self::CHUNK_BYTES);
                    if ($chunk === false) {
                        return new HttpResponse(0, '', [], 'Could not read the upload file ' . $packFile);
                    }
                    $body .= $chunk;
                }
            } finally {
                fclose($handle);
            }
        }
        return $this->http->request('POST', $url, $headers, $body, $timeout);
    }
}
