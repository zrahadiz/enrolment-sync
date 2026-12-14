<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Database\EnrolmentSnapshotReader;
use InvalidArgumentException;

final class EnrolmentSnapshotReaderTest extends DatabaseTestCase
{
    public function testReadsExistingAndMissingIdentitiesInRequestOrder(): void
    {
        $this->connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $suffix = bin2hex(random_bytes(8));
        $email = 'person-' . $suffix . '@example.com';
        $course = 'course-' . $suffix;
        $personStatement = $this->connection->prepare(
            "INSERT INTO people (email, first_name, last_name, source_updated_at)
             VALUES (?, 'First', 'Last', '2026-01-01T00:00:00Z') RETURNING id"
        );
        $personStatement->execute([$email]);
        $personId = (int) $personStatement->fetchColumn();
        $courseStatement = $this->connection->prepare('INSERT INTO courses (course_code) VALUES (?) RETURNING id');
        $courseStatement->execute([$course]);
        $courseId = (int) $courseStatement->fetchColumn();
        $enrolmentStatement = $this->connection->prepare(
            "INSERT INTO enrolments (person_id, course_id, role, status, starts_at, ends_at, source_updated_at)
             VALUES (?, ?, 'student', 'active', '2026-01-01T00:00:00Z', '2026-12-01T00:00:00Z',
                 '2026-02-01T00:00:00Z')"
        );
        $enrolmentStatement->execute([$personId, $courseId]);

        $reader = new EnrolmentSnapshotReader($this->connection);
        $rows = $reader->find([
            ['email' => $email, 'course_code' => $course],
            ['email' => $email, 'course_code' => 'missing'],
            ['email' => "' OR TRUE --", 'course_code' => $course],
            ['email' => $email, 'course_code' => $course],
        ]);

        self::assertCount(4, $rows);
        self::assertSame([0, 1, 2, 3], array_map(static fn ($row) => (int) $row['position'], $rows));
        self::assertSame($personId, (int) $rows[0]['person_id']);
        self::assertSame('First', $rows[0]['first_name']);
        self::assertSame('student', $rows[0]['role']);
        self::assertNotNull($rows[0]['enrolment_id']);
        self::assertSame($personId, (int) $rows[1]['person_id']);
        self::assertNull($rows[1]['enrolment_id']);
        self::assertNull($rows[2]['person_id']);
        self::assertSame($rows[0]['enrolment_id'], $rows[3]['enrolment_id']);
        self::assertSame([], $reader->find([]));
    }

    public function testRequiresRepeatableRead(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new EnrolmentSnapshotReader($this->connection);
    }

    public function testRejectsTooManyIdentities(): void
    {
        $this->connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $reader = new EnrolmentSnapshotReader($this->connection);
        $this->expectException(InvalidArgumentException::class);
        $reader->find(array_fill(0, 101, ['email' => 'a@example.com', 'course_code' => 'A']));
    }

    public function testRejectsLookupAfterTransactionEnds(): void
    {
        $this->connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $reader = new EnrolmentSnapshotReader($this->connection);
        $this->connection->rollBack();
        $this->expectException(InvalidArgumentException::class);
        $reader->find([]);
    }

    public function testRejectsLargeMultiIdentityBatch(): void
    {
        $this->connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $reader = new EnrolmentSnapshotReader($this->connection);
        $this->expectException(InvalidArgumentException::class);
        $reader->find(array_fill(0, 2, ['email' => 'a@example.com', 'course_code' => str_repeat('a', 140000)]));
    }
}
