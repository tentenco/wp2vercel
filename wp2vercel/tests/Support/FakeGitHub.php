<?php

declare(strict_types=1);

namespace WP2Vercel\Tests\Support;

use RuntimeException;
use WP2Vercel\Http\HttpClient;
use WP2Vercel\Http\HttpResponse;

final class FakeGitHub implements HttpClient
{
    public const ZERO = '0000000000000000000000000000000000000000';

    private const TYPES = [1 => 'commit', 2 => 'tree', 3 => 'blob', 4 => 'tag'];

    public array $refs = [];
    public array $objects = [];
    public array $requests = [];
    public array $pushes = [];
    public array $user = ['id' => 42, 'login' => 'octocat', 'name' => 'The Octocat'];
    public int $listingLimit = 100000;
    public array $capabilities = ['report-status', 'report-status-v2', 'delete-refs', 'side-band-64k', 'ofs-delta', 'atomic', 'object-format=sha1', 'quiet', 'agent=github/fake', 'push-options'];
    public array $remoteMessages = [];
    public ?string $declineWith = null;
    private array $interceptors = [];

    public function __construct(public readonly string $repository = 'owner/repo', public readonly string $token = 'ghp_fake_secret_value')
    {
    }

    public function intercept(string $method, string $pattern, callable $answer): void
    {
        $this->interceptors[] = [$method, $pattern, $answer];
    }

