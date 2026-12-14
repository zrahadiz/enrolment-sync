<?php

declare(strict_types=1);

namespace App\Csv;

use InvalidArgumentException;

final readonly class CsvHeader
{
    /**
     * @param list<string> $columns
     */
    public function __construct(public array $columns)
    {
        if (count($columns) !== count(array_unique($columns, SORT_STRING))) {
            throw new InvalidArgumentException('CSV header contains duplicate columns.');
        }
    }

    public function indexOf(string $column): ?int
    {
        $index = array_search($column, $this->columns, true);

        return $index === false ? null : $index;
    }
}
