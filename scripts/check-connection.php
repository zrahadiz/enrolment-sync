<?php

declare(strict_types=1);

$host = getenv('DB_HOST') ?: 'db';
$port = getenv('DB_PORT') ?: '5432';
$database = getenv('DB_NAME') ?: 'sync';
$username = getenv('DB_USER') ?: 'sync';
$password = getenv('DB_PASSWORD') ?: 'sync';

$dsn = sprintf(
    'pgsql:host=%s;port=%s;dbname=%s',
    $host,
    $port,
    $database
);

try {
    $pdo = new PDO(
        $dsn,
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    $statement = $pdo->query(
        'SELECT
            current_database() AS database,
            current_user AS username,
            current_schema() AS schema,
            version() AS version'
    );

    $result = $statement->fetch();

    echo "Database connection successful!" . PHP_EOL;
    echo "Database: " . $result['database'] . PHP_EOL;
    echo "Username: " . $result['username'] . PHP_EOL;
    echo "Schema: " . $result['schema'] . PHP_EOL;
    echo "Version: " . $result['version'] . PHP_EOL;

} catch (PDOException $exception) {
    fwrite(
        STDERR,
        "Database connection failed: "
        . $exception->getMessage()
        . PHP_EOL
    );

    exit(1);
}
