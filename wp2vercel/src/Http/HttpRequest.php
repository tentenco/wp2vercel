<?php

declare(strict_types=1);

namespace WP2Vercel\Http;

final class HttpRequest
{
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $headers = [],
        public readonly ?string $body = null,
        public readonly int $timeout = 30,
        public readonly ?string $bodyFile = null,
    ) {
    }

    public static function uploadingFile(string $method, string $url, array $headers, string $file, int $timeout): self
    {
        return new self($method, $url, $headers, null, $timeout, $file);
    }

    public function sendWith(HttpClient $client): HttpResponse
    {
        $body = $this->body;
        if ($this->bodyFile !== null) {
            $body = is_readable($this->bodyFile) ? file_get_contents($this->bodyFile) : false;
            if ($body === false) {
                return new HttpResponse(0, '', [], 'Could not read ' . $this->bodyFile);
            }
        }
        return $client->request($this->method, $this->url, $this->headers, $body, $this->timeout);
    }
}
