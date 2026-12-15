<?php

declare(strict_types=1);

namespace App\Http;

use App\Staging\RawRowCodec;
use Generator;
use PDO;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final readonly class RejectCsvExporter
{
    public function __construct(private PDO $connection, private RawRowCodec $codec = new RawRowCodec())
    {
    }

    public function write(int $jobId, StreamInterface $output): void
    {
        $statement = $this->connection->prepare(
            'SELECT line_number, raw_data FROM import_rows WHERE import_job_id = ? ORDER BY line_number LIMIT 1'
        );
        $statement->execute([$jobId]);
        $first = $statement->fetch(PDO::FETCH_ASSOC);
        $headers = [];
        if ($first !== false) {
            if (!is_string($first['raw_data'])) {
                throw new RuntimeException('Invalid staged raw data.');
            }
            $row = $this->codec->decode((int) $first['line_number'], $first['raw_data']);
            foreach ($row->header->columns as $column) {
                $headers[] = $this->isText($column) ? 'input:' . $column : 'input_bytes:' . base64_encode($column);
            }
        }

        $buffer = fopen('php://temp/maxmemory:2097152', 'w+b');
        if ($buffer === false) {
            throw new RuntimeException('Could not create CSV export buffer.');
        }
        try {
            $this->writeRow($output, $buffer, array_merge([
                'line', 'action', 'reason', 'validation_errors', 'explanation', 'is_blank',
                'encoded_fields', 'escaped_fields',
            ], $headers));
            foreach ($this->rows($jobId) as $stored) {
                if (!is_string($stored['raw_data']) || !is_string($stored['validation_errors'])) {
                    throw new RuntimeException('Invalid staged reject.');
                }
                $raw = $this->codec->decode((int) $stored['line_number'], $stored['raw_data']);
                $values = [];
                $encoded = [];
                $escaped = [];
                foreach ($raw->values as $index => $value) {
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
                $explanation = is_string($stored['explanation']) ? $stored['explanation'] : '';
                [$explanation] = $this->spreadsheetSafe($explanation);
                $this->writeRow($output, $buffer, array_merge([
                    (string) $raw->line,
                    (string) $stored['action'],
                    (string) $stored['reason'],
                    $stored['validation_errors'],
                    $explanation,
                    $raw->isBlank ? 'true' : 'false',
                    json_encode($encoded, JSON_THROW_ON_ERROR),
                    json_encode($escaped, JSON_THROW_ON_ERROR),
                ], $values));
            }
        } finally {
            fclose($buffer);
        }
    }

    /** @return Generator<int, array<string, mixed>> */
    private function rows(int $jobId): Generator
    {
        $lastLine = 0;
        do {
            $statement = $this->connection->prepare(
                "SELECT line_number, action, reason, raw_data, validation_errors,
                    change_details->>'explanation' AS explanation
                 FROM import_rows WHERE import_job_id = ? AND action IN ('skip', 'conflict')
                    AND line_number > ? ORDER BY line_number LIMIT 5"
            );
            $statement->execute([$jobId, $lastLine]);
            $count = 0;
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                $lastLine = (int) $row['line_number'];
                $count++;
                yield $row;
            }
            $statement->closeCursor();
        } while ($count === 5);
    }

    private function isText(string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8') && !str_contains($value, "\0");
    }

    /** @return array{string, bool} */
    private function spreadsheetSafe(string $value): array
    {
        if (preg_match('/\A(?:[\s\p{Z}\p{C}]*[=+\-@]|[\t\r\n])/u', $value) === 1) {
            return ["'" . $value, true];
        }
        return [$value, false];
    }

    /**
     * @param resource $buffer
     * @param list<string> $values
     */
    private function writeRow(StreamInterface $output, $buffer, array $values): void
    {
        if (!ftruncate($buffer, 0) || !rewind($buffer) || fputcsv($buffer, $values, ',', '"', '', "\r\n") === false) {
            throw new RuntimeException('Could not encode reject CSV.');
        }
        if (!rewind($buffer)) {
            throw new RuntimeException('Could not read reject CSV buffer.');
        }
        while (!feof($buffer)) {
            $chunk = fread($buffer, 65536);
            if ($chunk === false || ($chunk === '' && !feof($buffer))) {
                throw new RuntimeException('Could not read reject CSV buffer.');
            }
            while ($chunk !== '') {
                $written = $output->write($chunk);
                if ($written <= 0) {
                    throw new RuntimeException('Could not write reject CSV.');
                }
                $chunk = substr($chunk, $written);
            }
        }
    }
}
