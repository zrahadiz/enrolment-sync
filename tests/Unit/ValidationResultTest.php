<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\ReasonCode;
use App\Validation\ValidationError;
use App\Validation\ValidationResult;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ValidationResultTest extends TestCase
{
    public function testInvalidResultRetainsLineAndErrors(): void
    {
        $error = new ValidationError('email', ReasonCode::InvalidEmail, 'Email is invalid.');
        $result = ValidationResult::invalid(4, [$error]);

        self::assertFalse($result->isValid());
        self::assertNull($result->enrolment);
        self::assertSame(4, $result->line);
        self::assertSame([$error], $result->errors);
        self::assertSame(ReasonCode::InvalidEmail, $result->primaryReason());
    }

    public function testInvalidResultRequiresAnError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ValidationResult::invalid(1, []);
    }
}
