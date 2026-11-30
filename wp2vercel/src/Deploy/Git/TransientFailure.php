<?php

declare(strict_types=1);

namespace WP2Vercel\Deploy\Git;

use RuntimeException;
use WP2Vercel\Http\HttpResponse;

final class TransientFailure extends RuntimeException
{
    public function __construct(
        public readonly string $step,
        public readonly HttpResponse $response,
        public readonly ?array $state = null,
    ) {
        parent::__construct($response->describe());
    }

    public static function because(string $step, string $problem, ?array $state = null): self
    {
        return new self($step, new HttpResponse(200, '', [], $problem), $state);
    }
}
