<?php

declare(strict_types=1);

namespace App\Console;

use App\Csv\CsvReadException;
use App\Database\ConnectionFactory;
use App\Database\DatabaseConfig;
use App\Import\ImportException;
use App\Import\ImportRunner;
use Closure;
use PDO;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'import', description: 'Preview or import an enrolment CSV file.')]
final class ImportCommand extends Command
{
    /** @param ?Closure(): PDO $connectionFactory */
    public function __construct(private readonly ?Closure $connectionFactory = null)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('file', null, InputOption::VALUE_REQUIRED, 'CSV file to import.');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview without changing the database.');
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: json or text.', 'text');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $path = $input->getOption('file');
        $format = $input->getOption('format');
        if (!is_string($path) || $path === '' || !is_string($format) || !in_array($format, ['json', 'text'], true)) {
            $errorOutput->writeln(
                'A file and a valid format (json or text) are required.',
                OutputInterface::OUTPUT_RAW,
            );
            return Command::INVALID;
        }
        if (!is_file($path) || !is_readable($path)) {
            $errorOutput->writeln('CSV file is missing or unreadable.', OutputInterface::OUTPUT_RAW);
            return Command::FAILURE;
        }

        $applied = false;
        try {
            $connection = $this->connectionFactory === null
                ? (new ConnectionFactory(DatabaseConfig::fromEnvironment()))->create()
                : ($this->connectionFactory)();
            $dryRun = (bool) $input->getOption('dry-run');
            $result = (new ImportRunner($connection))->run($path, $dryRun);
            $applied = !$dryRun;
            try {
                if ($format === 'json') {
                    $output->write('{"rows":[', false, OutputInterface::OUTPUT_RAW);
                }
                $first = true;
                foreach ($result->rows() as $row) {
                    if ($format === 'json') {
                        $output->write(
                            ($first ? '' : ',') . json_encode($row, JSON_THROW_ON_ERROR),
                            false,
                            OutputInterface::OUTPUT_RAW,
                        );
                        $first = false;
                    } else {
                        $output->writeln(
                            $row['line'] . ' ' . $row['action'] . ' ' . $row['reason'],
                            OutputInterface::OUTPUT_RAW,
                        );
                    }
                }
                if ($format === 'json') {
                    $output->writeln(']}', OutputInterface::OUTPUT_RAW);
                }
            } finally {
                $result->close();
            }
            return Command::SUCCESS;
        } catch (ImportException | CsvReadException $exception) {
            $errorOutput->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);
        } catch (Throwable) {
            $message = $applied
                ? 'Import was applied, but its results could not be fully written.'
                : 'Import failed due to a database or processing error.';
            $errorOutput->writeln($message, OutputInterface::OUTPUT_RAW);
        }

        return Command::FAILURE;
    }
}
