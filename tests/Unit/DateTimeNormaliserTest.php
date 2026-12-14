<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Normalisation\DateTimeNormaliser;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DateTimeNormaliserTest extends TestCase
{
    #[DataProvider('validTimes')]
    public function testConvertsAucklandLocalTimeToUtc(string $input, string $expected): void
    {
        $result = (new DateTimeNormaliser())->normalise($input);

        self::assertSame($expected, $result->format('Y-m-d\TH:i:s.uP'));
        self::assertSame('UTC', $result->getTimezone()->getName());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function validTimes(): array
    {
        return [
            'summer' => ['2026-01-15T12:00:00', '2026-01-14T23:00:00.000000+00:00'],
            'winter' => ['2026-07-15T12:00:00', '2026-07-15T00:00:00.000000+00:00'],
            'fraction' => [' 2026-07-15T12:00:00.1234 ', '2026-07-15T00:00:00.123400+00:00'],
            'microseconds' => ['2024-02-29T12:00:00.123456', '2024-02-28T23:00:00.123456+00:00'],
            'before spring gap' => ['2026-09-27T01:59:59', '2026-09-26T13:59:59.000000+00:00'],
            'after spring gap' => ['2026-09-27T03:00:00', '2026-09-26T14:00:00.000000+00:00'],
            'before autumn fold' => ['2026-04-05T01:59:59', '2026-04-04T12:59:59.000000+00:00'],
            'after autumn fold' => ['2026-04-05T03:00:00', '2026-04-04T15:00:00.000000+00:00'],
        ];
    }

    #[DataProvider('invalidTimes')]
    public function testRejectsInvalidOrAmbiguousTimes(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new DateTimeNormaliser())->normalise($input);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidTimes(): array
    {
        return [
            'spring gap' => ['2026-09-27T02:30:00'],
            'autumn fold' => ['2026-04-05T02:30:00'],
            'invalid calendar date' => ['2026-02-29T10:00:00'],
            'rollover time' => ['2026-01-01T24:00:00'],
            'offset' => ['2026-01-01T12:00:00+13:00'],
            'UTC suffix' => ['2026-01-01T12:00:00Z'],
            'missing seconds' => ['2026-01-01T12:00'],
            'space separator' => ['2026-01-01 12:00:00'],
            'too many fraction digits' => ['2026-01-01T12:00:00.1234567'],
            'empty fraction' => ['2026-01-01T12:00:00.'],
            'year zero' => ['0000-01-01T12:00:00'],
        ];
    }
}
