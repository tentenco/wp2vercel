<?php

declare(strict_types=1);

namespace WP2Vercel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP2Vercel\Build\Steps\FinalizeStep;

final class NetlifyFilesTest extends TestCase
{
    public function testNetlifyFilesAreOnlyWrittenWhereNetlifyMayServeTheSite(): void
    {
        self::assertTrue(FinalizeStep::wantsNetlifyFiles('netlify', 'https://site.vercel.app'));
        self::assertFalse(FinalizeStep::wantsNetlifyFiles('vercel', ''));
        self::assertFalse(FinalizeStep::wantsNetlifyFiles('github', 'https://example-site.vercel.app'));
        self::assertTrue(FinalizeStep::wantsNetlifyFiles('github', 'https://www.example.com'));
        self::assertTrue(FinalizeStep::wantsNetlifyFiles('github', ''));
        self::assertTrue(FinalizeStep::wantsNetlifyFiles('none', ''));
    }
}
