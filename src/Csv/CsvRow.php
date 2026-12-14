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
        public bool $isBlank = false,
    ) {
        if ($line < 1) {
            throw new InvalidArgumentException('CSV data record number must be positive.');
        }

        if ($isBlank) {
            if (count($values) > 1 || (count($values) === 1 && trim($values[0], " \t") !== '')) {
                throw new InvalidArgumentException('A blank CSV row may only contain whitespace.');
            }

            return;
        }

        if (count($values) !== count($header->columns)) {
            throw new InvalidArgumentException('CSV row and header column counts must match.');
        }
    }

    public function value(string $column): ?string
    {
        if ($this->isBlank) {
            return null;
        }

        $index = $this->header->indexOf($column);

        return $index === null ? null : $this->values[$index];
    }
}
