<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\RejectFieldEncoder;
use PHPUnit\Framework\TestCase;

final class RejectFieldEncoderTest extends TestCase
{
    public function testHeadersPreserveTextAndEncodeInvalidBytes(): void
    {
        $encoder = new RejectFieldEncoder();

        $result = $encoder->values(['email', '=header', "bad\xFF", "nul\0"]);
        self::assertSame(
            ['email', "'=header", base64_encode("bad\xFF"), base64_encode("nul\0")],
            $result['values'],
        );
        self::assertSame([3, 4], $result['encoded']);
        self::assertSame([2], $result['escaped']);
    }

    public function testValuesCanBeRecoveredAfterEncodingAndFormulaEscaping(): void
    {
        $encoder = new RejectFieldEncoder();
        $input = ['plain', ' =1+2', "\xF8", "\0A", "\ttext", 'x+2'];
        $result = $encoder->values($input);

        self::assertSame(['plain', "' =1+2", "'+A==", 'AEE=', "'\ttext", 'x+2'], $result['values']);
        self::assertSame([3, 4], $result['encoded']);
        self::assertSame([2, 3, 5], $result['escaped']);
        foreach ($result['values'] as $index => $value) {
            $position = $index + 1;
            if (in_array($position, $result['escaped'], true)) {
                $value = substr($value, 1);
            }
            if (in_array($position, $result['encoded'], true)) {
                $value = base64_decode($value, true);
            }
            self::assertSame($input[$index], $value);
        }
    }

    public function testBlankRecordsAndSafeExplanationsNeedNoSpecialValues(): void
    {
        $encoder = new RejectFieldEncoder();

        self::assertSame(['values' => [], 'encoded' => [], 'escaped' => []], $encoder->values([]));
        self::assertSame(['ordinary explanation', false], $encoder->spreadsheetSafe('ordinary explanation'));
        self::assertSame(["'@formula", true], $encoder->spreadsheetSafe('@formula'));
    }
}
