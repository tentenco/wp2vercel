<?php

declare(strict_types=1);

namespace WP2Vercel\Http;

use CurlMultiHandle;

final class WordPressParallelHttpClient implements ParallelHttpClient
{
    private const SELECT_SECONDS = 1.0;

    private ?CurlMultiHandle $multi = null;

    public function __construct(private readonly HttpClient $single = new WordPressHttpClient())
    {
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30): HttpResponse
    {
        return $this->single->request($method, $url, $headers, $body, $timeout);
    }

    public function requestAll(array $requests): array
    {
        if (!self::mayBypassWordPress()) {
            return array_map(fn(HttpRequest $request): HttpResponse => $request->sendWith($this->single), $requests);
        }

        $multi = $this->multi ??= curl_multi_init();
        $responses = [];
        $running = [];
        foreach ($requests as $key => $request) {
            $transfer = CurlTransfer::prepare($request);
            if ($transfer instanceof HttpResponse) {
                $responses[$key] = $transfer;
                continue;
            }
            $running[spl_object_id($transfer->handle)] = [$key, $transfer];
            curl_multi_add_handle($multi, $transfer->handle);
        }

        $status = CURLM_OK;
        while ($running !== []) {
            $status = curl_multi_exec($multi, $active);
            while (($done = curl_multi_info_read($multi)) !== false) {
                $id = spl_object_id($done['handle']);
                if (!isset($running[$id])) {
                    continue;
                }
                [$key, $transfer] = $running[$id];
                unset($running[$id]);
                curl_multi_remove_handle($multi, $done['handle']);
                $responses[$key] = $transfer->finish((int) $done['result']);
            }
            if ($status !== CURLM_OK) {
                break;
            }
            if ($running !== [] && curl_multi_select($multi, self::SELECT_SECONDS) === -1) {
                usleep(10000);
            }
        }
        foreach ($running as [$key, $transfer]) {
            curl_multi_remove_handle($multi, $transfer->handle);
            $responses[$key] = $transfer->abandon('cURL error: ' . (string) curl_multi_strerror($status));
        }

        $ordered = [];
        foreach (array_keys($requests) as $key) {
            $ordered[$key] = $responses[$key];
        }
        return $ordered;
    }

    private static function mayBypassWordPress(): bool
    {
        return function_exists('curl_multi_init')
            && !has_filter('pre_http_request')
            && !(defined('WP_HTTP_BLOCK_EXTERNAL') && WP_HTTP_BLOCK_EXTERNAL)
            && !defined('WP_PROXY_HOST');
    }
}
