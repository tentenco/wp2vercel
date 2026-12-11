<?php

declare(strict_types=1);

namespace WP2Vercel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP2Vercel\Build\Deadline;
use WP2Vercel\Deploy\DeployFailed;
use WP2Vercel\Deploy\Git\HttpClientPackUpload;
use WP2Vercel\Deploy\Git\PackUpload;
use WP2Vercel\Deploy\GitHubDeployer;
use WP2Vercel\Http\HttpResponse;
use WP2Vercel\Output\Manifest;
use WP2Vercel\Tests\Support\FakeGitHub;
use WP2Vercel\Tests\Support\TemporarySite;

final class GitHubDeployerTest extends TestCase
{
    private const UPLOAD_REF = 'refs/wp2vercel/upload/preview';
    private const BRANCH_REF = 'refs/heads/preview';

    private array $log = [];
    private array $sleeps = [];

    private function deployer(FakeGitHub $github, string $directory = '', int $packLimit = 1048576): GitHubDeployer
    {
        return new GitHubDeployer(
            $github,
            $github->token,
            'owner/repo',
            'preview',
            'main',
            $directory,
            new HttpClientPackUpload($github),
            $packLimit,
            function (int $seconds): void {
                $this->sleeps[] = $seconds;
            }
        );
    }

    private function streamingDeployer(FakeGitHub $github, array &$timeouts): GitHubDeployer
    {
        $upload = new class (new HttpClientPackUpload($github), $timeouts) implements PackUpload {
            public function __construct(private readonly PackUpload $inner, private array &$timeouts)
            {
            }

            public function streamsFromDisk(): bool
            {
                return true;
            }

            public function send(string $url, array $headers, string $commands, ?string $packFile, int $timeout): HttpResponse
            {
                $this->timeouts[] = $timeout;
                return $this->inner->send($url, $headers, $commands, $packFile, $timeout);
            }
        };
        return new GitHubDeployer($github, $github->token, 'owner/repo', 'preview', 'main', '', $upload, null, function (int $seconds): void {
            $this->sleeps[] = $seconds;
        });
    }

    private function publish(GitHubDeployer $deployer, Manifest $manifest, array $state = [], int $slices = 40, ?\Closure $hold = null): array
    {
        for ($slice = 0; $slice < $slices && empty($state['done']); $slice++) {
            $state['wait_until'] = 0;
            $state = $deployer->advance($state, $manifest, new Deadline(5, null, $hold), $this->logger());
            $state = json_decode((string) json_encode($state), true);
        }
        return $state;
    }

    private function logger(): callable
    {
        return function (string $message): void {
            $this->log[] = $message;
        };
    }

    private function logged(string $fragment): bool
    {
        foreach ($this->log as $line) {
            if (str_contains($line, $fragment)) {
                return true;
            }
        }
        return false;
    }

    private static function pages(int $count, int $bytes): array
    {
        $files = [];
        for ($page = 0; $page < $count; $page++) {
            $files[sprintf('page-%02d/index.html', $page)] = str_pad('<h1>Page ' . $page . '</h1>', $bytes, '.');
        }
        return $files;
    }

    private static function pushedRefs(array $push): array
    {
        return array_column($push['commands'], 'ref');
    }

    public function testAFirstPublishToAnEmptyRepositorySendsSeveralPacksAndOneRootCommit(): void
    {
        $files = self::pages(12, 3000) + ['index.html' => '<h1>Home</h1>', 'twin-a.txt' => 'twin', 'twin-b.txt' => 'twin'];
        $site = new TemporarySite($files);
        $github = new FakeGitHub();

        $state = $this->publish($this->deployer($github, '', 8000), $site->manifest());

        self::assertTrue($state['done']);
        ksort($files, SORT_STRING);
        self::assertSame($files, $github->files(self::BRANCH_REF));
        self::assertArrayNotHasKey(self::UPLOAD_REF, $github->refs);
        self::assertGreaterThanOrEqual(5, count($github->pushes));
        self::assertSame(count(array_unique($files)), count($github->blobsReceived()));
        self::assertSame(count(array_unique($github->blobsReceived())), count($github->blobsReceived()));

        $final = array_pop($github->pushes);
        foreach ($github->pushes as $index => $push) {
            self::assertSame([self::UPLOAD_REF], self::pushedRefs($push));
            self::assertSame($index === 0 ? FakeGitHub::ZERO : $github->pushes[$index - 1]['commands'][0]['new'], $push['commands'][0]['old']);
            self::assertNotContains('atomic', $push['capabilities']);
        }
        self::assertSame([self::BRANCH_REF, self::UPLOAD_REF], self::pushedRefs($final));
        self::assertSame(FakeGitHub::ZERO, $final['commands'][0]['old']);
        self::assertSame(FakeGitHub::ZERO, $final['commands'][1]['new']);
        self::assertContains('atomic', $final['capabilities']);
        self::assertContains('report-status', $final['capabilities']);
        self::assertContains('side-band-64k', $final['capabilities']);

        $commit = $github->commitOf(self::BRANCH_REF);
        self::assertSame([], $commit['parents']);
        self::assertStringStartsWith('The Octocat <42+octocat@users.noreply.github.com> ', $commit['author']);
        self::assertSame($commit['author'], $commit['committer']);
        self::assertMatchesRegularExpression('~^Publish static site from WP2Vercel \(\d{4}-\d\d-\d\d \d\d:\d\d UTC\)$~', $commit['message']);

        self::assertSame($github->refs[self::BRANCH_REF], $state['commit']);
        self::assertSame('https://github.com/owner/repo/commit/' . $state['commit'], $state['commit_url']);
        self::assertSame('https://github.com/owner/repo/tree/preview', $state['url']);
        self::assertSame(count(array_unique($files)), $state['uploaded']);
        self::assertSame(count($github->pushes) + 1, $state['packs']);
        self::assertSame([], $state['skipped']);
        self::assertArrayNotHasKey('pending', $state);
        self::assertTrue($this->logged('The repository has no commits yet'));
        self::assertTrue($this->logged('Pushed commit ' . substr($state['commit'], 0, 7) . ' to preview (14 files uploaded).'));
        self::assertStringNotContainsString($github->token, json_encode($state) . implode("\n", $this->log));
        foreach ($github->requests as $request) {
            self::assertStringNotContainsString($github->token, $request['url']);
        }
    }

