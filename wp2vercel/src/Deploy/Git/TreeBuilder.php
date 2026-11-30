<?php

declare(strict_types=1);

namespace WP2Vercel\Deploy\Git;

final class TreeBuilder
{
    public const FILE_MODE = '100644';
    public const TREE_MODE = '40000';

    private array $root = [];
    private array $objects = [];

    public function add(string $path, string $mode, string $id): void
    {
        $names = explode('/', $path);
        $leaf = array_pop($names);
        $level = &$this->root;
        foreach ($names as $name) {
            if (!isset($level[$name]['children'])) {
                $level[$name] = ['children' => []];
            }
            $level = &$level[$name]['children'];
        }
        $level[$leaf] = ['mode' => ltrim($mode, '0'), 'id' => $id];
        unset($level);
    }

    public function write(): string
    {
        $this->objects = [];
        return $this->writeLevel($this->root);
    }

    public function objects(): array
    {
        return $this->objects;
    }

    public static function content(array $entries): string
    {
        usort($entries, static fn(array $a, array $b): int => strcmp(self::sortName($a), self::sortName($b)));
        $content = '';
        foreach ($entries as [$mode, $name, $id]) {
            $content .= $mode . ' ' . $name . "\0" . hex2bin($id);
        }
        return $content;
    }

    private function writeLevel(array $level): string
    {
        $entries = [];
        foreach ($level as $name => $node) {
            $entries[] = isset($node['children'])
                ? [self::TREE_MODE, (string) $name, $this->writeLevel($node['children'])]
                : [$node['mode'], (string) $name, $node['id']];
        }
        $content = self::content($entries);
        $id = GitObject::id('tree', $content);
        $this->objects[$id] = $content;
        return $id;
    }

    private static function sortName(array $entry): string
    {
        return $entry[0] === self::TREE_MODE ? $entry[1] . '/' : $entry[1];
    }
}
