<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Diff\EnrolmentDiffCalculator;
use App\Domain\NormalisedEnrolment;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EnrolmentDiffCalculatorTest extends TestCase
{
    #[DataProvider('timestampCases')]
    public function testComparesTimestampAndEnrolmentValues(
        string $updatedAt,
        string $role,
        string $action,
        string $reason,
    ): void {
        $incoming = new NormalisedEnrolment(
            'a@example.com',
            'A',
            'Person',
            'Course',
            $role,
            new DateTimeImmutable('2026-02-01T00:00:00+00:00'),
            new DateTimeImmutable('2026-11-01T00:00:00+00:00'),
            'active',
            new DateTimeImmutable($updatedAt),
        );
        $snapshot = [
            'enrolment_id' => 1,
            'role' => 'student',
            'status' => 'active',
            'starts_at' => '2026-02-01 00:00:00+00',
            'ends_at' => '2026-11-01 00:00:00+00',
            'enrolment_updated_at' => '2026-06-01 00:00:00+00',
        ];
        $result = (new EnrolmentDiffCalculator())->calculate($incoming, $snapshot);
        self::assertSame($action, $result['action']);
        self::assertSame($reason, $result['reason']);
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function timestampCases(): array
    {
        return [
            'older' => ['2026-05-01T00:00:00+00:00', 'teacher', 'skip', 'stale_source'],
            'equal same' => ['2026-06-01T00:00:00+00:00', 'student', 'unchanged', 'ok'],
            'equal different' => ['2026-06-01T00:00:00+00:00', 'teacher', 'skip', 'stale_source'],
            'newer same values' => ['2026-07-01T00:00:00+00:00', 'student', 'update', 'ok'],
            'newer changed values' => ['2026-07-01T00:00:00+00:00', 'teacher', 'update', 'ok'],
        ];
    }
}