    public function testARepublishSendsOnlyChangedFilesAndKeepsWhatLivesOutsideTheDirectory(): void
    {
        $github = new FakeGitHub();
        $head = $github->commit(self::BRANCH_REF, [
            'package.json' => '{"private":true}',
            'docs/guide.md' => 'guide',
            'docs/run.sh' => "#!/bin/sh\n",
            'public/index.html' => 'old home',
            'public/about/index.html' => 'same about',
            'public/removed/index.html' => 'gone',
            'public/README.md' => 'readme',
            'public/.github/workflows/ci.yml' => 'ci',
            'public/.github/hook.sh' => 'hook',
            'public/.vercel/project.json' => '{"projectId":"p"}',
            'public/sub/README.md' => 'only the top README is kept',
        ], ['docs/run.sh' => '100755', 'public/.github/hook.sh' => '100755']);
        $site = new TemporarySite(['index.html' => 'new home', 'about/index.html' => 'same about', 'vercel.json' => '{"cleanUrls":true}']);
        $github->remoteMessages = ['remote: warning: File public/video.mp4 is 60.00 MB; this is larger than the recommended maximum of 50.00 MB'];

        $state = $this->publish($this->deployer($github, 'public'), $site->manifest());

        self::assertTrue($state['done']);
        self::assertSame([
            'docs/guide.md' => 'guide',
            'docs/run.sh' => "#!/bin/sh\n",
            'package.json' => '{"private":true}',
            'public/.github/hook.sh' => 'hook',
            'public/.github/workflows/ci.yml' => 'ci',
            'public/.vercel/project.json' => '{"projectId":"p"}',
            'public/README.md' => 'readme',
            'public/about/index.html' => 'same about',
            'public/index.html' => 'new home',
            'public/vercel.json' => '{"cleanUrls":true}',
        ], $github->files(self::BRANCH_REF));
        self::assertSame('100755', $github->entries(self::BRANCH_REF)['docs/run.sh'][0]);
        self::assertSame('100755', $github->entries(self::BRANCH_REF)['public/.github/hook.sh'][0]);
        self::assertEqualsCanonicalizing([FakeGitHub::blobId('new home'), FakeGitHub::blobId('{"cleanUrls":true}')], $github->blobsReceived());
        self::assertCount(1, $github->pushes);
        self::assertSame([self::BRANCH_REF], self::pushedRefs($github->pushes[0]));
        self::assertSame($head, $github->pushes[0]['commands'][0]['old']);
        self::assertSame([$head], $github->commitOf(self::BRANCH_REF)['parents']);
        $docs = array_column(FakeGitHub::parseTree($github->objects[$github->commitOf(self::BRANCH_REF)['tree']]['content']), 2, 1)['docs'];
        self::assertArrayNotHasKey($docs, $github->pushes[0]['objects']);
        self::assertTrue($this->logged('GitHub diff: 2 files to upload (0.0 MB), 1 unchanged. 2 files to delete.'));
        self::assertTrue($this->logged('GitHub said: remote: warning: File public/video.mp4 is 60.00 MB'));
    }

    public function testAnUnchangedSiteMakesNoCommit(): void
    {
        $github = new FakeGitHub();
        $head = $github->commit(self::BRANCH_REF, ['index.html' => 'home', 'README.md' => 'kept']);
        $site = new TemporarySite(['index.html' => 'home']);

        $state = $this->publish($this->deployer($github), $site->manifest());

        self::assertTrue($state['done']);
        self::assertSame($head, $state['commit']);
        self::assertArrayNotHasKey('commit_url', $state);
        self::assertSame([], $github->pushes);
        self::assertTrue($this->logged('GitHub already has this exact output; no commit was needed.'));
    }

    public function testAnUnchangedSiteRemovesAnUploadThatAnEarlierPublishLeftBehind(): void
    {
        $github = new FakeGitHub();
        $head = $github->commit(self::BRANCH_REF, ['index.html' => 'home']);
        $leftover = $github->commit(self::UPLOAD_REF, ['unused' => 'from a publish that failed']);
        $site = new TemporarySite(['index.html' => 'home']);

        $state = $this->publish($this->deployer($github), $site->manifest());

        self::assertTrue($state['done']);
        self::assertSame($head, $github->refs[self::BRANCH_REF]);
        self::assertArrayNotHasKey(self::UPLOAD_REF, $github->refs);
        self::assertCount(1, $github->pushes);
        self::assertSame([['old' => $leftover, 'new' => FakeGitHub::ZERO, 'ref' => self::UPLOAD_REF]], $github->pushes[0]['commands']);
        self::assertSame(0, $github->pushes[0]['bytes']);
    }

