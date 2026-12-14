<?php

declare(strict_types=1);

namespace App\Csv;

use InvalidArgumentException;

final readonly class CsvRow
{
    /**
     * @param list<string> $values Raw values in header order.
     */
    public function __construct(
        public CsvHeader $header,
        public int $line,
        public array $values,
    ) {
        if ($line < 1) {
            throw new InvalidArgumentException('CSV data record number must be positive.');
        }

        if (count($values) !== count($header->columns)) {
            throw new InvalidArgumentException('CSV row and header column counts must match.');
        }
    }

    public function value(string $column): ?string
    {
        $index = $this->header->indexOf($column);

        return $index === null ? null : $this->values[$index];
    }
}
