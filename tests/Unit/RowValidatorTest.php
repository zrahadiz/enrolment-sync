<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Csv\CsvHeader;
use App\Csv\CsvReader;
use App\Csv\CsvRow;
use App\Domain\ReasonCode;
use App\Validation\RowValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RowValidatorTest extends TestCase
{
    /** @var array<string, string> */
    private const VALID = [
        'email' => ' USER@Example.com ',
        'first_name' => " Jose\u{0301} ",
        'last_name' => ' Smith ',
        'course_code' => ' Cs101 ',
        'role' => ' STUDENT ',
        'starts_at' => '2026-01-01T12:00:00',
        'ends_at' => '2026-07-01T12:00:00',
        'status' => ' ACTIVE ',
        'source_updated_at' => '2026-02-01T12:00:00',
    ];

    public function testValidRowReturnsNormalisedEnrolment(): void
    {
        $result = (new RowValidator())->validate($this->row());

        self::assertTrue($result->isValid());
        self::assertSame(3, $result->line);
        self::assertSame(ReasonCode::Ok, $result->primaryReason());
        self::assertSame([], $result->errors);
        self::assertNotNull($result->enrolment);
        self::assertSame('user@example.com', $result->enrolment->email);
        self::assertSame('José', $result->enrolment->firstName);
        self::assertSame('Smith', $result->enrolment->lastName);
        self::assertSame('Cs101', $result->enrolment->courseCode);
        self::assertSame('student', $result->enrolment->role);
        self::assertSame('active', $result->enrolment->status);
        self::assertSame('2025-12-31T23:00:00+00:00', $result->enrolment->startsAt->format(DATE_ATOM));
        self::assertSame('2026-07-01T00:00:00+00:00', $result->enrolment->endsAt->format(DATE_ATOM));
    }

    public function testReportsAllProblemsWithDeterministicPrecedence(): void
    {
        $result = (new RowValidator())->validate($this->row([
            'email' => 'invalid',
            'first_name' => '',
            'role' => 'admin',
            'status' => 'unknown',
            'source_updated_at' => 'invalid',
            'starts_at' => '2026-07-02T12:00:00',
            'ends_at' => '2026-07-01T12:00:00',
        ]));

        self::assertFalse($result->isValid());
        self::assertNull($result->enrolment);
        self::assertSame(ReasonCode::MissingField, $result->primaryReason());
        self::assertSame(
            ['first_name', 'role', 'status', 'email', 'source_updated_at', 'ends_at'],
            array_map(static fn ($error) => $error->field, $result->errors),
        );
        self::assertSame(
            ['missing_field', 'missing_field', 'missing_field', 'invalid_email', 'bad_date', 'ends_before_start'],
            array_map(static fn ($error) => $error->reason->value, $result->errors),
        );
    }

    public function testBlankRowReportsRequiredFields(): void
    {
        $row = new CsvRow(new CsvHeader(array_keys(self::VALID)), 9, [], true);
        $result = (new RowValidator())->validate($row);

        self::assertSame(9, $result->line);
        self::assertSame(ReasonCode::MissingField, $result->primaryReason());
        self::assertCount(9, $result->errors);
    }

    public function testRejectsInvalidTextAndDoesNotIncludeRawValueInErrors(): void
    {
        $result = (new RowValidator())->validate($this->row([
            'first_name' => "private\xFF",
            'course_code' => "ABC\0secret",
        ]));

        self::assertSame(ReasonCode::MissingField, $result->primaryReason());
        self::assertCount(2, $result->errors);
        self::assertSame('Field contains invalid text.', $result->errors[0]->message);
        self::assertSame('Field contains invalid text.', $result->errors[1]->message);
    }

    public function testInvalidDateDoesNotProduceDateRangeError(): void
    {
        $result = (new RowValidator())->validate($this->row([
            'starts_at' => '2026-09-27T02:30:00',
            'ends_at' => '2026-04-05T02:30:00',
        ]));

        self::assertSame(ReasonCode::BadDate, $result->primaryReason());
        self::assertCount(2, $result->errors);
    }

    public function testEqualStartAndEndAreValid(): void
    {
        $result = (new RowValidator())->validate($this->row(['ends_at' => self::VALID['starts_at']]));
        self::assertTrue($result->isValid());
    }

    #[DataProvider('allowedRolesAndStatuses')]
    public function testAcceptsAllowedRolesAndStatuses(string $role, string $status): void
    {
        $result = (new RowValidator())->validate($this->row(['role' => $role, 'status' => $status]));
        self::assertTrue($result->isValid());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function allowedRolesAndStatuses(): array
    {
        return [
            'student and active' => ['student', 'active'],
            'teacher and suspended' => ['TEACHER', ' Suspended '],
            'assistant and active' => [' assistant ', 'active'],
        ];
    }

    public function testInvalidEmailTakesPrecedenceOverBadDate(): void
    {
        $result = (new RowValidator())->validate($this->row([
            'email' => 'not-an-email',
            'starts_at' => '2026-02-30T12:00:00',
        ]));

        self::assertSame(ReasonCode::InvalidEmail, $result->primaryReason());
        self::assertCount(2, $result->errors);
    }

    public function testSampleValidationDoesNotPerformFileLevelConflictChecks(): void
    {
        $valid = 0;
        $invalid = [];
        $validator = new RowValidator();
        foreach ((new CsvReader())->read(dirname(__DIR__, 2) . '/sample/enrolments_sample.csv') as $row) {
            $result = $validator->validate($row);
            if ($result->isValid()) {
                $valid++;
            } else {
                $invalid[$row->line] = $result->primaryReason();
            }
        }

        self::assertSame(34, $valid);
        self::assertSame([5 => ReasonCode::InvalidEmail, 10 => ReasonCode::MissingField], $invalid);
    }

    /**
     * @param array<string, string> $changes
     */
    private function row(array $changes = []): CsvRow
    {
        $values = array_replace(self::VALID, $changes);
        return new CsvRow(new CsvHeader(array_keys($values)), 3, array_values($values));
    }
}