    public function testAServerWithoutAtomicPushesGetsTheBranchFirstAndTheUploadRemovedAfterwards(): void
    {
        $github = new FakeGitHub();
        $github->capabilities = array_values(array_diff($github->capabilities, ['atomic']));
        $site = new TemporarySite(self::pages(4, 3000));

        $state = $this->publish($this->deployer($github, '', 7000), $site->manifest());

        self::assertTrue($state['done']);
        self::assertCount(4, $github->files(self::BRANCH_REF));
        self::assertArrayNotHasKey(self::UPLOAD_REF, $github->refs);
        $pushes = $github->pushes;
        $cleanup = array_pop($pushes);
        $final = array_pop($pushes);
        self::assertSame([self::BRANCH_REF], self::pushedRefs($final));
        self::assertSame([self::UPLOAD_REF], self::pushedRefs($cleanup));
        self::assertSame(FakeGitHub::ZERO, $cleanup['commands'][0]['new']);
        foreach ($github->pushes as $push) {
            self::assertNotContains('atomic', $push['capabilities']);
        }
    }

    public function testAMissingBranchIsCreatedFromTheBaseBranchWithoutACommitWhenNothingChanged(): void
    {
        $github = new FakeGitHub();
        $base = $github->commit('refs/heads/main', ['public/index.html' => 'home', 'package.json' => '{}']);
        $site = new TemporarySite(['index.html' => 'home']);

        $state = $this->publish($this->deployer($github, 'public'), $site->manifest());

        self::assertTrue($state['done']);
        self::assertSame($base, $state['commit']);
        self::assertSame($base, $github->refs[self::BRANCH_REF]);
        self::assertArrayNotHasKey('commit_url', $state);
        self::assertCount(1, $github->pushes);
        self::assertSame([], $github->pushes[0]['objects']);
        self::assertSame(['old' => FakeGitHub::ZERO, 'new' => $base, 'ref' => self::BRANCH_REF], $github->pushes[0]['commands'][0]);
        self::assertTrue($this->logged('Created branch preview from main.'));
    }

    public function testAMissingBranchStartsFromTheBaseBranch(): void
    {
        $github = new FakeGitHub();
        $base = $github->commit('refs/heads/main', ['package.json' => '{}', 'public/index.html' => 'old']);
        $site = new TemporarySite(['index.html' => 'new']);

        $state = $this->publish($this->deployer($github, 'public'), $site->manifest());

        self::assertTrue($state['done']);
        self::assertSame([$base], $github->commitOf(self::BRANCH_REF)['parents']);
        self::assertSame(['package.json' => '{}', 'public/index.html' => 'new'], $github->files(self::BRANCH_REF));
        self::assertSame($base, $github->refs['refs/heads/main']);
        self::assertTrue($this->logged('Branch preview does not exist yet, so it starts from main.'));
    }

    public function testABranchAndBaseThatAreBothMissingFromAUsedRepositoryStopTheDeploy(): void
    {
        $github = new FakeGitHub();
        $github->commit('refs/heads/master', ['index.html' => 'x']);
        $site = new TemporarySite(['index.html' => 'home']);

        $this->expectException(DeployFailed::class);
        $this->expectExceptionMessage('Branch "preview" does not exist and base branch "main" was not found in owner/repo either.');
        $this->publish($this->deployer($github), $site->manifest());
    }

    public function testAFailedPushIsRetriedLaterWithoutSendingFilesTwice(): void
    {
        $site = new TemporarySite(self::pages(10, 3000));
        $manifest = $site->manifest();
        $github = new FakeGitHub();
        $pushes = 0;
        $github->intercept('POST', '~git-receive-pack$~', function () use (&$pushes): ?HttpResponse {
            $pushes++;
            return $pushes === 3 ? new HttpResponse(0, '', [], 'cURL error 56: Send failure: Broken pipe') : null;
        });
        $deployer = $this->deployer($github, '', 7000);

        $state = $deployer->advance([], $manifest, new Deadline(5), $this->logger());

        self::assertArrayNotHasKey('done', $state);
        self::assertSame('upload', $state['phase']);
        self::assertSame(1, $state['failures']['push']);
        self::assertEqualsWithDelta(time() + 5, $state['wait_until'], 1);
        self::assertCount(4, $state['pushed']);
        self::assertTrue($this->logged('cURL error 56: Send failure: Broken pipe'));

        $state = $this->publish($deployer, $manifest, json_decode((string) json_encode($state), true));

        self::assertTrue($state['done']);
        self::assertSame(10, count($github->blobsReceived()));
        self::assertSame(10, count(array_unique($github->blobsReceived())));
        self::assertCount(10, $github->files(self::BRANCH_REF));
    }

    public function testAPushThatGitHubStoredButWhoseAnswerWasLostIsNotRepeated(): void
    {
        $site = new TemporarySite(self::pages(8, 3000));
        $github = new FakeGitHub();
        $pushes = 0;
        $github->intercept('POST', '~git-receive-pack$~', function (array $request, FakeGitHub $github) use (&$pushes): ?HttpResponse {
            $pushes++;
            if ($pushes !== 2) {
                return null;
            }
            $github->handle($request);
            return new HttpResponse(0, '', [], 'cURL error 28: Operation timed out after 90001 milliseconds');
        });

        $state = $this->publish($this->deployer($github, '', 7000), $site->manifest());

        self::assertTrue($state['done']);
        self::assertSame(8, count($github->blobsReceived()));
        self::assertSame(8, count(array_unique($github->blobsReceived())));
        self::assertTrue($this->logged('GitHub had stored the last push although its answer did not arrive'));
    }

