<?php

declare(strict_types=1);

$benchmarkStart = microtime(true);
register_shutdown_function(static function () use ($benchmarkStart): void {
    fwrite(STDERR, 'BENCHMARK_METRICS=' . json_encode([
        'php_seconds' => microtime(true) - $benchmarkStart,
        'peak_bytes' => memory_get_peak_usage(true),
        'memory_limit' => ini_get('memory_limit'),
    ], JSON_THROW_ON_ERROR) . PHP_EOL);
});
