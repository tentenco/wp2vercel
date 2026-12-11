<?php

declare(strict_types=1);

namespace WP2Vercel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP2Vercel\Deploy\DeployFailed;
use WP2Vercel\Deploy\Git\GitObject;
use WP2Vercel\Deploy\Git\GitProtocolError;
use WP2Vercel\Deploy\Git\PackWriter;
use WP2Vercel\Deploy\Git\PktLine;
use WP2Vercel\Deploy\Git\ReceivePack;
use WP2Vercel\Deploy\Git\RefAdvertisement;
use WP2Vercel\Deploy\Git\ReportStatus;
use WP2Vercel\Deploy\Git\RetryPolicy;
use WP2Vercel\Deploy\Git\TreeBuilder;
use WP2Vercel\Deploy\Git\UploadBody;
use WP2Vercel\Http\HttpResponse;
use WP2Vercel\Tests\Support\FakeGitHub;
use WP2Vercel\Tests\Support\TemporarySite;

final class GitProtocolTest extends TestCase
{
    private const GITHUB_CAPABILITIES = 'report-status report-status-v2 delete-refs side-band-64k ofs-delta atomic object-format=sha1 quiet agent=github/spokes-receive-pack-e4370f9f35d48a7581fd447f188ab573955fe23f push-options';

    public function testPktLinesCarryTheirLengthAndAFlushSeparatesSections(): void
    {
        self::assertSame('000ahello' . "\n", PktLine::encode("hello\n"));
        self::assertSame(['a', null, "bc\n", null], PktLine::decode('0005a0000' . '0007bc' . "\n" . '0001'));
        self::assertSame(65520, strlen(PktLine::encode(str_repeat('x', PktLine::MAX_PAYLOAD_BYTES))));

        foreach (['00', 'zzzzabc', '0009abc'] as $broken) {
            try {
                PktLine::decode($broken);
                self::fail('Expected ' . $broken . ' to be refused.');
            } catch (GitProtocolError) {
                self::addToAssertionCount(1);
            }
        }
        $this->expectException(GitProtocolError::class);
        PktLine::encode(str_repeat('x', PktLine::MAX_PAYLOAD_BYTES + 1));
    }

    public function testTheBranchListOfGitHubGivesHeadsAndCapabilities(): void
    {
        $head = 'd26527ed5831a0d6eb060925200cc58af74d5ea2';
        $body = FakeGitHub::pkt("# service=git-receive-pack\n") . '0000'
            . FakeGitHub::pkt($head . " refs/heads/main\0" . self::GITHUB_CAPABILITIES . "\n")
            . FakeGitHub::pkt($head . " refs/wp2vercel/upload/preview\n")
            . '0000';
        $refs = RefAdvertisement::parse($body);

        self::assertSame($head, $refs->id('refs/heads/main'));
        self::assertSame($head, $refs->id('refs/wp2vercel/upload/preview'));
        self::assertSame('', $refs->id('refs/heads/preview'));
        self::assertTrue($refs->hasBranches());
        self::assertTrue($refs->supports('atomic'));
        self::assertTrue($refs->supports('report-status'));
        self::assertFalse($refs->supports('no-thin'));
        self::assertSame('sha1', $refs->capability('object-format'));

        $empty = RefAdvertisement::parse(
            FakeGitHub::pkt("# service=git-receive-pack\n") . '0000'
            . FakeGitHub::pkt(FakeGitHub::ZERO . " capabilities^{}\0" . self::GITHUB_CAPABILITIES . "\n") . '0000'
        );
        self::assertFalse($empty->hasBranches());
        self::assertSame('', $empty->id('capabilities^{}'));
        self::assertTrue($empty->supports('delete-refs'));

        $onlyUpload = RefAdvertisement::parse(FakeGitHub::pkt($head . " refs/wp2vercel/upload/preview\0report-status\n") . '0000');
        self::assertFalse($onlyUpload->hasBranches());

        $this->expectException(GitProtocolError::class);
        RefAdvertisement::parse('<html>Sign in</html>');
    }

