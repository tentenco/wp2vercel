<?php

declare(strict_types=1);

namespace WP2Vercel\Deploy\Git;

use WP2Vercel\Deploy\DeployFailed;

final class UploadBody
{
    private int $offset = 0;
    private $file = null;

    public function __construct(private readonly string $head, private readonly ?string $path)
    {
    }

    public function size(): int
    {
        return strlen($this->head) + ($this->path === null ? 0 : (int) filesize($this->path));
    }

    public function read(int $length): string
    {
        if ($this->offset < strlen($this->head)) {
            $chunk = substr($this->head, $this->offset, $length);
            $this->offset += strlen($chunk);
            return $chunk;
        }
        if ($this->path === null) {
            return '';
        }
        if ($this->file === null) {
            $file = @fopen($this->path, 'rb');
            if ($file === false) {
                throw new DeployFailed(sprintf(__('Could not read the upload file %s.', 'wp2vercel'), $this->path));
            }
            $this->file = $file;
        }
        $chunk = fread($this->file, $length);
        return $chunk === false ? '' : $chunk;
    }

    public function close(): void
    {
        if (is_resource($this->file)) {
            fclose($this->file);
        }
        $this->file = null;
    }
}
