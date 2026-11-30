<?php

declare(strict_types=1);

namespace WP2Vercel\Http;

use CurlHandle;

final class CurlTransfer
{
    private const CONNECT_TIMEOUT_SECONDS = 10;

    private array $headers = [];
    private mixed $file = null;

    private function __construct(public readonly CurlHandle $handle)
    {
    }

    public static function prepare(HttpRequest $request): self|HttpResponse
    {
        $userAgent = 'WP2Vercel/' . WP2VERCEL_VERSION;
        $arguments = apply_filters('http_request_args', [
            'method' => $request->method,
            'timeout' => $request->timeout,
            'redirection' => 0,
            'httpversion' => '1.1',
            'user-agent' => $userAgent,
            'reject_unsafe_urls' => false,
            'blocking' => true,
            'headers' => $request->headers + ['User-Agent' => $userAgent],
            'cookies' => [],
            'body' => $request->body,
            'compress' => false,
            'decompress' => true,
            'sslverify' => true,
            'sslcertificates' => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
            'stream' => false,
            'filename' => null,
            'limit_response_size' => null,
            'data_format' => 'body',
        ], $request->url);

        $timeout = max(1, (int) ($arguments['timeout'] ?? $request->timeout));
        $handle = curl_init();
        $transfer = new self($handle);
        $options = [
            CURLOPT_URL => $request->url,
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(self::CONNECT_TIMEOUT_SECONDS, $timeout),
            CURLOPT_HTTPHEADER => self::headerLines((array) ($arguments['headers'] ?? [])),
            CURLOPT_HEADERFUNCTION => static fn($curl, string $line): int => $transfer->collectHeader($line),
        ] + self::verification($arguments, $request->url);

        if ($request->bodyFile !== null) {
            $file = is_readable($request->bodyFile) ? fopen($request->bodyFile, 'rb') : false;
            if ($file === false) {
                return new HttpResponse(0, '', [], 'Could not read ' . $request->bodyFile);
            }
            $transfer->file = $file;
            $options[CURLOPT_UPLOAD] = true;
            $options[CURLOPT_INFILE] = $file;
            $options[CURLOPT_INFILESIZE] = (int) filesize($request->bodyFile);
        } elseif (is_string($arguments['body'] ?? null) && $arguments['body'] !== '') {
            $options[CURLOPT_POSTFIELDS] = $arguments['body'];
        }

        curl_setopt_array($handle, $options);
        do_action_ref_array('http_api_curl', [&$handle, $arguments, $request->url]);
        return $transfer;
    }

    public function finish(int $result): HttpResponse
    {
        $this->closeFile();
        if ($result !== CURLE_OK) {
            $reason = curl_error($this->handle);
            return new HttpResponse(0, '', [], sprintf('cURL error %d: %s', $result, $reason !== '' ? $reason : (string) curl_strerror($result)));
        }
        return new HttpResponse(
            (int) curl_getinfo($this->handle, CURLINFO_RESPONSE_CODE),
            (string) curl_multi_getcontent($this->handle),
            $this->headers
        );
    }

    public function abandon(string $reason): HttpResponse
    {
        $this->closeFile();
        return new HttpResponse(0, '', [], $reason);
    }

    private function collectHeader(string $line): int
    {
        if (str_starts_with($line, 'HTTP/')) {
            $this->headers = [];
            return strlen($line);
        }
        $colon = strpos($line, ':');
        if ($colon !== false) {
            $name = strtolower(trim(substr($line, 0, $colon)));
            $value = trim(substr($line, $colon + 1));
            $this->headers[$name] = isset($this->headers[$name]) ? $this->headers[$name] . ', ' . $value : $value;
        }
        return strlen($line);
    }

    private function closeFile(): void
    {
        if (is_resource($this->file)) {
            fclose($this->file);
        }
        $this->file = null;
    }

    private static function headerLines(array $headers): array
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $lines[] = 'Expect:';
        return $lines;
    }

    private static function verification(array $arguments, string $url): array
    {
        $verify = empty($arguments['sslverify']) ? false : (string) ($arguments['sslcertificates'] ?? '');
        $verify = apply_filters('https_ssl_verify', $verify, $url);
        if ($verify === false) {
            return [CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0];
        }
        $options = [CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2];
        if (is_string($verify) && $verify !== '' && is_file($verify)) {
            $options[CURLOPT_CAINFO] = $verify;
        }
        return $options;
    }
}
