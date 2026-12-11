<?php

declare(strict_types=1);

namespace WP2Vercel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP2Vercel\Build\Steps\DeployStep;
use WP2Vercel\Output\Manifest;

final class DeployPathTest extends TestCase
{
    private string $folder = '';

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/w2v-deploy-path-' . bin2hex(random_bytes(4));
        mkdir($this->folder . '/site/projects', 0777, true);
        file_put_contents($this->folder . '/site/projects/index.html', 'projects');
        file_put_contents($this->folder . '/site/index.html', 'home');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->folder));
    }

    public function testAFileCanBePublishedUnderAnotherNameAndIsStillReadFromItsOwnPlace(): void
    {
        $manifest = new Manifest($this->folder . '/manifest.jsonl', $this->folder . '/site');
        $manifest->reset();
        $manifest->append('index.html');
        $manifest->append('projects/index.html', 'projects/_base.html');

        $entries = $manifest->entries();
        self::assertSame('index.html', $entries[0]['path']);
        self::assertArrayNotHasKey('source', $entries[0]);
        self::assertSame('projects/_base.html', $entries[1]['path']);
        self::assertSame('projects/index.html', $entries[1]['source']);
        self::assertSame(sha1('projects'), $entries[1]['sha1']);
        self::assertSame('projects', file_get_contents($manifest->absolutePath('projects/_base.html')));
        self::assertSame($this->folder . '/site/index.html', $manifest->absolutePath('index.html'));
        self::assertSame(['projects/_base.html' => 'projects/index.html'], array_column(
            array_filter($entries, static fn(array $entry): bool => isset($entry['source'])),
            'source',
            'path'
        ));
    }

    public function testTheSameNameKeepsTheEntryUnchanged(): void
    {
        $manifest = new Manifest($this->folder . '/manifest.jsonl', $this->folder . '/site');
        $manifest->reset();
        $manifest->append('projects/index.html', 'projects/index.html');

        self::assertArrayNotHasKey('source', $manifest->entries()[0]);
    }

    public function testOnlyAPlainRelativePathCanBePublished(): void
    {
        self::assertSame('projects/_base.html', DeployStep::publishedPath('projects/_base.html'));
        foreach ([null, false, '', '/etc/passwd', '../outside.html', 'a/../b.html', 'a//b.html', 'a/./b.html', "a\\b.html", "a\0b", ['x']] as $bad) {
            self::assertNull(DeployStep::publishedPath($bad));
        }
    }
}