    public function testThePushReportSaysWhichRefsWereTakenAndWhy(): void
    {
        $plain = ReportStatus::parse(FakeGitHub::pkt("unpack ok\n") . FakeGitHub::pkt("ok refs/heads/main\n") . '0000', false);
        self::assertTrue($plain->accepted());
        self::assertSame([], $plain->rejections());

        $report = FakeGitHub::pkt("unpack ok\n")
            . FakeGitHub::pkt("ng refs/heads/main stale info\n")
            . FakeGitHub::pkt("ng refs/wp2vercel/upload/main atomic push failure\n")
            . '0000';
        $banded = FakeGitHub::pkt("\x02remote: error: GH013: Repository rule violations found\n")
            . FakeGitHub::pkt("\x02Resolving deltas: 100%\r")
            . FakeGitHub::pkt("\x01" . substr($report, 0, 9))
            . FakeGitHub::pkt("\x01" . substr($report, 9))
            . '0000';
        $rejected = ReportStatus::parse($banded, true);
        self::assertTrue($rejected->unpacked());
        self::assertFalse($rejected->accepted());
        self::assertSame(['refs/heads/main' => 'stale info', 'refs/wp2vercel/upload/main' => 'atomic push failure'], $rejected->rejections());
        self::assertSame(['remote: error: GH013: Repository rule violations found', 'Resolving deltas: 100%'], $rejected->messages);
        self::assertStringContainsString('refs/heads/main: stale info', $rejected->summary());
        self::assertStringContainsString('GH013', $rejected->summary());

        $broken = ReportStatus::parse(FakeGitHub::pkt("unpack index-pack abnormal exit\n") . FakeGitHub::pkt("ng refs/heads/main unpacker error\n") . '0000', false);
        self::assertFalse($broken->unpacked());
        self::assertFalse($broken->accepted());

        $this->expectException(GitProtocolError::class);
        $this->expectExceptionMessage('fatal: the remote end hung up');
        ReportStatus::parse(FakeGitHub::pkt("\x03fatal: the remote end hung up") . '0000', true);
    }

    public function testPushCommandsAnnounceCapabilitiesOnTheFirstLineOnly(): void
    {
        $commands = ReceivePack::commands([
            ReceivePack::update('refs/heads/main', '', str_repeat('a', 40)),
            ReceivePack::update('refs/wp2vercel/upload/main', str_repeat('b', 40), ''),
        ], ['report-status', 'side-band-64k', 'atomic']);

        self::assertSame([
            FakeGitHub::ZERO . ' ' . str_repeat('a', 40) . " refs/heads/main\0 report-status side-band-64k atomic",
            str_repeat('b', 40) . ' ' . FakeGitHub::ZERO . ' refs/wp2vercel/upload/main',
            null,
        ], PktLine::decode($commands));
        self::assertStringEndsWith('0000', $commands);
    }

    public function testPacksHaveAHeaderCompressedObjectsAndAChecksumTrailer(): void
    {
        $large = random_bytes(3 * 1024 * 1024 + 17);
        $site = new TemporarySite(['sixteen.txt' => str_repeat('s', 16), 'empty.txt' => '', 'large.bin' => $large]);
        $path = $site->directory . '/test.pack';
        $tree = TreeBuilder::content([[TreeBuilder::FILE_MODE, 'sixteen.txt', FakeGitHub::blobId(str_repeat('s', 16))]]);

        $writer = new PackWriter($path, 5);
        $writer->addFile($site->path('sixteen.txt'), 16, FakeGitHub::blobId(str_repeat('s', 16)), 'sixteen.txt');
        $writer->addFile($site->path('empty.txt'), 0, FakeGitHub::blobId(''), 'empty.txt');
        $writer->addFile($site->path('large.bin'), strlen($large), FakeGitHub::blobId($large), 'large.bin');
        $writer->addObject('tree', $tree);
        $writer->addObject('commit', str_repeat('c', 5000));
        $pack = $writer->finish();

        $bytes = (string) file_get_contents($path);
        self::assertSame(strlen($bytes), $pack->bytes);
        self::assertSame(5, $pack->objects);
        self::assertSame('PACK' . pack('NN', 2, 5), substr($bytes, 0, 12));
        self::assertSame("\xB0\x01", substr($bytes, 12, 2));
        self::assertSame(sha1(substr($bytes, 0, -20)), $pack->checksum);
        self::assertSame(hex2bin($pack->checksum), substr($bytes, -20));

        $objects = FakeGitHub::readPack($bytes);
        self::assertSame(['blob', 'blob', 'blob', 'tree', 'commit'], array_values(array_column($objects, 'type')));
        self::assertSame($large, $objects[FakeGitHub::blobId($large)]['content']);
        self::assertSame('', $objects[FakeGitHub::blobId('')]['content']);
        self::assertSame($tree, $objects[sha1('tree ' . strlen($tree) . "\0" . $tree)]['content']);
        self::assertLessThan(strlen($large) + 4096, $pack->bytes);

        $pack->discard();
        self::assertFileDoesNotExist($path);

        $single = new PackWriter($path, 1);
        $single->addObject('commit', str_repeat('c', 5000));
        $single->finish();
        self::assertSame("\x98\xB8\x02", substr((string) file_get_contents($path), 12, 3));
    }