    public function testAPushThatTimesOutMakesTheNextPacksSmaller(): void
    {
        $site = new TemporarySite(['index.html' => 'home']);
        $github = new FakeGitHub();
        $github->intercept('POST', '~git-receive-pack$~', static fn(): HttpResponse => new HttpResponse(0, '', [], 'cURL error 28: Operation timed out after 90001 milliseconds'));
        $deployer = $this->deployer($github, '', 8 * 1048576);

        $state = $deployer->advance([], $site->manifest(), new Deadline(5), $this->logger());
        self::assertSame(4 * 1048576, $state['pack_limit']);

        $state['wait_until'] = 0;
        $state = $deployer->advance($state, $site->manifest(), new Deadline(5), $this->logger());
        self::assertSame(2 * 1048576, $state['pack_limit']);

        $state['wait_until'] = 0;
        $state = $deployer->advance($state, $site->manifest(), new Deadline(5), $this->logger());
        self::assertSame(2 * 1048576, $state['pack_limit']);
        self::assertSame(3, $state['failures']['push']);
    }

    public function testANewPublishContinuesFromTheUploadThatAnEarlierOneLeftBehind(): void
    {
        $site = new TemporarySite(self::pages(10, 3000));
        $manifest = $site->manifest();
        $github = new FakeGitHub();
        $pushes = 0;
        $github->intercept('POST', '~git-receive-pack$~', function () use (&$pushes): ?HttpResponse {
            $pushes++;
            return $pushes === 3 ? FakeGitHub::json(401, ['message' => 'Bad credentials']) : null;
        });
        try {
            $this->publish($this->deployer($github, '', 7000), $manifest);
            self::fail('Expected the first publish to stop.');
        } catch (DeployFailed $error) {
            self::assertStringContainsString('did not accept the access token', $error->getMessage());
        }
        $first = $github->blobsReceived();
        self::assertCount(4, $first);
        self::assertArrayHasKey(self::UPLOAD_REF, $github->refs);

        $github->stopIntercepting();
        $this->log = [];
        $state = $this->publish($this->deployer($github, '', 7000), $manifest);

        self::assertTrue($state['done']);
        $second = array_slice($github->blobsReceived(), count($first));
        self::assertCount(6, $second);
        self::assertSame([], array_intersect($first, $second));
        self::assertCount(10, $github->files(self::BRANCH_REF));
        self::assertArrayNotHasKey(self::UPLOAD_REF, $github->refs);
        self::assertTrue($this->logged('4 files were sent by an earlier publish that did not finish, so they are not sent again.'));
        self::assertSame(6, $state['uploaded']);
    }

    public function testRetriesGiveUpAfterSixFailuresInARowAndNameTheBranch(): void
    {
        $site = new TemporarySite(['index.html' => 'home']);
        $manifest = $site->manifest();
        $github = new FakeGitHub();
        $github->intercept('GET', '~/info/refs~', static fn(): HttpResponse => FakeGitHub::json(500, ['message' => 'Server Error']));
        $deployer = $this->deployer($github);

        $state = [];
        foreach ([5, 15, 45, 135, 300] as $attempt => $pause) {
            $before = time();
            $state = $deployer->advance($state, $manifest, new Deadline(5), $this->logger());
            self::assertSame($attempt + 1, $state['failures']['refs']);
            self::assertGreaterThanOrEqual($before + $pause, $state['wait_until']);
            self::assertLessThanOrEqual(time() + $pause, $state['wait_until']);
            $state['wait_until'] = 0;
        }

        try {
            $deployer->advance($state, $manifest, new Deadline(5), $this->logger());
            self::fail('Expected the deploy to give up.');
        } catch (DeployFailed $error) {
            self::assertSame('Could not read branch "preview" from GitHub, 6 times in a row (HTTP 500: Server Error). Check that this server can open github.com, then publish again.', $error->getMessage());
        }
        self::assertCount(6, array_filter($github->requests, static fn(array $request): bool => str_contains($request['url'], '/info/refs')));
    }

    public function testShortPausesAreWaitedOutWithinTheSameSlice(): void
    {
        $site = new TemporarySite(['index.html' => 'home']);
        $github = new FakeGitHub();
        $reads = 0;
        $github->intercept('GET', '~/info/refs~', function () use (&$reads): ?HttpResponse {
            $reads++;
            return $reads <= 2 ? new HttpResponse(502, 'Bad Gateway') : null;
        });

        $deployer = $this->deployer($github);
        $state = $deployer->advance([], $site->manifest(), new Deadline(60), $this->logger());
        self::assertSame('cleanup', $state['phase']);
        $state = $deployer->advance($state, $site->manifest(), new Deadline(60), $this->logger());

        self::assertTrue($state['done']);
        self::assertSame([5, 15], $this->sleeps);
    }

    public function testASecondaryRateLimitPausesForAsLongAsGitHubAsks(): void
    {
        $site = new TemporarySite(['index.html' => 'home']);
        $github = new FakeGitHub();
        $github->intercept('POST', '~git-receive-pack$~', static fn(): HttpResponse => FakeGitHub::json(403, ['message' => 'You have exceeded a secondary rate limit.'], ['retry-after' => '120']));

        $before = time();
        $state = $this->deployer($github)->advance([], $site->manifest(), new Deadline(5), $this->logger());

        self::assertArrayNotHasKey('done', $state);
        self::assertSame('upload', $state['phase']);
        self::assertSame(1, $state['failures']['push']);
        self::assertGreaterThanOrEqual($before + 120, $state['wait_until']);
        self::assertLessThanOrEqual(time() + 120, $state['wait_until']);
        self::assertTrue($this->logged('Trying again in 120 seconds, attempt 2 of 6.'));
        self::assertSame([], $this->sleeps);
    }

