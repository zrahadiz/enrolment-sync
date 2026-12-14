<?php

declare(strict_types=1);

namespace App\Database;

use PDO;
use RuntimeException;
use Throwable;

final readonly class SchemaManager
{
    public function __construct(
        private PDO $connection,
        private string $schemaPath,
    ) {
    }

    public function createSchema(): void
    {
        if (
            !is_file($this->schemaPath)
            || !is_readable($this->schemaPath)
        ) {
            throw new RuntimeException(
                'Database schema file is missing or unreadable.'
            );
        }

        $sql = file_get_contents($this->schemaPath);

        if ($sql === false || trim($sql) === '') {
            throw new RuntimeException(
                'Database schema file is empty or could not be read.'
            );
        }

        if ($this->connection->inTransaction()) {
            throw new RuntimeException(
                'Schema creation requires a connection without an active transaction.'
            );
        }

        $this->connection->beginTransaction();

        try {
            $this->connection->exec($sql);
            $this->connection->commit();
        } catch (Throwable $exception) {
            $this->rollbackTransaction();

            throw $exception;
        }
    }

    private function rollbackTransaction(): void
    {
        if ($this->connection->inTransaction()) {
            $this->connection->rollBack();
        }
    }
}
