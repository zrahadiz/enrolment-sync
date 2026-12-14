<?php

declare(strict_types=1);

use Benchmark\ImportBenchmark;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/ImportBenchmark.php';

try {
    $count = isset($argv[1]) ? filter_var($argv[1], FILTER_VALIDATE_INT) : 200000;
    if ($count === false) {
        throw new InvalidArgumentException('Row count must be an integer.');
    }
    (new ImportBenchmark())->run($count);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Benchmark failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
