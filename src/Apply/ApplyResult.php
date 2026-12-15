<?php

declare(strict_types=1);

namespace App\Apply;

final readonly class ApplyResult
{
    public function __construct(
        public ApplyStatus $status,
        public int $revision,
        public bool $domainChanged,
        public int $removed = 0,
    ) {
    }
}
