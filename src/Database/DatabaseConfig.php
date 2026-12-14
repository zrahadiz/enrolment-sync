<?php

declare(strict_types=1);

namespace App\Database;

use InvalidArgumentException;
use RuntimeException;

final readonly class DatabaseConfig
{
    public function __construct(
        public string $host,
        public int $port,
        public string $database,
        public string $username,
        public string $password,
    ) {
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException(
                'Database port must be between 1 and 65535.'
            );
        }
    }

    public static function fromEnvironment(): self
    {
        $port = filter_var(
            self::readEnvironment('DB_PORT', '5432'),
            FILTER_VALIDATE_INT
        );

        if ($port === false) {
            throw new RuntimeException(
                'DB_PORT must be a valid integer.'
            );
        }

        return new self(
            host: self::readEnvironment('DB_HOST', 'db'),
            port: $port,
            database: self::readEnvironment('DB_NAME', 'sync'),
            username: self::readEnvironment('DB_USER', 'sync'),
            password: self::readEnvironment('DB_PASSWORD'),
        );
    }

    public function dsn(): string
    {
        return sprintf(
            'pgsql:host=%s;port=%d;dbname=%s',
            $this->host,
            $this->port,
            $this->database,
        );
    }

    private static function readEnvironment(
        string $name,
        ?string $default = null,
    ): string {
        $value = getenv($name);

        if ($value !== false && $value !== '') {
            return $value;
        }

        if ($default !== null) {
            return $default;
        }

        throw new RuntimeException(
            sprintf('Environment variable %s is required.', $name)
        );
    }
}