    public function testABranchThatMovedWhilePublishingIsNotOverwritten(): void
    {
        $github = new FakeGitHub();
        $github->commit(self::BRANCH_REF, ['index.html' => 'old home']);
        $site = new TemporarySite(self::pages(6, 3000) + ['index.html' => 'new home']);
        $theirs = '';
        $github->intercept('POST', '~git-receive-pack$~', function (array $request, FakeGitHub $github) use (&$theirs): ?HttpResponse {
            if ($theirs === '' && str_contains((string) $request['body'], self::BRANCH_REF)) {
                $theirs = $github->commit(self::BRANCH_REF, ['index.html' => 'old home', 'theirs.txt' => 'pushed by someone else']);
            }
            return null;
        });

        try {
            $this->publish($this->deployer($github, '', 7000), $site->manifest());
            self::fail('Expected the publish to stop.');
        } catch (DeployFailed $error) {
            self::assertStringStartsWith('The branch moved while publishing, so the commit was not applied and nothing was overwritten: preview is now at ' . substr($theirs, 0, 7), $error->getMessage());
        }
        self::assertSame($theirs, $github->refs[self::BRANCH_REF]);
        self::assertSame(['index.html' => 'old home', 'theirs.txt' => 'pushed by someone else'], $github->files(self::BRANCH_REF));
        self::assertArrayHasKey(self::UPLOAD_REF, $github->refs);
        $final = end($github->pushes);
        self::assertSame([self::BRANCH_REF, self::UPLOAD_REF], self::pushedRefs($final));
        self::assertNotSame(FakeGitHub::ZERO, $final['commands'][0]['old']);
    }

    public function testFilesOf100MbOrMoreAreSkippedAndListedWhileTheRestIsPublished(): void
    {
        $site = new TemporarySite(['index.html' => 'home', 'media/huge.mp4' => '', 'media/.git/config' => 'x', 'media/fits.pdf' => 'pdf', 'media/big.pdf' => '']);
        $handle = fopen($site->path('media/huge.mp4'), 'r+');
        ftruncate($handle, GitHubDeployer::MAX_FILE_BYTES);
        fclose($handle);
        $handle = fopen($site->path('media/big.pdf'), 'r+');
        ftruncate($handle, GitHubDeployer::LARGE_FILE_BYTES);
        fclose($handle);
        $github = new FakeGitHub();
        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', '-1');
        try {
            $state = $this->publish($this->deployer($github), $site->manifest());
        } finally {
            ini_set('memory_limit', $limit);
        }

        self::assertTrue($state['done']);
        self::assertSame([
            ['path' => 'media/.git/config', 'size' => 1, 'reason' => 'name'],
            ['path' => 'media/huge.mp4', 'size' => GitHubDeployer::MAX_FILE_BYTES, 'reason' => 'size'],
        ], $state['skipped']);
        self::assertSame(['index.html', 'media/big.pdf', 'media/fits.pdf'], array_keys($github->files(self::BRANCH_REF)));
        self::assertTrue($this->logged('Skipped media/huge.mp4 (100.0 MB): GitHub does not accept files of 100 MB or more, so this file is not on the static site. Offload it to media storage, or exclude it and link to it elsewhere.'));
        self::assertTrue($this->logged('Large file media/big.pdf (50.0 MB): GitHub warns about files over 50 MB and refuses files of 100 MB or more. Consider offloading large media.'));
        self::assertTrue($this->logged('Skipped media/.git/config: GitHub does not accept a file or folder with this name.'));
    }

    public function testTheCommitAuthorIsTheOwnerOfTheToken(): void
    {
        $github = new FakeGitHub();
        $github->user = ['id' => 7, 'login' => 'site-bot', 'name' => null];
        $this->publish($this->deployer($github), (new TemporarySite(['index.html' => 'home']))->manifest());
        self::assertStringStartsWith('site-bot <7+site-bot@users.noreply.github.com> ', $github->commitOf(self::BRANCH_REF)['author']);

        $hidden = new FakeGitHub();
        $hidden->intercept('GET', '~/user$~', static fn(): HttpResponse => FakeGitHub::json(403, ['message' => 'Resource not accessible by integration']));
        $this->publish($this->deployer($hidden), (new TemporarySite(['index.html' => 'home']))->manifest());
        self::assertStringStartsWith('WP2Vercel <noreply@wp2vercel.com> ', $hidden->commitOf(self::BRANCH_REF)['author']);
        self::assertTrue($this->logged('so the commit is signed as WP2Vercel'));
    }

    public function testATruncatedListingSendsEveryFileButStillKeepsFilesOutsideTheDirectory(): void
    {
        $github = new FakeGitHub();
        $github->commit(self::BRANCH_REF, [
            'package.json' => '{}',
            'app/a.js' => 'a',
            'app/b.js' => 'b',
            'site/index.html' => 'same home',
            'site/old.html' => 'removed',
            'site/.github/workflows/ci.yml' => 'ci',
        ]);
        $github->listingLimit = 3;
        $site = new TemporarySite(['index.html' => 'same home', 'new.html' => 'new']);

        $state = $this->publish($this->deployer($github, 'site'), $site->manifest());

        self::assertTrue($state['done']);
        self::assertSame([
            'app/a.js' => 'a',
            'app/b.js' => 'b',
            'package.json' => '{}',
            'site/.github/workflows/ci.yml' => 'ci',
            'site/index.html' => 'same home',
            'site/new.html' => 'new',
        ], $github->files(self::BRANCH_REF));
        self::assertEqualsCanonicalizing([FakeGitHub::blobId('same home'), FakeGitHub::blobId('new')], $github->blobsReceived());
        self::assertTrue($this->logged('too many files to list in one answer'));
    }