    public function stopIntercepting(): void
    {
        $this->interceptors = [];
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30): HttpResponse
    {
        $request = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body, 'timeout' => $timeout];
        $this->requests[] = $request;
        foreach ($this->interceptors as [$interceptedMethod, $pattern, $answer]) {
            if ($interceptedMethod === $method && preg_match($pattern, $url) === 1) {
                $response = $answer($request, $this);
                if ($response instanceof HttpResponse) {
                    return $response;
                }
            }
        }
        return $this->handle($request);
    }

    public function handle(array $request): HttpResponse
    {
        $api = 'https://api.github.com/repos/' . $this->repository;
        $git = 'https://github.com/' . $this->repository . '.git';
        [$method, $url] = [$request['method'], $request['url']];

        if (str_starts_with($url, 'https://github.com/')) {
            if (($request['headers']['Authorization'] ?? '') !== 'Basic ' . base64_encode('x-access-token:' . $this->token)) {
                return new HttpResponse(401, 'Invalid username or token. Password authentication is not supported for Git operations.');
            }
            if ($method === 'GET' && $url === $git . '/info/refs?service=git-receive-pack') {
                return $this->advertise();
            }
            if ($method === 'POST' && $url === $git . '/git-receive-pack') {
                return $this->receive((string) $request['body']);
            }
            return new HttpResponse(404, 'Repository not found.');
        }

        if (($request['headers']['Authorization'] ?? '') !== 'Bearer ' . $this->token) {
            return self::json(401, ['message' => 'Bad credentials']);
        }
        if ($method === 'GET' && $url === 'https://api.github.com/user') {
            return self::json(200, $this->user);
        }
        if ($method === 'GET' && $url === $api) {
            return self::json(200, ['permissions' => ['push' => true], 'default_branch' => 'main']);
        }
        if ($method === 'GET' && preg_match('~^' . preg_quote($api, '~') . '/git/commits/([0-9a-f]{40})$~', $url, $match) === 1) {
            $object = $this->objects[$match[1]] ?? null;
            if ($object === null || $object['type'] !== 'commit') {
                return self::json(404, ['message' => 'Not Found']);
            }
            $commit = self::parseCommit($object['content']);
            $committed = preg_match('~ (\d+) [+-]\d{4}$~', $commit['committer'], $time) === 1 ? (int) $time[1] : 0;
            return self::json(200, ['sha' => $match[1], 'tree' => ['sha' => $commit['tree']], 'committer' => ['date' => gmdate('Y-m-d\TH:i:s\Z', $committed)]]);
        }
        if ($method === 'GET' && preg_match('~^' . preg_quote($api, '~') . '/compare/([0-9a-f]{40})\.\.\.([0-9a-f]{40})$~', $url, $match) === 1) {
            return self::json(200, ['status' => $this->descends($match[2], $match[1]) ? ($match[1] === $match[2] ? 'identical' : 'ahead') : 'diverged']);
        }
        if ($method === 'GET' && preg_match('~^' . preg_quote($api, '~') . '/git/trees/([0-9a-f]{40})(\?recursive=1)?$~', $url, $match) === 1) {
            $object = $this->objects[$match[1]] ?? null;
            if ($object === null || $object['type'] !== 'tree') {
                return self::json(404, ['message' => 'Not Found']);
            }
            $entries = [];
            $this->listTree($match[1], '', isset($match[2]), $entries);
            return self::json(200, [
                'sha' => $match[1],
                'tree' => array_slice($entries, 0, $this->listingLimit),
                'truncated' => count($entries) > $this->listingLimit,
            ]);
        }
        return self::json(404, ['message' => 'Not Found']);
    }

    public function commit(string $ref, array $files, array $modes = [], int $time = 1700000000): string
    {
        $tree = $this->storeTree($files, $modes, '');
        $parent = $this->refs[$ref] ?? '';
        $person = 'Someone <someone@example.com> ' . $time . ' +0000';
        $content = 'tree ' . $tree . "\n" . ($parent === '' ? '' : 'parent ' . $parent . "\n")
            . 'author ' . $person . "\ncommitter " . $person . "\n\nseed\n";
        $id = $this->store('commit', $content);
        $this->refs[$ref] = $id;
        return $id;
    }

    public function files(string $ref): array
    {
        $files = [];
        foreach ($this->entries($ref) as $path => [, $id]) {
            $files[$path] = $this->objects[$id]['content'];
        }
        return $files;
    }

    public function entries(string $ref): array
    {
        $entries = [];
        $this->collect(self::parseCommit($this->objects[$this->refs[$ref]]['content'])['tree'], '', $entries);
        ksort($entries, SORT_STRING);
        return $entries;
    }

    public function commitOf(string $ref): array
    {
        return self::parseCommit($this->objects[$this->refs[$ref]]['content']);
    }

    public function blobsReceived(): array
    {
        $ids = [];
        foreach ($this->pushes as $push) {
            foreach ($push['objects'] as $id => $type) {
                if ($type === 'blob') {
                    $ids[] = (string) $id;
                }
            }
        }
        return $ids;
    }

    public static function blobId(string $content): string
    {
        return sha1('blob ' . strlen($content) . "\0" . $content);
    }

    public static function json(int $status, array $data, array $headers = []): HttpResponse
    {
        return new HttpResponse($status, (string) json_encode($data), $headers);
    }

    public static function pkt(string $payload): string
    {
        return sprintf('%04x', strlen($payload) + 4) . $payload;
    }

    public static function readPack(string $pack): array
    {
        if (strlen($pack) < 32 || substr($pack, 0, 4) !== 'PACK') {
            throw new RuntimeException('not a pack');
        }
        $version = unpack('N', substr($pack, 4, 4))[1];
        $count = unpack('N', substr($pack, 8, 4))[1];
        if ($version !== 2) {
            throw new RuntimeException('unsupported pack version ' . $version);
        }
        if (sha1(substr($pack, 0, -20), true) !== substr($pack, -20)) {
            throw new RuntimeException('pack checksum mismatch');
        }
        $end = strlen($pack) - 20;
        $offset = 12;
        $objects = [];
        for ($index = 0; $index < $count; $index++) {
            $byte = ord($pack[$offset++]);
            $type = self::TYPES[($byte >> 4) & 7] ?? throw new RuntimeException('unknown object type');
            $size = $byte & 0x0f;
            $shift = 4;
            while ($byte & 0x80) {
                $byte = ord($pack[$offset++]);
                $size |= ($byte & 0x7f) << $shift;
                $shift += 7;
            }
            $inflater = inflate_init(ZLIB_ENCODING_DEFLATE);
            $content = inflate_add($inflater, substr($pack, $offset, $end - $offset), ZLIB_SYNC_FLUSH);
            if (inflate_get_status($inflater) !== ZLIB_STREAM_END) {
                throw new RuntimeException('object ' . $index . ' is not a complete zlib stream');
            }
            $offset += inflate_get_read_len($inflater);
            if (strlen($content) !== $size) {
                throw new RuntimeException('object ' . $index . ' has the wrong size');
            }
            $objects[sha1($type . ' ' . $size . "\0" . $content)] = ['type' => $type, 'content' => $content];
        }
        if ($offset !== $end) {
            throw new RuntimeException('pack has bytes after its last object');
        }
        return $objects;
    }

    public static function parseTree(string $content): array
    {
        $entries = [];
        $offset = 0;
        while ($offset < strlen($content)) {
            $space = strpos($content, ' ', $offset);
            $nul = strpos($content, "\0", $space);
            $entries[] = [substr($content, $offset, $space - $offset), substr($content, $space + 1, $nul - $space - 1), bin2hex(substr($content, $nul + 1, 20))];
            $offset = $nul + 21;
        }
        return $entries;
    }

    public static function parseCommit(string $content): array
    {
        [$head, $message] = explode("\n\n", $content, 2);
        $commit = ['tree' => '', 'parents' => [], 'author' => '', 'committer' => '', 'message' => rtrim($message, "\n")];
        foreach (explode("\n", $head) as $line) {
            [$key, $value] = explode(' ', $line, 2);
            if ($key === 'parent') {
                $commit['parents'][] = $value;
            } else {
                $commit[$key] = $value;
            }
        }
        return $commit;
    }

    private function advertise(): HttpResponse
    {
        $capabilities = implode(' ', $this->capabilities);
        $lines = $this->refs === [] ? [self::ZERO . " capabilities^{}\0" . $capabilities . "\n"] : [];
        foreach ($this->refs as $ref => $id) {
            $lines[] = $id . ' ' . $ref . ($lines === [] ? "\0" . $capabilities : '') . "\n";
        }
        $body = self::pkt("# service=git-receive-pack\n") . '0000';
        foreach ($lines as $line) {
            $body .= self::pkt($line);
        }
        return new HttpResponse(200, $body . '0000', ['content-type' => 'application/x-git-receive-pack-advertisement']);
    }

    private function receive(string $body): HttpResponse
    {
        $offset = 0;
        $commands = [];
        $requested = [];
        while (($length = hexdec(substr($body, $offset, 4))) !== 0) {
            $line = substr($body, $offset + 4, $length - 4);
            $offset += $length;
            if (str_contains($line, "\0")) {
                [$line, $capabilities] = explode("\0", $line, 2);
                $requested = preg_split('~\s+~', trim($capabilities), -1, PREG_SPLIT_NO_EMPTY);
            }
            [$old, $new, $ref] = explode(' ', rtrim($line, "\n"));
            $commands[] = ['old' => $old, 'new' => $new, 'ref' => $ref];
        }
        $pack = substr($body, $offset + 4);

        $received = [];
        $unpack = 'ok';
        if ($pack !== '') {
            try {
                $received = self::readPack($pack);
            } catch (RuntimeException $error) {
                $unpack = $error->getMessage();
            }
        }
        $store = $this->objects + $received;
        $results = [];
        foreach ($commands as $command) {
            $current = $this->refs[$command['ref']] ?? self::ZERO;
            $results[$command['ref']] = match (true) {
                $unpack !== 'ok' => 'unpacker error',
                $this->declineWith !== null => $this->declineWith,
                $current !== $command['old'] => 'stale info',
                $command['new'] !== self::ZERO && self::missing($store, $command['new']) => 'missing necessary objects',
                default => '',
            };
        }
        if (in_array('atomic', $requested, true) && array_filter($results) !== []) {
            foreach ($results as $ref => $reason) {
                $results[$ref] = $reason === '' ? 'atomic push failure' : $reason;
            }
        }
        $applied = false;
        foreach ($commands as $command) {
            if ($results[$command['ref']] !== '') {
                continue;
            }
            if ($command['new'] === self::ZERO) {
                unset($this->refs[$command['ref']]);
            } else {
                $this->refs[$command['ref']] = $command['new'];
            }
            $applied = true;
        }
        if ($applied) {
            $this->objects = $store;
        }
        $this->pushes[] = [
            'commands' => $commands,
            'capabilities' => $requested,
            'objects' => array_map(static fn(array $object): string => $object['type'], $received),
            'bytes' => strlen($pack),
        ];

        $report = self::pkt('unpack ' . $unpack . "\n");
        foreach ($results as $ref => $reason) {
            $report .= self::pkt(($reason === '' ? 'ok ' . $ref : 'ng ' . $ref . ' ' . $reason) . "\n");
        }
        $report .= '0000';
        if (!in_array('side-band-64k', $requested, true)) {
            return new HttpResponse(200, $report);
        }
        $answer = '';
        foreach ($this->remoteMessages as $message) {
            $answer .= self::pkt("\x02" . $message . "\n");
        }
        foreach (str_split($report, 7) as $chunk) {
            $answer .= self::pkt("\x01" . $chunk);
        }
        return new HttpResponse(200, $answer . '0000');
    }

    private function descends(string $head, string $ancestor): bool
    {
        $queue = [$head];
        $seen = [];
        while ($queue !== []) {
            $id = array_shift($queue);
            if ($id === $ancestor) {
                return true;
            }
            if (isset($seen[$id]) || ($this->objects[$id]['type'] ?? '') !== 'commit') {
                continue;
            }
            $seen[$id] = true;
            array_push($queue, ...self::parseCommit($this->objects[$id]['content'])['parents']);
        }
        return false;
    }

    private static function missing(array $store, string $tip): bool
    {
        $queue = [$tip];
        $seen = [];
        while ($queue !== []) {
            $id = array_pop($queue);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $object = $store[$id] ?? null;
            if ($object === null) {
                return true;
            }
            if ($object['type'] === 'commit') {
                $commit = self::parseCommit($object['content']);
                array_push($queue, $commit['tree'], ...$commit['parents']);
            } elseif ($object['type'] === 'tree') {
                foreach (self::parseTree($object['content']) as [$mode, , $child]) {
                    if ($mode !== '160000') {
                        $queue[] = $child;
                    }
                }
            }
        }
        return false;
    }

    private function listTree(string $id, string $prefix, bool $recursive, array &$entries): void
    {
        foreach (self::parseTree($this->objects[$id]['content']) as [$mode, $name, $child]) {
            $type = $mode === '40000' ? 'tree' : ($mode === '160000' ? 'commit' : 'blob');
            $entries[] = ['path' => $prefix . $name, 'mode' => $type === 'tree' ? '040000' : $mode, 'type' => $type, 'sha' => $child];
            if ($recursive && $type === 'tree') {
                $this->listTree($child, $prefix . $name . '/', true, $entries);
            }
        }
    }

    private function collect(string $tree, string $prefix, array &$entries): void
    {
        foreach (self::parseTree($this->objects[$tree]['content']) as [$mode, $name, $id]) {
            if ($mode === '40000') {
                $this->collect($id, $prefix . $name . '/', $entries);
            } else {
                $entries[$prefix . $name] = [$mode, $id];
            }
        }
    }

    private function storeTree(array $files, array $modes, string $prefix): string
    {
        $entries = [];
        $folders = [];
        foreach ($files as $path => $content) {
            $path = (string) $path;
            $slash = strpos($path, '/');
            if ($slash === false) {
                $entries[] = [$modes[$prefix . $path] ?? '100644', $path, $this->store('blob', $content)];
            } else {
                $folders[substr($path, 0, $slash)][substr($path, $slash + 1)] = $content;
            }
        }
        foreach ($folders as $name => $children) {
            $entries[] = ['40000', (string) $name, $this->storeTree($children, $modes, $prefix . $name . '/')];
        }
        usort($entries, [self::class, 'baseNameCompare']);
        $content = '';
        foreach ($entries as [$mode, $name, $id]) {
            $content .= $mode . ' ' . $name . "\0" . hex2bin($id);
        }
        return $this->store('tree', $content);
    }

    private static function baseNameCompare(array $a, array $b): int
    {
        $length = min(strlen($a[1]), strlen($b[1]));
        $compared = strncmp($a[1], $b[1], $length);
        if ($compared !== 0) {
            return $compared;
        }
        $next = static fn(array $entry): int => strlen($entry[1]) > $length ? ord($entry[1][$length]) : ($entry[0] === '40000' ? ord('/') : 0);
        return $next($a) <=> $next($b);
    }

    private function store(string $type, string $content): string
    {
        $id = sha1($type . ' ' . strlen($content) . "\0" . $content);
        $this->objects[$id] = ['type' => $type, 'content' => $content];
        return $id;
    }
}
