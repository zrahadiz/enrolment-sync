<?php

declare(strict_types=1);

namespace App\Validation;

use App\Domain\NormalisedEnrolment;
use App\Domain\ReasonCode;
use InvalidArgumentException;

final readonly class ValidationResult
{
    /**
     * @param list<ValidationError> $errors
     */
    private function __construct(
        public int $line,
        public ?NormalisedEnrolment $enrolment,
        public array $errors,
    ) {
    }

    public static function valid(int $line, NormalisedEnrolment $enrolment): self
    {
        return new self($line, $enrolment, []);
    }

    /**
     * @param list<ValidationError> $errors
     */
    public static function invalid(int $line, array $errors): self
    {
        if ($errors === []) {
            throw new InvalidArgumentException('An invalid result requires at least one error.');
        }

        return new self($line, null, $errors);
    }

    public function isValid(): bool
    {
        return $this->enrolment !== null;
    }

    public function primaryReason(): ReasonCode
    {
        return $this->errors[0]->reason ?? ReasonCode::Ok;
    }
}
