<?php

declare(strict_types=1);

namespace App\Csv;

use Generator;
use InvalidArgumentException;

final readonly class CsvReader
{
    private const REQUIRED_COLUMNS = [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];

    public function __construct(private int $maxRecordBytes = 1048576)
    {
        if ($maxRecordBytes < 1) {
            throw new InvalidArgumentException('Maximum CSV record size must be positive.');
        }
    }

    /**
     * @return Generator<int, CsvRow>
     */
    public function read(string $path): Generator
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new CsvReadException('CSV file is missing or unreadable.');
        }

        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new CsvReadException('CSV file could not be opened.');
        }

        try {
            $prefix = fread($stream, 3);
            if ($prefix === false) {
                throw new CsvReadException('CSV file could not be read.');
            }

            $bomBytes = $prefix === "\xEF\xBB\xBF" ? 3 : 0;
            if ($bomBytes === 0 && fseek($stream, 0) !== 0) {
                throw new CsvReadException('CSV file could not be read.');
            }

            $rawHeader = $this->readRecord($stream, 0, $bomBytes);
            if ($rawHeader === null || $rawHeader === '') {
                throw new CsvReadException('CSV header is empty.');
            }

            try {
                $header = new CsvHeader(str_getcsv($rawHeader, ',', '"', ''));
            } catch (InvalidArgumentException $exception) {
                throw new CsvReadException('CSV header contains duplicate columns.', 0, $exception);
            }

            foreach (self::REQUIRED_COLUMNS as $column) {
                if ($header->indexOf($column) === null) {
                    throw new CsvReadException('CSV header is missing required columns.');
                }
            }

            $line = 1;
            while (($record = $this->readRecord($stream, $line)) !== null) {
                if (trim($record, " \t") === '') {
                    yield new CsvRow($header, $line, $record === '' ? [] : [$record], true);
                } else {
                    $values = str_getcsv($record, ',', '"', '');
                    if (count($values) !== count($header->columns)) {
                        throw new CsvReadException("CSV data record {$line} has an incorrect column count.");
                    }
                    yield new CsvRow($header, $line, $values);
                }
                $line++;
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * Read one logical record without its terminator. The header is record 0.
     *
     * @param resource $stream
     */
    private function readRecord($stream, int $line, int $initialBytes = 0): ?string
    {
        $record = '';
        $bytes = $initialBytes;
        $state = 'start';

        if ($bytes > $this->maxRecordBytes) {
            throw $this->sizeException($line);
        }

        while (($byte = fgetc($stream)) !== false) {
            if (++$bytes > $this->maxRecordBytes) {
                throw $this->sizeException($line);
            }

            if ($state !== 'quoted' && ($byte === "\n" || $byte === "\r")) {
                if ($byte === "\r") {
                    $next = fgetc($stream);
                    if ($next !== "\n") {
                        throw new CsvReadException("Malformed CSV at record {$line}: expected LF after CR.");
                    }
                    if (++$bytes > $this->maxRecordBytes) {
                        throw $this->sizeException($line);
                    }
                }
                return $record;
            }

            if ($state === 'quoted') {
                if ($byte === '"') {
                    $state = 'closed';
                }
            } elseif ($state === 'closed') {
                if ($byte === '"') {
                    $state = 'quoted';
                } elseif ($byte === ',') {
                    $state = 'start';
                } else {
                    throw new CsvReadException("Malformed CSV quoting at record {$line}.");
                }
            } elseif ($byte === ',') {
                $state = 'start';
            } elseif ($byte === '"') {
                if ($state !== 'start') {
                    throw new CsvReadException("Malformed CSV quoting at record {$line}.");
                }
                $state = 'quoted';
            } else {
                $state = 'unquoted';
            }

            $record .= $byte;
        }

        if (!feof($stream)) {
            throw new CsvReadException("Could not read CSV record {$line}.");
        }
        if ($state === 'quoted') {
            throw new CsvReadException("Unclosed CSV quote at record {$line}.");
        }

        return $bytes === $initialBytes ? null : $record;
    }

    private function sizeException(int $line): CsvReadException
    {
        return new CsvReadException("CSV record {$line} exceeds the maximum size of {$this->maxRecordBytes} bytes.");
    }
}
