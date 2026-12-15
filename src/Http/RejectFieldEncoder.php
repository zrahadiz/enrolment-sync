<?php

declare(strict_types=1);

namespace App\Http;

final readonly class RejectFieldEncoder
{
    /**
     * @param list<string> $columns
     * @return list<string>
     */
    public function headers(array $columns): array
    {
        $headers = [];
        foreach ($columns as $column) {
            $headers[] = $this->isText($column) ? 'input:' . $column : 'input_bytes:' . base64_encode($column);
        }
        return $headers;
    }

    /**
     * @param list<string> $input
     * @return array{values: list<string>, encoded: list<int>, escaped: list<int>}
     */
    public function values(array $input): array
    {
        $values = [];
        $encoded = [];
        $escaped = [];
        foreach ($input as $index => $value) {
            if (!$this->isText($value)) {
                $value = base64_encode($value);
                $encoded[] = $index + 1;
            }
            [$value, $wasEscaped] = $this->spreadsheetSafe($value);
            if ($wasEscaped) {
                $escaped[] = $index + 1;
            }
            $values[] = $value;
        }
        return ['values' => $values, 'encoded' => $encoded, 'escaped' => $escaped];
    }

    /** @return array{string, bool} */
    public function spreadsheetSafe(string $value): array
    {
        if (preg_match('/\A(?:[\s\p{Z}\p{C}]*[=+\-@]|[\t\r\n])/u', $value) === 1) {
            return ["'" . $value, true];
        }
        return [$value, false];
    }

    private function isText(string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8') && !str_contains($value, "\0");
    }
}
