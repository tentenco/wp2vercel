<?php

declare(strict_types=1);

namespace WP2Vercel\Deploy\Git;

final class PackFile
{
    public function __construct(
        public readonly string $path,
        public readonly int $bytes,
        public readonly int $objects,
        public readonly string $checksum,
    ) {
    }

    public function discard(): void
    {
        if (is_file($this->path)) {
            @unlink($this->path);
        }
    }
}
