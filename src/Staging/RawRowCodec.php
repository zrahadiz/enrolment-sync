<?php

declare(strict_types=1);

namespace App\Staging;

use App\Csv\CsvHeader;
use App\Csv\CsvRow;
use InvalidArgumentException;
use JsonException;

final class RawRowCodec
{
    /** @throws JsonException */
    public function encode(CsvRow $row): string
    {
        return json_encode([
            'format' => 'base64-v1',
            'columns' => array_map(base64_encode(...), $row->header->columns),
            'values' => array_map(base64_encode(...), $row->values),
            'blank' => $row->isBlank,
        ], JSON_THROW_ON_ERROR);
    }

    /** @throws JsonException */
    public function decode(int $line, string $json): CsvRow
    {
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (
            !is_array($data)
            || ($data['format'] ?? null) !== 'base64-v1'
            || !is_array($data['columns'] ?? null)
            || !is_array($data['values'] ?? null)
            || !is_bool($data['blank'] ?? null)
        ) {
            throw new InvalidArgumentException('Invalid staged raw row.');
        }

        return new CsvRow(
            new CsvHeader($this->decodeList($data['columns'])),
            $line,
            $this->decodeList($data['values']),
            $data['blank'],
        );
    }

    /**
     * @param array<mixed> $items
     * @return list<string>
     */
    private function decodeList(array $items): array
    {
        if (!array_is_list($items)) {
            throw new InvalidArgumentException('Invalid staged raw row.');
        }

        $decoded = [];
        foreach ($items as $item) {
            if (!is_string($item) || ($value = base64_decode($item, true)) === false) {
                throw new InvalidArgumentException('Invalid staged raw row.');
            }
            $decoded[] = $value;
        }

        return $decoded;
    }
}
