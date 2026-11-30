<?php

declare(strict_types=1);

namespace WP2Vercel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP2Vercel\Http\HttpRequest;
use WP2Vercel\Http\HttpResponse;
use WP2Vercel\Http\WordPressParallelHttpClient;
use WP2Vercel\Tests\Support\FakeHttpClient;
use WP2Vercel\Tests\Support\TemporarySite;

final class WordPressParallelHttpClientTest extends TestCase
{
    private static mixed $server = null;
    private static string $base = '';

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('curl_multi_init')) {
            self::markTestSkipped('The curl extension is not available.');
        }
        $port = self::freePort();
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, dirname(__DIR__) . '/Support/http-echo-router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        self::$base = 'http://127.0.0.1:' . $port;
        for ($try = 0; $try < 100; $try++) {
            $socket = @fsockopen('127.0.0.1', $port, $code, $message, 0.1);
            if ($socket !== false) {
                fclose($socket);
                return;
            }
            usleep(50000);
        }
        self::fail('The test server did not start.');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wp2vercel_test_filters']);
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        return (int) substr($name, strrpos($name, ':') + 1);
    }

    public function testSendsTheRequestsTogetherAndStreamsFileBodies(): void
    {
        $content = random_bytes(300000);
        $site = new TemporarySite(['big.bin' => $content]);
        $single = new FakeHttpClient();
        $client = new WordPressParallelHttpClient($single);

        $responses = $client->requestAll([
            'file' => HttpRequest::uploadingFile('POST', self::$base . '/v2/files', [
                'Content-Type' => 'application/octet-stream',
                'Content-Length' => (string) strlen($content),
                'x-vercel-digest' => sha1($content),
            ], $site->path('big.bin'), 10),
            'busy' => new HttpRequest('GET', self::$base . '/?status=503&retry=7'),
            'text' => new HttpRequest('PUT', self::$base . '/', [], 'hello', 10),
            'closed' => new HttpRequest('GET', 'http://127.0.0.1:' . self::freePort() . '/', [], null, 5),
            'unreadable' => HttpRequest::uploadingFile('POST', self::$base . '/', [], $site->path('missing.bin'), 5),
        ]);

        self::assertSame(['file', 'busy', 'text', 'closed', 'unreadable'], array_keys($responses));
        $file = $responses['file']->json();
        self::assertSame(200, $responses['file']->status);
        self::assertSame(['method' => 'POST', 'length' => 300000, 'sha1' => sha1($content), 'digest' => sha1($content), 'agent' => 'WP2Vercel/test'], $file);
        self::assertSame(503, $responses['busy']->status);
        self::assertSame('7', $responses['busy']->header('retry-after'));
        self::assertSame('one, two', $responses['busy']->header('x-echo'));
        self::assertSame(['PUT', 5], [$responses['text']->json()['method'], $responses['text']->json()['length']]);
        self::assertSame(0, $responses['closed']->status);
        self::assertMatchesRegularExpression('~^cURL error 7: ~', $responses['closed']->error);
        self::assertSame(0, $responses['unreadable']->status);
        self::assertStringStartsWith('Could not read ', $responses['unreadable']->error);
        self::assertSame([], $single->requests);

        $again = $client->requestAll(['file' => new HttpRequest('POST', self::$base . '/v2/files', [], 'second round', 10)]);
        self::assertSame(12, $again['file']->json()['length']);
    }

    public function testRequestsGoThroughWordPressOneByOneWhenSomethingInterceptsThem(): void
    {
        $GLOBALS['wp2vercel_test_filters'] = ['pre_http_request' => true];
        $site = new TemporarySite(['page.html' => 'page']);
        $single = new FakeHttpClient();
        $single->on('POST', '~/v2/files$~', static fn(): HttpResponse => FakeHttpClient::json(200, ['ok' => true]));

        $responses = (new WordPressParallelHttpClient($single))->requestAll([
            'a' => HttpRequest::uploadingFile('POST', 'https://api.vercel.com/v2/files', ['x-vercel-digest' => sha1('page')], $site->path('page.html'), 60),
            'b' => new HttpRequest('POST', 'https://api.vercel.com/v2/files', [], 'body', 60),
        ]);

        self::assertSame([200, 200], [$responses['a']->status, $responses['b']->status]);
        self::assertSame(['page', 'body'], array_column($single->requests, 'body'));
    }
}
