<?php

declare(strict_types=1);

namespace WP2Vercel\Deploy\Git;

use Closure;
use WP2Vercel\Http\HttpResponse;
use WP_Http;
use WP_HTTP_Proxy;

final class CurlPackUpload implements PackUpload
{
    private const CONNECT_TIMEOUT_SECONDS = 20;

    public function __construct(
        private readonly string $certificates = '',
        private readonly array $proxy = [],
        private readonly ?Closure $blocked = null,
        private readonly bool $verifyTls = true,
    ) {
    }

    public static function available(): bool
    {
        return function_exists('curl_init') && defined('CURLOPT_READFUNCTION');
    }

    public static function forWordPress(): self
    {
        $bundle = defined('ABSPATH') && defined('WPINC') ? ABSPATH . WPINC . '/certificates/ca-bundle.crt' : '';
        $tls = ['sslverify' => true, 'sslcertificates' => $bundle];
        if (function_exists('apply_filters')) {
            $tls = (array) apply_filters('http_request_args', $tls, ReceivePack::HOST);
            $tls['sslverify'] = apply_filters('https_ssl_verify', !empty($tls['sslverify']), ReceivePack::HOST);
        }
        $certificates = (string) ($tls['sslcertificates'] ?? '');
        return new self(
            $certificates !== '' && is_readable($certificates) ? $certificates : '',
            self::wordPressProxy(),
            class_exists(WP_Http::class) ? static fn(string $url): bool => (bool) (new WP_Http())->block_request($url) : null,
            (bool) $tls['sslverify']
        );
    }

    private static function wordPressProxy(): array
    {
        if (!class_exists(WP_HTTP_Proxy::class)) {
            return [];
        }
        $proxy = new WP_HTTP_Proxy();
        if (!$proxy->is_enabled() || !$proxy->send_through_proxy(ReceivePack::HOST)) {
            return [];
        }
        return [
            'host' => (string) $proxy->host(),
            'port' => (int) $proxy->port(),
            'credentials' => $proxy->use_authentication() ? (string) $proxy->authentication() : '',
        ];
    }

    public function streamsFromDisk(): bool
    {
        return true;
    }

    public function send(string $url, array $headers, string $commands, ?string $packFile, int $timeout): HttpResponse
    {
        if ($this->blocked !== null && ($this->blocked)($url)) {
            return new HttpResponse(0, '', [], 'WordPress blocks requests to ' . (string) parse_url($url, PHP_URL_HOST) . ' (WP_HTTP_BLOCK_EXTERNAL). Add github.com to WP_ACCESSIBLE_HOSTS.');
        }
        $body = new UploadBody($commands, $packFile);
        $received = [];
        $lines = ['Expect:'];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $curl = curl_init($url);
        $options = [
            CURLOPT_UPLOAD => true,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_INFILESIZE => $body->size(),
            CURLOPT_READFUNCTION => static fn($handle, $stream, int $length): string => $body->read($length),
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$received): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $received[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ];
        if ($this->certificates !== '') {
            $options[CURLOPT_CAINFO] = $this->certificates;
        }
        if (!$this->verifyTls) {
            $options[CURLOPT_SSL_VERIFYPEER] = false;
            $options[CURLOPT_SSL_VERIFYHOST] = 0;
        }
        if (($this->proxy['host'] ?? '') !== '') {
            $options[CURLOPT_PROXYTYPE] = CURLPROXY_HTTP;
            $options[CURLOPT_PROXY] = $this->proxy['host'];
            $options[CURLOPT_PROXYPORT] = (int) ($this->proxy['port'] ?? 0);
            if (($this->proxy['credentials'] ?? '') !== '') {
                $options[CURLOPT_PROXYAUTH] = CURLAUTH_ANY;
                $options[CURLOPT_PROXYUSERPWD] = $this->proxy['credentials'];
            }
        }
        curl_setopt_array($curl, $options);
        try {
            $answer = curl_exec($curl);
            if ($answer === false) {
                return new HttpResponse(0, '', [], sprintf('cURL error %d: %s', curl_errno($curl), curl_error($curl)));
            }
            return new HttpResponse((int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (string) $answer, $received);
        } finally {
            $body->close();
        }
    }
}
