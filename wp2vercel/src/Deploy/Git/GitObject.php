<?php

declare(strict_types=1);

namespace WP2Vercel\Deploy\Git;

final class GitObject
{
    public const ZERO_ID = '0000000000000000000000000000000000000000';

    public static function id(string $type, string $content): string
    {
        return sha1($type . ' ' . strlen($content) . "\0" . $content);
    }

    public static function commit(string $tree, array $parents, string $person, int $time, string $message): string
    {
        $signature = $person . ' ' . $time . ' +0000';
        $lines = ['tree ' . $tree];
        foreach ($parents as $parent) {
            $lines[] = 'parent ' . $parent;
        }
        $lines[] = 'author ' . $signature;
        $lines[] = 'committer ' . $signature;
        return implode("\n", $lines) . "\n\n" . rtrim($message, "\n") . "\n";
    }

    public static function person(string $name, string $email): string
    {
        $clean = static fn(string $value): string => trim(str_replace(['<', '>', "\n", "\r", "\0"], '', $value));
        $name = $clean($name);
        return ($name === '' ? 'WP2Vercel' : $name) . ' <' . $clean($email) . '>';
    }
}
