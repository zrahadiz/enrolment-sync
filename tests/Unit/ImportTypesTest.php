<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\ImportAction;
use App\Domain\NormalisedEnrolment;
use App\Domain\ReasonCode;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class ImportTypesTest extends TestCase
{
    public function testPublicActionAndReasonValues(): void
    {
        self::assertSame(
            ['create', 'update', 'unchanged', 'skip', 'conflict'],
            array_column(ImportAction::cases(), 'value'),
        );
        self::assertSame(
            [
                'ok', 'invalid_email', 'missing_field', 'bad_date', 'ends_before_start',
                'role_conflict_in_file', 'stale_source', 'duplicate_in_file',
            ],
            array_column(ReasonCode::cases(), 'value'),
        );
    }

    public function testEnrolmentRetainsSuppliedValues(): void
    {
        $startsAt = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $endsAt = new DateTimeImmutable('2026-12-31T00:00:00+00:00');
        $updatedAt = new DateTimeImmutable('2025-12-01T00:00:00+00:00');
        $enrolment = new NormalisedEnrolment(
            'person@example.com',
            'First',
            'Last',
            'CS101',
            'student',
            $startsAt,
            $endsAt,
            'active',
            $updatedAt,
        );

        self::assertSame('person@example.com', $enrolment->email);
        self::assertSame('CS101', $enrolment->courseCode);
        self::assertSame($startsAt, $enrolment->startsAt);
        self::assertSame($endsAt, $enrolment->endsAt);
        self::assertSame($updatedAt, $enrolment->sourceUpdatedAt);
    }
}
