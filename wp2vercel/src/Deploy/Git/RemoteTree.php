<?php

declare(strict_types=1);

namespace WP2Vercel\Deploy\Git;

use Closure;

final class RemoteTree
{
    private array $children = [];
    private array $blobs = [];
    private array $files = [];

    private function __construct(private readonly string $root, private readonly Closure $list, private readonly bool $complete)
    {
    }

    public static function read(string $root, Closure $list): self
    {
        $listing = $list($root, true);
        $tree = new self($root, $list, empty($listing['truncated']));
        if ($tree->complete) {
            $tree->children[''] = [];
            foreach ((array) ($listing['tree'] ?? []) as $node) {
                $entry = self::entry((array) $node, '');
                $tree->children[self::parentOf($entry['path'])][] = $entry;
                if ($entry['type'] === 'tree') {
                    $tree->children[$entry['path']] ??= [];
                } elseif ($entry['type'] === 'blob') {
                    $tree->blobs[$entry['id']] = true;
                    $tree->files[$entry['path']] = $entry['id'];
                }
            }
        }
        return $tree;
    }

    public function complete(): bool
    {
        return $this->complete;
    }

    public function blobs(): array
    {
        return $this->blobs;
    }

    public function files(): array
    {
        return $this->files;
    }

    public function kept(string $directory, Closure $isProtected): array
    {
        $kept = [];
        $current = '';
        foreach ($directory === '' ? [] : explode('/', $directory) as $name) {
            $next = null;
            foreach ($this->children($current) as $entry) {
                if ($entry['name'] === $name) {
                    $next = $entry['type'] === 'tree' ? $entry : null;
                    continue;
                }
                $kept[] = [$entry['path'], $entry['mode'], $entry['id']];
            }
            if ($next === null) {
                return $kept;
            }
            $current = $next['path'];
        }
        foreach ($this->children($current) as $entry) {
            if ($isProtected($entry['name'] . ($entry['type'] === 'tree' ? '/' : ''))) {
                array_push($kept, ...$this->leaves($entry));
            }
        }
        return $kept;
    }

    private function leaves(array $entry): array
    {
        if ($entry['type'] !== 'tree') {
            return [[$entry['path'], $entry['mode'], $entry['id']]];
        }
        $leaves = [];
        foreach ($this->children($entry['path']) as $child) {
            array_push($leaves, ...$this->leaves($child));
        }
        return $leaves;
    }

    private function children(string $directory): array
    {
        if (!array_key_exists($directory, $this->children)) {
            $this->children[$directory] = $this->complete ? [] : $this->fetch($directory);
        }
        return $this->children[$directory];
    }

    private function fetch(string $directory): array
    {
        $id = $this->root;
        if ($directory !== '') {
            $id = '';
            $name = substr($directory, strrpos('/' . $directory, '/'));
            foreach ($this->children(self::parentOf($directory)) as $entry) {
                if ($entry['name'] === $name && $entry['type'] === 'tree') {
                    $id = $entry['id'];
                }
            }
            if ($id === '') {
                return [];
            }
        }
        $entries = [];
        foreach ((array) (($this->list)($id, false)['tree'] ?? []) as $node) {
            $entries[] = self::entry((array) $node, $directory);
        }
        return $entries;
    }

    private static function entry(array $node, string $directory): array
    {
        $path = ($directory === '' ? '' : $directory . '/') . (string) ($node['path'] ?? '');
        return [
            'path' => $path,
            'name' => substr($path, strrpos('/' . $path, '/')),
            'mode' => (string) ($node['mode'] ?? TreeBuilder::FILE_MODE),
            'type' => (string) ($node['type'] ?? 'blob'),
            'id' => (string) ($node['sha'] ?? ''),
        ];
    }

    private static function parentOf(string $path): string
    {
        $slash = strrpos($path, '/');
        return $slash === false ? '' : substr($path, 0, $slash);
    }
}