    public function testAPushThatGitHubRefusesExplainsWhyWithoutRetrying(): void
    {
        $github = new FakeGitHub();
        $github->declineWith = 'push declined due to repository rule violations';
        $github->remoteMessages = ['remote: error: GH013: Repository rule violations found for refs/heads/preview.'];

        try {
            $this->publish($this->deployer($github), (new TemporarySite(['index.html' => 'home']))->manifest());
            self::fail('Expected the publish to stop.');
        } catch (DeployFailed $error) {
            self::assertStringStartsWith('GitHub refused the push (refs/heads/preview: push declined due to repository rule violations; GitHub said: remote: error: GH013', $error->getMessage());
        }
        self::assertCount(1, $github->pushes);
        self::assertSame([], $this->sleeps);
    }

    public function testAPushWithAReadOnlyTokenSaysWhatToFix(): void
    {
        $github = new FakeGitHub();
        $github->intercept('GET', '~/info/refs~', static fn(): HttpResponse => new HttpResponse(403, 'Permission to owner/repo.git denied to octocat.'));

        $this->expectException(DeployFailed::class);
        $this->expectExceptionMessage('the token needs read and write access to Contents');
        $this->publish($this->deployer($github), (new TemporarySite(['index.html' => 'home']))->manifest());
    }

