<?php

declare(strict_types=1);

use App\Apply\ApplyService;
use App\Database\ConnectionFactory;
use App\Database\DatabaseConfig;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$schema = $argv[1] ?? '';
$jobId = filter_var($argv[2] ?? '', FILTER_VALIDATE_INT);
if (preg_match('/\Aapply_test_[a-f0-9]{16}\z/D', $schema) !== 1 || $jobId === false || $jobId < 1) {
    exit(2);
}
$values = [];
foreach (['HOST', 'PORT', 'NAME', 'USER', 'PASSWORD'] as $key) {
    $value = getenv('TEST_DB_' . $key);
    if ($value === false || $value === '') {
        exit(2);
    }
    $values[$key] = $value;
}
if ($values['NAME'] !== 'sync_test' || $values['USER'] !== 'sync_test') {
    exit(2);
}

$connection = (new ConnectionFactory(new DatabaseConfig(
    $values['HOST'],
    (int) $values['PORT'],
    $values['NAME'],
    $values['USER'],
    $values['PASSWORD'],
)))->create();
$statement = $connection->query('SELECT current_database() AS database, current_user AS username');
$identity = $statement === false ? false : $statement->fetch();
if (!is_array($identity) || $identity['database'] !== 'sync_test' || $identity['username'] !== 'sync_test') {
    exit(2);
}
$statement = $connection->prepare("SELECT set_config('application_name', ?, false)");
$statement->execute([$schema]);
$connection->exec('SET search_path TO ' . $schema);
$result = (new ApplyService($connection))->apply($jobId);
echo json_encode(['status' => $result->status->value, 'revision' => $result->revision], JSON_THROW_ON_ERROR);
