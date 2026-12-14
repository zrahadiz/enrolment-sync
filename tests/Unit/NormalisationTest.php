<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Normalisation\EmailNormaliser;
use App\Normalisation\CourseCodeNormaliser;
use App\Normalisation\NameNormaliser;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NormalisationTest extends TestCase
{
    public function testEmailIsTrimmedAndLowercased(): void
    {
        self::assertSame(
            'user@example.com',
            (new EmailNormaliser())->normalise(" \tUSER@Example.COM\n"),
        );
    }

    public function testNameUsesNfcAndCollapsesUnicodeWhitespace(): void
    {
        self::assertSame(
            "José Smith",
            (new NameNormaliser())->normalise(" \tJose\u{0301}\u{00A0}  Smith\n"),
        );
    }

    public function testNamesPreserveCaseAndEmptyValues(): void
    {
        $normaliser = new NameNormaliser();
        self::assertSame('McDonald', $normaliser->normalise('McDonald'));
        self::assertSame('', $normaliser->normalise(" \t\n"));
    }

    public function testCourseCodeIsTrimmedWithoutChangingCase(): void
    {
        self::assertSame('Cs101', (new CourseCodeNormaliser())->normalise(" \tCs101\n"));
    }

    public function testCourseCodeRejectsInvalidUtf8(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new CourseCodeNormaliser())->normalise("CS\xFF");
    }

    public function testEmailRejectsInvalidUtf8(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new EmailNormaliser())->normalise("bad\xFF@example.com");
    }

    public function testNameRejectsInvalidUtf8(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new NameNormaliser())->normalise("bad\xFF");
    }
}
