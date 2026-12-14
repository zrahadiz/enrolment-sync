<?php

declare(strict_types=1);

namespace App\Validation;

use App\Domain\ReasonCode;

final readonly class ValidationError
{
    public function __construct(
        public string $field,
        public ReasonCode $reason,
        public string $message,
    ) {
    }
}
