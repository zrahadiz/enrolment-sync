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
    public function __construct(
        private PDO $connection,
        private RawRowCodec $codec = new RawRowCodec(),
        private RejectFieldEncoder $fieldEncoder = new RejectFieldEncoder(),
    ) {
    }

    public function write(int $jobId, StreamInterface $output): void
    {
        $statement = $this->connection->prepare(
            'SELECT line_number, raw_data FROM import_rows WHERE import_job_id = ? ORDER BY line_number LIMIT 1'
        );
        $statement->execute([$jobId]);
        $first = $statement->fetch(PDO::FETCH_ASSOC);
        $headerFields = ['values' => [], 'encoded' => [], 'escaped' => []];
        $reasonHeader = 'reason';
        if ($first !== false) {
            if (!is_string($first['raw_data'])) {
                throw new RuntimeException('Invalid staged raw data.');
            }
            $row = $this->codec->decode((int) $first['line_number'], $first['raw_data']);
            $headerFields = $this->fieldEncoder->values($row->header->columns);
            $existing = array_fill_keys($row->header->columns, true);
            if (isset($existing[$reasonHeader])) {
                $reasonHeader = 'reject_reason';
                $suffix = 2;
                while (isset($existing[$reasonHeader])) {
                    $reasonHeader = 'reject_reason_' . $suffix++;
                }
            }
        }

        $buffer = fopen('php://temp/maxmemory:2097152', 'w+b');
        if ($buffer === false) {
            throw new RuntimeException('Could not create CSV export buffer.');
        }
        try {
            $this->writeRow($output, $buffer, [...$headerFields['values'], $reasonHeader]);
            foreach ($this->rows($jobId) as $stored) {
                if (!is_string($stored['raw_data']) || !is_string($stored['validation_errors'])) {
                    throw new RuntimeException('Invalid staged reject.');
                }
                $raw = $this->codec->decode((int) $stored['line_number'], $stored['raw_data']);
                $fields = $this->fieldEncoder->values($raw->values);
                $values = array_pad($fields['values'], count($headerFields['values']), '');
                $values[] = $this->rejectionReason($stored, $raw->isBlank, $fields, $headerFields);
                $this->writeRow($output, $buffer, $values);
            }
        } finally {
            fclose($buffer);
        }
    }

    /**
     * @param array<string, mixed> $stored
     * @param array{values: list<string>, encoded: list<int>, escaped: list<int>} $fields
     * @param array{values: list<string>, encoded: list<int>, escaped: list<int>} $headers
     */
    private function rejectionReason(array $stored, bool $blank, array $fields, array $headers): string
    {
        $code = (string) $stored['reason'];
        $description = match ($code) {
            'invalid_email' => 'Invalid email address',
            'missing_field' => 'Missing or invalid field',
            'bad_date' => 'Invalid or ambiguous date',
            'ends_before_start' => 'End date is before start',
            'role_conflict_in_file' => 'Conflicting roles in file',
            'stale_source' => 'Source data is stale or differs at the same timestamp',
            'duplicate_in_file' => 'Duplicate in file',
            default => $code,
        };
        $parts = ['Record ' . (int) $stored['line_number'] . ': ' . $description . ' (' . $code . ')'];
        if ($blank) {
            $parts[] = 'Blank record';
        }
        $errors = json_decode((string) $stored['validation_errors'], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($errors)) {
            throw new RuntimeException('Invalid staged validation errors.');
        }
        foreach ($errors as $error) {
            if (is_array($error) && is_string($error['field'] ?? null) && is_string($error['message'] ?? null)) {
                $parts[] = $error['field'] . ': ' . $error['message'];
            }
        }
        if (is_string($stored['explanation']) && $stored['explanation'] !== '') {
            $parts[] = $stored['explanation'];
        }
        foreach (['encoded' => 'base64', 'escaped' => 'spreadsheet-escaped'] as $key => $label) {
            if ($fields[$key] !== []) {
                $parts[] = $label . ' input columns: ' . implode(',', $fields[$key]);
            }
            if ($headers[$key] !== []) {
                $parts[] = $label . ' header columns: ' . implode(',', $headers[$key]);
            }
        }
        return implode('; ', $parts);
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