    public function testAPackRefusesAFileThatNoLongerMatchesTheManifest(): void
    {
        $site = new TemporarySite(['index.html' => 'changed after the manifest was written']);
        $writer = new PackWriter($site->directory . '/test.pack', 1);
        try {
            $writer->addFile($site->path('index.html'), 38, FakeGitHub::blobId('the content the manifest saw'), 'index.html');
            self::fail('Expected the changed file to be refused.');
        } catch (DeployFailed $error) {
            self::assertSame('index.html changed while it was being published. Publish again.', $error->getMessage());
        }
        $writer->abandon();
        self::assertFileDoesNotExist($site->directory . '/test.pack');
    }

    public function testTreesMatchGitByteForByteIncludingItsSortOrder(): void
    {
        $files = [
            '2024' => "8\n", 'Z' => "6\n", 'a-b' => "1\n", 'a.b' => "2\n", 'a/x' => "3\n", 'a0' => "4\n",
            'b/c/d.txt' => "5\n", 'ü.txt' => "7\n",
        ];
        $builder = new TreeBuilder();
        foreach (array_reverse($files, true) as $path => $content) {
            $builder->add((string) $path, TreeBuilder::FILE_MODE, FakeGitHub::blobId($content));
        }
        $builder->add('run.sh', '100755', FakeGitHub::blobId("#!/bin/sh\n"));

        self::assertSame('8a4ed6bac0f148b60a3c20e86a4b6b537c480e6a', $builder->write());
        $objects = $builder->objects();
        self::assertArrayHasKey('edc566508fc1a91964d1ad1c27574fdab11e3da1', $objects);
        self::assertArrayHasKey('59d4d992571b19d1b72ec81adc8373bc683c01b4', $objects);
        self::assertCount(4, $objects);
        self::assertSame(
            ['2024', 'Z', 'a-b', 'a.b', 'a', 'a0', 'b', 'run.sh', 'ü.txt'],
            array_column(FakeGitHub::parseTree($objects['8a4ed6bac0f148b60a3c20e86a4b6b537c480e6a']), 1)
        );

        $reused = new TreeBuilder();
        foreach (['2024', 'Z', 'a-b', 'a.b', 'a/x', 'a0', 'ü.txt'] as $path) {
            $reused->add($path, '100644', FakeGitHub::blobId($files[$path]));
        }
        $reused->add('b', '040000', 'f73c59c88d8314a0b8e805fa50c17b2b9021ff40');
        $reused->add('run.sh', '100755', FakeGitHub::blobId("#!/bin/sh\n"));
        self::assertSame('8a4ed6bac0f148b60a3c20e86a4b6b537c480e6a', $reused->write());
        self::assertCount(2, $reused->objects());

        $replaced = new TreeBuilder();
        $replaced->add('site', '100644', FakeGitHub::blobId('a file in the way'));
        $replaced->add('site/index.html', '100644', FakeGitHub::blobId('home'));
        $replacedRoot = $replaced->write();
        self::assertSame([['40000', 'site']], array_map(static fn(array $entry): array => [$entry[0], $entry[1]], FakeGitHub::parseTree($replaced->objects()[$replacedRoot])));

        self::assertSame('4b825dc642cb6eb9a060e54bf8d69288fbee4904', (new TreeBuilder())->write());
    }

