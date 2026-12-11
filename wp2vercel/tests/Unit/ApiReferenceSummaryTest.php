<?php

declare(strict_types=1);

namespace WP2Vercel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP2Vercel\Build\Steps\CrawlStep;

final class ApiReferenceSummaryTest extends TestCase
{
    public function testReferencesAreCountedPerKindWithAFewExamples(): void
    {
        $refs = [];
        foreach (['a/index.html', 'b/index.html', 'c/index.html', 'd/index.html'] as $file) {
            $refs = CrawlStep::countApiReference($refs, 'admin-ajax', $file);
        }
        $refs = CrawlStep::countApiReference($refs, 'REST API', 'app.js');

        self::assertSame(4, $refs['admin-ajax']['count']);
        self::assertSame(['a/index.html', 'b/index.html', 'c/index.html'], $refs['admin-ajax']['examples']);

        $messages = CrawlStep::apiSummary($refs);
        self::assertCount(2, $messages);
        self::assertStringStartsWith('4 exported files reference WordPress admin-ajax (for example a/index.html, b/index.html, c/index.html).', $messages[0]);
        self::assertStringStartsWith('1 exported file references WordPress REST API (app.js).', $messages[1]);
        self::assertSame([], CrawlStep::apiSummary([]));
    }
}
