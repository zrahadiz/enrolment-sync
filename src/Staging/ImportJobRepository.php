<?php

declare(strict_types=1);

namespace App\Staging;

use InvalidArgumentException;
use PDO;
use RuntimeException;

final readonly class ImportJobRepository
{
    public function __construct(private PDO $connection)
    {
    }

    public function create(string $filename, string $sha256): int
    {
        if (
            $filename === '' || !mb_check_encoding($filename, 'UTF-8') || str_contains($filename, "\0")
            || preg_match('/\A[a-f0-9]{64}\z/D', $sha256) !== 1
        ) {
            throw new InvalidArgumentException('Invalid import job metadata.');
        }

        $statement = $this->connection->prepare(
            'INSERT INTO import_jobs (filename, file_hash) VALUES (?, ?) RETURNING id'
        );
        $statement->execute([$filename, $sha256]);
        $id = $statement->fetchColumn();
        if ($id === false) {
            throw new RuntimeException('Could not create import job.');
        }

        return (int) $id;
    }
}