    public function testCommitsMatchGitAndCarryASafeAuthor(): void
    {
        $person = GitObject::person('The Octocat', '42+octocat@users.noreply.github.com');
        self::assertSame('The Octocat <42+octocat@users.noreply.github.com>', $person);
        $commit = GitObject::commit('8a4ed6bac0f148b60a3c20e86a4b6b537c480e6a', [str_repeat('1', 40)], $person, 1700000000, 'Publish static site from WP2Vercel (2023-11-14 22:13 UTC)');
        self::assertSame('1fd73b53dcc59ba52c91c9cb4d6ddf200f8af44c', GitObject::id('commit', $commit));
        self::assertSame('6881a42eb87c5cc958f52f31218bb515d4cc3c22', GitObject::id('commit', GitObject::commit('4b825dc642cb6eb9a060e54bf8d69288fbee4904', [], $person, 1700000000, "root\n")));

        self::assertSame('Eve Evil <eve@example.com>', GitObject::person("Eve <Evil>\n", '<eve@example.com>'));
        self::assertSame('WP2Vercel <x@example.com>', GitObject::person(' <> ', 'x@example.com'));
    }

    public function testRetriesBackOffHonourGitHubAndSkipPermanentAnswers(): void
    {
        $failure = new HttpResponse(502, 'Bad Gateway');
        self::assertSame([5, 15, 45, 135, 300, 300], array_map(static fn(int $failures): int => RetryPolicy::pauseSeconds($failure, $failures, 1000), [1, 2, 3, 4, 5, 6]));

        foreach ([new HttpResponse(0, '', [], 'cURL error 56: Send failure: Broken pipe'), new HttpResponse(500, ''), new HttpResponse(503, ''), new HttpResponse(429, ''), new HttpResponse(400, '{"message":"Bad request"}')] as $transient) {
            self::assertTrue(RetryPolicy::isTransient($transient), $transient->describe());
        }
        foreach ([new HttpResponse(401, ''), new HttpResponse(404, ''), new HttpResponse(422, ''), new HttpResponse(403, '{"message":"Resource not accessible by personal access token"}')] as $permanent) {
            self::assertFalse(RetryPolicy::isTransient($permanent), $permanent->describe());
        }

        $secondary = new HttpResponse(403, '{"message":"You have exceeded a secondary rate limit."}');
        self::assertTrue(RetryPolicy::isTransient($secondary));
        self::assertSame(60, RetryPolicy::pauseSeconds($secondary, 1, 1000));
        self::assertSame(135, RetryPolicy::pauseSeconds($secondary, 4, 1000));
        self::assertSame(120, RetryPolicy::pauseSeconds(new HttpResponse(403, '', ['retry-after' => '120']), 1, 1000));
        self::assertTrue(RetryPolicy::isTransient(new HttpResponse(408, '')));
        self::assertSame(37, RetryPolicy::pauseSeconds(new HttpResponse(503, '', ['retry-after' => 'Thu, 01 Jan 1970 00:17:17 GMT']), 1, 1000));
        self::assertSame(900, RetryPolicy::pauseSeconds(new HttpResponse(429, '', ['retry-after' => '86400']), 1, 1000));
        self::assertSame(31, RetryPolicy::pauseSeconds(new HttpResponse(403, '', ['x-ratelimit-remaining' => '0', 'x-ratelimit-reset' => '1030']), 1, 1000));
        self::assertSame(900, RetryPolicy::pauseSeconds(new HttpResponse(403, '', ['x-ratelimit-remaining' => '0', 'x-ratelimit-reset' => '9000']), 1, 1000));

        self::assertTrue(RetryPolicy::timedOut(new HttpResponse(0, '', [], 'cURL error 28: Operation timed out after 90001 milliseconds')));
        self::assertFalse(RetryPolicy::timedOut(new HttpResponse(0, '', [], 'cURL error 56: Send failure: Broken pipe')));
    }

    public function testAnUploadBodyStreamsTheCommandsThenThePackInSmallReads(): void
    {
        $site = new TemporarySite(['upload.pack' => str_repeat('p', 10000)]);
        $body = new UploadBody('commands', $site->path('upload.pack'));
        self::assertSame(10008, $body->size());
        $chunks = [];
        while (($chunk = $body->read(4096)) !== '') {
            $chunks[] = $chunk;
        }
        $body->close();
        self::assertSame(['commands', str_repeat('p', 4096), str_repeat('p', 4096), str_repeat('p', 1808)], $chunks);

        $deleteOnly = new UploadBody('0000', null);
        self::assertSame(4, $deleteOnly->size());
        self::assertSame('00', $deleteOnly->read(2));
        self::assertSame('00', $deleteOnly->read(2));
        self::assertSame('', $deleteOnly->read(2));
    }
}
