<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;

final readonly class NormalisedEnrolment
{
    public function __construct(
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $courseCode,
        public string $role,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public string $status,
        public DateTimeImmutable $sourceUpdatedAt,
    ) {
    }
}
