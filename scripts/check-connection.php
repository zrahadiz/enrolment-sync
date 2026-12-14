<?php

declare(strict_types=1);

use App\Database\ConnectionFactory;
use App\Database\DatabaseConfig;

require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $config = DatabaseConfig::fromEnvironment();

    $connection = (new ConnectionFactory($config))->create();

    $statement = $connection->query(
        'SELECT
            current_database() AS database,
            current_user AS username,
            current_schema() AS schema,
            current_setting(\'TimeZone\') AS timezone,
            version() AS version'
    );

    if ($statement === false) {
        throw new RuntimeException(
            'Could not execute database diagnostic query.'
        );
    }

    $result = $statement->fetch(PDO::FETCH_ASSOC);

    if (!is_array($result)) {
        throw new RuntimeException(
            'Database diagnostic query returned no results.'
        );
    }

    echo "Database connection successful!" . PHP_EOL;

    foreach ($result as $key => $value) {
        if (is_scalar($value)) {
            echo ucfirst((string) $key)
                . ': '
                . (string) $value
                . PHP_EOL;
        }
    }
} catch (Throwable $exception) {
    fwrite(
        STDERR,
        'Database connection failed: '
        . $exception->getMessage()
        . PHP_EOL,
    );

    exit(1);
}