    public function testAFileThatDoesNotFitInMemoryIsSkippedWhenTheUploadCannotStreamFromDisk(): void
    {
        $site = new TemporarySite(['index.html' => 'home', 'media/talk.mp4' => '']);
        $handle = fopen($site->path('media/talk.mp4'), 'r+');
        ftruncate($handle, 20 * 1048576);
        fclose($handle);
        $github = new FakeGitHub();
        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 48 * 1048576));
        try {
            $state = $this->publish($this->deployer($github), $site->manifest());
        } finally {
            ini_set('memory_limit', $limit);
        }

        self::assertTrue($state['done']);
        self::assertSame([['path' => 'media/talk.mp4', 'size' => 20 * 1048576, 'reason' => 'memory']], $state['skipped']);
        self::assertSame(['index.html' => 'home'], $github->files(self::BRANCH_REF));
        self::assertTrue($this->logged('Skipped media/talk.mp4 (20.0 MB): PHP on this server has no cURL extension'));
    }

    public function testAnUploadThatStreamsFromDiskSendsFilesOver50MbWithATimeoutThatFitsTheirSize(): void
    {
        $site = new TemporarySite(['index.html' => 'home', 'media/talk.mp4' => '']);
        $handle = fopen($site->path('media/talk.mp4'), 'r+');
        ftruncate($handle, 51 * 1048576);
        fclose($handle);
        $github = new FakeGitHub();
        $timeouts = [];
        $held = [];

        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', '256M');
        try {
            $state = $this->publish($this->streamingDeployer($github, $timeouts), $site->manifest(), [], 40, function (int $seconds) use (&$held): bool {
                $held[] = $seconds;
                return true;
            });
        } finally {
            ini_set('memory_limit', $limit);
        }

        self::assertTrue($state['done']);
        self::assertSame([], $state['skipped']);
        self::assertContains(264, $timeouts);
        self::assertContains(354, $held);
        self::assertSame(['index.html', 'media/talk.mp4'], array_keys($github->files(self::BRANCH_REF)));
    }

    public function testAPublishStopsBeforePushingWhenAnotherRunHasTakenOver(): void
    {
        $github = new FakeGitHub();

        $state = $this->deployer($github)->advance([], (new TemporarySite(['index.html' => 'home']))->manifest(), new Deadline(5, null, static fn(): bool => false), $this->logger());

        self::assertArrayNotHasKey('done', $state);
        self::assertSame('upload', $state['phase']);
        self::assertGreaterThan(time(), $state['wait_until']);
        self::assertSame([], $github->pushes);
        self::assertTrue($this->logged('Another run of this publish took over'));
    }

    public function testFilesThatGitHubCannotUnpackStopThePublishWithoutRetrying(): void
    {
        $github = new FakeGitHub();
        $github->intercept('POST', '~git-receive-pack$~', static function (array $request, FakeGitHub $github): HttpResponse {
            $request['body'] = substr((string) $request['body'], 0, -20) . str_repeat('x', 20);
            return $github->handle($request);
        });

        try {
            $this->publish($this->deployer($github), (new TemporarySite(['index.html' => 'home']))->manifest());
            self::fail('Expected the publish to stop.');
        } catch (DeployFailed $error) {
            self::assertStringStartsWith('GitHub could not unpack the files that were sent (unpack ', $error->getMessage());
        }
        self::assertCount(1, $github->pushes);
        self::assertSame([], $this->sleeps);
        self::assertArrayNotHasKey(self::BRANCH_REF, $github->refs);
    }

    public function testABranchThatGitHubCouldNotLockForAMomentIsPushedAgain(): void
    {
        $github = new FakeGitHub();
        $pushes = 0;
        $github->intercept('POST', '~git-receive-pack$~', static function (array $request, FakeGitHub $github) use (&$pushes): HttpResponse {
            $pushes++;
            $github->declineWith = $pushes === 1 ? 'failed to update ref' : null;
            return $github->handle($request);
        });

        $state = $this->publish($this->deployer($github), (new TemporarySite(['index.html' => 'home']))->manifest());

        self::assertTrue($state['done']);
        self::assertSame(2, $pushes);
        self::assertSame(['index.html' => 'home'], $github->files(self::BRANCH_REF));
        self::assertTrue($this->logged('failed to update ref'));
    }

    public function testAPushThatLandedOnTheLastAttemptIsNotReportedAsFailed(): void
    {
        $github = new FakeGitHub();
        $pushes = 0;
        $github->intercept('POST', '~git-receive-pack$~', static function (array $request, FakeGitHub $github) use (&$pushes): HttpResponse {
            $pushes++;
            if ($pushes === 6) {
                $github->handle($request);
            }
            return new HttpResponse(0, '', [], 'cURL error 56: Recv failure: Connection reset by peer');
        });

        $state = $this->publish($this->deployer($github), (new TemporarySite(['index.html' => 'home']))->manifest());

        self::assertTrue($state['done']);
        self::assertSame(6, $pushes);
        self::assertSame($github->refs[self::BRANCH_REF], $state['commit']);
        self::assertTrue($this->logged('GitHub had stored the last push although its answer did not arrive'));
    }

    public function testACommitThatLandedIsReportedAsPublishedWhenTheBranchMovedOnBeforeTheCheck(): void
    {
        $github = new FakeGitHub();
        $github->commit(self::BRANCH_REF, ['index.html' => 'old home']);
        $ours = '';
        $github->intercept('POST', '~git-receive-pack$~', static function (array $request, FakeGitHub $github) use (&$ours): HttpResponse {
            $github->handle($request);
            $ours = $github->refs[self::BRANCH_REF];
            $github->commit(self::BRANCH_REF, ['index.html' => 'new home', 'theirs.txt' => 'later']);
            return new HttpResponse(0, '', [], 'cURL error 28: Operation timed out after 90001 milliseconds');
        });

        $state = $this->publish($this->deployer($github), (new TemporarySite(['index.html' => 'new home']))->manifest());

        self::assertTrue($state['done']);
        self::assertSame($ours, $state['commit']);
        self::assertTrue($this->logged('Branch preview has moved on since, to ' . substr($github->refs[self::BRANCH_REF], 0, 7)));
    }

    public function testUploadsThatWereLeftBehindForMoreThanAWeekAreRemoved(): void
    {
        $github = new FakeGitHub();
        $old = $github->commit('refs/wp2vercel/upload/old-branch', ['a.txt' => 'a']);
        $recent = $github->commit('refs/wp2vercel/upload/other-site', ['b.txt' => 'b'], [], time() - 3600);

        $state = $this->publish($this->deployer($github), (new TemporarySite(['index.html' => 'home']))->manifest());

        self::assertTrue($state['done']);
        self::assertArrayNotHasKey('refs/wp2vercel/upload/old-branch', $github->refs);
        self::assertSame($recent, $github->refs['refs/wp2vercel/upload/other-site']);
        self::assertNotSame('', $old);
        self::assertTrue($this->logged('Removed 1 unfinished uploads older than a week from GitHub.'));
        $cleanup = end($github->pushes);
        self::assertSame(['refs/wp2vercel/upload/old-branch'], self::pushedRefs($cleanup));
        self::assertNotContains('atomic', $cleanup['capabilities']);
    }

    public function testAFolderNameThatGitHubWouldRefuseIsNamedBeforePublishing(): void
    {
        foreach (['..', 'public/../x', '.git', 'a//b', 'site/.GIT'] as $directory) {
            $deployer = new GitHubDeployer(new FakeGitHub(), 'token', 'owner/repo', 'preview', 'main', $directory, new HttpClientPackUpload(new FakeGitHub()));
            self::assertStringContainsString('as a folder in the repository', (string) $deployer->configurationError(), $directory);
        }
        $fine = new GitHubDeployer(new FakeGitHub(), 'token', 'owner/repo', 'preview', 'main', 'public/site.v2', new HttpClientPackUpload(new FakeGitHub()));
        self::assertNull($fine->configurationError());
    }

    public function testAFileThatGitHubAlreadyHasStaysOnTheBranchWhenItWouldNotFitInMemory(): void
    {
        $video = str_repeat('v', 20 * 1048576);
        $github = new FakeGitHub();
        $github->commit(self::BRANCH_REF, ['index.html' => 'old home', 'media/talk.mp4' => $video]);
        $site = new TemporarySite(['index.html' => 'new home', 'media/talk.mp4' => $video, 'media/new.mp4' => str_repeat('w', 20 * 1048576)]);
        unset($video);
        $limit = (string) ini_get('memory_limit');
        ini_set('memory_limit', (string) (memory_get_usage(true) + 64 * 1048576));
        try {
            $state = $this->publish($this->deployer($github), $site->manifest());
        } finally {
            ini_set('memory_limit', $limit);
        }

        self::assertTrue($state['done']);
        self::assertSame(['index.html', 'media/talk.mp4'], array_keys($github->files(self::BRANCH_REF)));
        self::assertSame([['path' => 'media/new.mp4', 'size' => 20 * 1048576, 'reason' => 'memory']], $state['skipped']);
    }

    public function testAnAtomicPushThatCouldNotLockTheBranchForAMomentIsSentAgain(): void
    {
        foreach (['atomic transaction failed' => [], 'failed' => ["error: cannot lock ref 'refs/heads/preview': Unable to create 'refs/heads/preview.lock': File exists."]] as $reason => $messages) {
            $github = new FakeGitHub();
            $finals = 0;
            $github->intercept('POST', '~git-receive-pack$~', static function (array $request, FakeGitHub $github) use (&$finals, $reason, $messages): HttpResponse {
                $final = str_contains((string) $request['body'], ' ' . self::BRANCH_REF);
                $finals += $final ? 1 : 0;
                $github->declineWith = $final && $finals === 1 ? $reason : null;
                $github->remoteMessages = $final && $finals === 1 ? $messages : [];
                return $github->handle($request);
            });

            $state = $this->publish($this->deployer($github, '', 7000), (new TemporarySite(self::pages(4, 3000)))->manifest());

            self::assertTrue($state['done'], $reason);
            self::assertSame(2, $finals, $reason);
            self::assertCount(4, $github->files(self::BRANCH_REF));
        }
    }

    public function testABranchThatSomeoneElseCreatedFromTheBaseIsNotTakenForOurs(): void
    {
        $github = new FakeGitHub();
        $github->commit('refs/heads/main', ['index.html' => 'home']);
        $github->intercept('POST', '~git-receive-pack$~', static function (array $request, FakeGitHub $github): HttpResponse {
            $github->refs[self::BRANCH_REF] = $github->refs['refs/heads/main'];
            $github->commit(self::BRANCH_REF, ['index.html' => 'someone else']);
            return new HttpResponse(0, '', [], 'cURL error 28: Operation timed out');
        });

        try {
            $this->publish($this->deployer($github), (new TemporarySite(['index.html' => 'home']))->manifest());
            self::fail('Expected the publish to stop.');
        } catch (DeployFailed $error) {
            self::assertStringStartsWith('The branch moved while publishing', $error->getMessage());
        }
        self::assertSame(['index.html' => 'someone else'], $github->files(self::BRANCH_REF));
    }

    public function testAPublishWhoseRunEndedRightAfterTheFinalPushIsReportedAsPublished(): void
    {
        $github = new FakeGitHub();
        $github->commit(self::BRANCH_REF, ['index.html' => 'old']);
        $manifest = (new TemporarySite(['index.html' => 'new', 'about/index.html' => 'about']))->manifest();
        $deployer = $this->deployer($github);
        $github->intercept('POST', '~git-receive-pack$~', static fn(): HttpResponse => new HttpResponse(503, '', ['retry-after' => '60']));
        $saved = json_decode((string) json_encode($deployer->advance([], $manifest, new Deadline(5), $this->logger())), true);
        $github->stopIntercepting();
        $saved['wait_until'] = 0;
        sleep(1);
        $deployer->advance($saved, $manifest, new Deadline(5), $this->logger());
        $landed = $github->refs[self::BRANCH_REF];
        self::assertSame('new', $github->files(self::BRANCH_REF)['index.html']);

        $state = $this->publish($deployer, $manifest, $saved);

        self::assertTrue($state['done']);
        self::assertSame($landed, $state['commit']);
        self::assertSame($landed, $github->refs[self::BRANCH_REF]);
        self::assertTrue($this->logged('Branch preview already holds exactly this publish, at ' . substr($landed, 0, 7) . '.'));
    }

    public function testTheBranchIsSavedAsPublishedBeforeOldUploadsAreCleanedUp(): void
    {
        $github = new FakeGitHub();
        $github->commit('refs/wp2vercel/upload/old-branch', ['a.txt' => 'a']);
        $deployer = $this->deployer($github);
        $manifest = (new TemporarySite(['index.html' => 'home']))->manifest();

        $state = json_decode((string) json_encode($deployer->advance([], $manifest, new Deadline(5), $this->logger())), true);

        self::assertSame('cleanup', $state['phase']);
        self::assertTrue($state['result']['done']);
        self::assertSame($github->refs[self::BRANCH_REF], $state['result']['commit']);
        self::assertArrayHasKey('refs/wp2vercel/upload/old-branch', $github->refs);
        self::assertSame([], array_filter($github->requests, static fn(array $request): bool => str_contains($request['url'], '/git/commits/') && $request['method'] === 'GET' && !str_contains($request['url'], $state['result']['commit'])));

        $state = $deployer->advance($state, $manifest, new Deadline(5), $this->logger());

        self::assertTrue($state['done']);
        self::assertArrayNotHasKey('refs/wp2vercel/upload/old-branch', $github->refs);
    }

    public function testACheckOfTheBranchHistoryThatFailsIsTriedAgain(): void
    {
        $github = new FakeGitHub();
        $github->commit(self::BRANCH_REF, ['index.html' => 'old home']);
        $compares = 0;
        $answered = false;
        $github->intercept('POST', '~git-receive-pack$~', static function (array $request, FakeGitHub $github) use (&$answered): ?HttpResponse {
            if ($answered || !str_contains((string) $request['body'], ' ' . self::BRANCH_REF)) {
                return null;
            }
            $answered = true;
            $github->handle($request);
            $github->commit(self::BRANCH_REF, ['index.html' => 'later']);
            return new HttpResponse(0, '', [], 'cURL error 28: Operation timed out');
        });
        $github->intercept('GET', '~/compare/~', static function () use (&$compares): ?HttpResponse {
            $compares++;
            return $compares === 1 ? new HttpResponse(502, 'Bad Gateway') : null;
        });

        $state = $this->publish($this->deployer($github), (new TemporarySite(['index.html' => 'new home']))->manifest());

        self::assertTrue($state['done']);
        self::assertSame(2, $compares);
        self::assertTrue($this->logged('has moved on since'));
    }
}
