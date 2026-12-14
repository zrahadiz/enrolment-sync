<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class DatabaseConstraintsTest extends DatabaseTestCase
{
    public function testRejectsDuplicatePersonEmail(): void
    {
        $this->createPerson('john@example.com');

        $this->expectException(PDOException::class);
        $this->expectExceptionCode(23505);

        $this->createPerson('john@example.com');
    }

    public function testRejectsDuplicateCourseCode(): void
    {
        $this->createCourse('CS101');

        $this->expectException(PDOException::class);
        $this->expectExceptionCode(23505);

        $this->createCourse('CS101');
    }

    public function testRejectsDuplicateEnrolment(): void
    {
        $personId = $this->createPerson();
        $courseId = $this->createCourse();

        $this->createEnrolment(
            $personId,
            $courseId,
        );

        $this->expectException(PDOException::class);
        $this->expectExceptionCode(23505);

        $this->createEnrolment(
            $personId,
            $courseId,
            role: 'teacher',
        );
    }

    public function testPersonCanJoinMultipleCourses(): void
    {
        $personId = $this->createPerson();

        $firstCourseId = $this->createCourse('CS101');
        $secondCourseId = $this->createCourse('CS102');

        $firstId = $this->createEnrolment(
            $personId,
            $firstCourseId,
        );

        $secondId = $this->createEnrolment(
            $personId,
            $secondCourseId,
        );

        self::assertNotSame($firstId, $secondId);
    }

    public function testCourseCanContainMultiplePeople(): void
    {
        $courseId = $this->createCourse();

        $firstPersonId = $this->createPerson(
            'john@example.com'
        );

        $secondPersonId = $this->createPerson(
            'jane@example.com'
        );

        $firstId = $this->createEnrolment(
            $firstPersonId,
            $courseId,
        );

        $secondId = $this->createEnrolment(
            $secondPersonId,
            $courseId,
        );

        self::assertNotSame($firstId, $secondId);
    }

    public function testRejectsUnknownPerson(): void
    {
        $courseId = $this->createCourse();

        $this->expectException(PDOException::class);
        $this->expectExceptionCode(23503);

        $this->createEnrolment(
            -1,
            $courseId,
        );
    }

    public function testRejectsUnknownCourse(): void
    {
        $personId = $this->createPerson();

        $this->expectException(PDOException::class);
        $this->expectExceptionCode(23503);

        $this->createEnrolment(
            $personId,
            -1,
        );
    }

    #[DataProvider('validRoles')]
    public function testAcceptsValidRole(string $role): void
    {
        $id = $this->createEnrolment(
            $this->createPerson(),
            $this->createCourse(),
            role: $role,
        );

        self::assertGreaterThan(0, $id);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validRoles(): array
    {
        return [
            'student' => ['student'],
            'teacher' => ['teacher'],
            'assistant' => ['assistant'],
        ];
    }

    public function testRejectsInvalidRole(): void
    {
        $personId = $this->createPerson();
        $courseId = $this->createCourse();

        $this->expectException(PDOException::class);
        $this->expectExceptionCode(23514);

        $this->createEnrolment(
            $personId,
            $courseId,
            role: 'administrator',
        );
    }

    #[DataProvider('validStatuses')]
    public function testAcceptsValidStatus(string $status): void
    {
        $id = $this->createEnrolment(
            $this->createPerson(),
            $this->createCourse(),
            status: $status,
        );

        self::assertGreaterThan(0, $id);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validStatuses(): array
    {
        return [
            'active' => ['active'],
            'suspended' => ['suspended'],
        ];
    }

    public function testRejectsInvalidStatus(): void
    {
        $personId = $this->createPerson();
        $courseId = $this->createCourse();

        $this->expectException(PDOException::class);
        $this->expectExceptionCode(23514);

        $this->createEnrolment(
            $personId,
            $courseId,
            status: 'deleted',
        );
    }

    public function testRejectsEndDateBeforeStartDate(): void
    {
        $personId = $this->createPerson();
        $courseId = $this->createCourse();

        $this->expectException(PDOException::class);
        $this->expectExceptionCode(23514);

        $this->createEnrolment(
            $personId,
            $courseId,
            startsAt: '2026-02-01T00:00:00+00:00',
            endsAt: '2026-01-01T00:00:00+00:00',
        );
    }

    public function testAcceptsEqualStartAndEndDates(): void
    {
        $id = $this->createEnrolment(
            $this->createPerson(),
            $this->createCourse(),
            startsAt: '2026-01-01T00:00:00+00:00',
            endsAt: '2026-01-01T00:00:00+00:00',
        );

        self::assertGreaterThan(0, $id);
    }

    private function createPerson(
        string $email = 'john@example.com',
    ): int {
        $statement = $this->connection->prepare(
            'INSERT INTO people (
                email,
                first_name,
                last_name,
                source_updated_at
            ) VALUES (
                :email,
                :first_name,
                :last_name,
                :source_updated_at
            )
            RETURNING id'
        );

        if ($statement === false) {
            throw new RuntimeException(
                'Could not prepare person insert.'
            );
        }

        $statement->execute([
            'email' => $email,
            'first_name' => 'John',
            'last_name' => 'Smith',
            'source_updated_at' => '2026-01-01T00:00:00+00:00',
        ]);

        return (int) $statement->fetchColumn();
    }

    private function createCourse(
        string $courseCode = 'CS101',
    ): int {
        $statement = $this->connection->prepare(
            'INSERT INTO courses (course_code)
             VALUES (:course_code)
             RETURNING id'
        );

        if ($statement === false) {
            throw new RuntimeException(
                'Could not prepare course insert.'
            );
        }

        $statement->execute([
            'course_code' => $courseCode,
        ]);

        return (int) $statement->fetchColumn();
    }

    private function createEnrolment(
        int $personId,
        int $courseId,
        string $role = 'student',
        string $status = 'active',
        string $startsAt = '2026-01-01T00:00:00+00:00',
        string $endsAt = '2026-12-31T00:00:00+00:00',
    ): int {
        $statement = $this->connection->prepare(
            'INSERT INTO enrolments (
                person_id,
                course_id,
                role,
                status,
                starts_at,
                ends_at,
                source_updated_at
            ) VALUES (
                :person_id,
                :course_id,
                :role,
                :status,
                :starts_at,
                :ends_at,
                :source_updated_at
            )
            RETURNING id'
        );

        if ($statement === false) {
            throw new RuntimeException(
                'Could not prepare enrolment insert.'
            );
        }

        $statement->execute([
            'person_id' => $personId,
            'course_id' => $courseId,
            'role' => $role,
            'status' => $status,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'source_updated_at' => '2026-01-01T00:00:00+00:00',
        ]);

        return (int) $statement->fetchColumn();
    }
}
