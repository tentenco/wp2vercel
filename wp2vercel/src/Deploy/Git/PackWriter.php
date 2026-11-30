<?php

declare(strict_types=1);

namespace WP2Vercel\Deploy\Git;

use DeflateContext;
use HashContext;
use LogicException;
use WP2Vercel\Deploy\DeployFailed;

final class PackWriter
{
    private const SIGNATURE = 'PACK';
    private const VERSION = 2;
    private const READ_BYTES = 1048576;
    private const COMPRESSION_LEVEL = 6;
    private const TYPES = ['commit' => 1, 'tree' => 2, 'blob' => 3];

    private $handle;
    private HashContext $checksum;
    private int $bytes = 0;
    private int $written = 0;

    public function __construct(private readonly string $path, private readonly int $objects)
    {
        $handle = @fopen($path, 'wb');
        if ($handle === false) {
            throw new DeployFailed(sprintf(__('Could not write the upload file %s. Check that this folder is writable and the disk is not full.', 'wp2vercel'), $path));
        }
        $this->handle = $handle;
        $this->checksum = hash_init('sha1');
        $this->write(self::SIGNATURE . pack('NN', self::VERSION, $objects));
    }

    public function addObject(string $type, string $content): void
    {
        $this->header($type, strlen($content));
        $this->write(deflate_add(self::deflater(), $content, ZLIB_FINISH));
        $this->written++;
    }

    public function addFile(string $file, int $size, string $id, string $label): void
    {
        $source = @fopen($file, 'rb');
        if ($source === false) {
            throw new DeployFailed(sprintf(__('Could not read %s.', 'wp2vercel'), $label));
        }
        $this->header('blob', $size);
        $deflater = self::deflater();
        $content = hash_init('sha1');
        hash_update($content, 'blob ' . $size . "\0");
        $read = 0;
        try {
            while (($chunk = fread($source, self::READ_BYTES)) !== false && $chunk !== '') {
                $read += strlen($chunk);
                hash_update($content, $chunk);
                $this->write(deflate_add($deflater, $chunk, ZLIB_NO_FLUSH));
            }
        } finally {
            fclose($source);
        }
        $this->write(deflate_add($deflater, '', ZLIB_FINISH));
        if ($read !== $size || hash_final($content) !== $id) {
            throw new DeployFailed(sprintf(__('%s changed while it was being published. Publish again.', 'wp2vercel'), $label));
        }
        $this->written++;
    }

    public function finish(): PackFile
    {
        if ($this->written !== $this->objects) {
            throw new LogicException(sprintf('The pack announced %d objects but holds %d.', $this->objects, $this->written));
        }
        $trailer = hash_final($this->checksum, true);
        if (fwrite($this->handle, $trailer) !== strlen($trailer)) {
            $this->abandon();
            throw new DeployFailed(sprintf(__('Could not write the upload file %s. Check that this folder is writable and the disk is not full.', 'wp2vercel'), $this->path));
        }
        fclose($this->handle);
        return new PackFile($this->path, $this->bytes + strlen($trailer), $this->objects, bin2hex($trailer));
    }

    public function abandon(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
        if (is_file($this->path)) {
            @unlink($this->path);
        }
    }

    private function header(string $type, int $size): void
    {
        $byte = (self::TYPES[$type] << 4) | ($size & 0x0f);
        $size >>= 4;
        $header = '';
        while ($size > 0) {
            $header .= chr($byte | 0x80);
            $byte = $size & 0x7f;
            $size >>= 7;
        }
        $this->write($header . chr($byte));
    }

    private function write(string $data): void
    {
        if ($data === '') {
            return;
        }
        if (fwrite($this->handle, $data) !== strlen($data)) {
            $this->abandon();
            throw new DeployFailed(sprintf(__('Could not write the upload file %s. Check that this folder is writable and the disk is not full.', 'wp2vercel'), $this->path));
        }
        hash_update($this->checksum, $data);
        $this->bytes += strlen($data);
    }

    private static function deflater(): DeflateContext
    {
        $deflater = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => self::COMPRESSION_LEVEL]);
        if ($deflater === false) {
            throw new DeployFailed(__('PHP could not start zlib compression.', 'wp2vercel'));
        }
        return $deflater;
    }
}
