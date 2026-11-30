<?php

declare(strict_types=1);

namespace WP2Vercel\Deploy\Git;

use WP2Vercel\Http\HttpClient;
use WP2Vercel\Http\HttpResponse;

final class ReceivePack
{
    public const HOST = 'https://github.com';

    private const DISCOVERY_TIMEOUT_SECONDS = 30;
    private const USER = 'x-access-token';

    public function __construct(
        private readonly HttpClient $http,
        private readonly PackUpload $upload,
        private readonly string $repository,
        private readonly string $token,
    ) {
    }

    public function discover(): HttpResponse
    {
        return $this->http->request(
            'GET',
            $this->url('/info/refs?service=git-receive-pack'),
            $this->headers() + ['Accept' => 'application/x-git-receive-pack-advertisement'],
            null,
            self::DISCOVERY_TIMEOUT_SECONDS
        );
    }

    public function push(array $updates, array $capabilities, ?string $packFile, int $timeout): HttpResponse
    {
        return $this->upload->send(
            $this->url('/git-receive-pack'),
            $this->headers() + [
                'Content-Type' => 'application/x-git-receive-pack-request',
                'Accept' => 'application/x-git-receive-pack-result',
            ],
            self::commands($updates, $capabilities),
            $packFile,
            $timeout
        );
    }

    public function streamsFromDisk(): bool
    {
        return $this->upload->streamsFromDisk();
    }

    public static function update(string $ref, string $old, string $new): array
    {
        return ['ref' => $ref, 'old' => $old === '' ? GitObject::ZERO_ID : $old, 'new' => $new === '' ? GitObject::ZERO_ID : $new];
    }

    public static function commands(array $updates, array $capabilities): string
    {
        $commands = '';
        foreach (array_values($updates) as $index => $update) {
            $line = $update['old'] . ' ' . $update['new'] . ' ' . $update['ref'];
            if ($index === 0) {
                $line .= "\0" . implode('', array_map(static fn(string $capability): string => ' ' . $capability, $capabilities));
            }
            $commands .= PktLine::encode($line);
        }
        return $commands . PktLine::FLUSH;
    }

    private function url(string $path): string
    {
        return self::HOST . '/' . $this->repository . '.git' . $path;
    }

    private function headers(): array
    {
        return [
            'Authorization' => 'Basic ' . base64_encode(self::USER . ':' . $this->token),
            'User-Agent' => 'WP2Vercel/' . (defined('WP2VERCEL_VERSION') ? WP2VERCEL_VERSION : 'dev'),
        ];
    }
}
