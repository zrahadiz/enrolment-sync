<?php

declare(strict_types=1);

namespace App\Console;

use App\Database\ConnectionFactory;
use App\Database\DatabaseConfig;
use App\Database\SchemaManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(
    name: 'create-schema',
    description: 'Initialise the database schema.',
)]
final class CreateSchemaCommand extends Command
{
    public function __construct(
        private readonly string $schemaPath,
    ) {
        parent::__construct();
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        try {
            $config = DatabaseConfig::fromEnvironment();

            $connection = (new ConnectionFactory($config))->create();

            $schemaManager = new SchemaManager(
                $connection,
                $this->schemaPath,
            );

            $schemaManager->createSchema();

            $output->writeln(
                '<info>Database schema created successfully.</info>'
            );

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $errorOutput = $output instanceof ConsoleOutputInterface
                ? $output->getErrorOutput()
                : $output;

            $errorOutput->writeln(
                '<error>Database schema creation failed.</error>'
            );

            $errorOutput->writeln(
                $exception->getMessage(),
                OutputInterface::OUTPUT_RAW,
            );

            return Command::FAILURE;
        }
    }
}
