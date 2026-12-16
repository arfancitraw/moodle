<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use Closure;
use EnrolmentSync\Config\AppConfig;
use EnrolmentSync\Core\ImportService;
use EnrolmentSync\Core\Model\RowOutcome;
use EnrolmentSync\Database\Connection;
use EnrolmentSync\Database\SchemaManager;
use PDO;
use Throwable;

/**
 * CLI command dispatcher and output formatter for bin/sync.
 */
final class SyncCommand
{
    /**
     * @param resource $stdout
     * @param resource $stderr
     * @param Closure(): PDO|null $pdoFactory
     */
    public function __construct(
        private readonly AppConfig $config,
        private readonly mixed $stdout = STDOUT,
        private readonly mixed $stderr = STDERR,
        private readonly ?Closure $pdoFactory = null,
    ) {
    }

    /**
     * Execute the CLI command and return a POSIX exit code (0=ok, 1=runtime/DB error, 2=usage error).
     *
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        $command = $argv[1] ?? null;

        if ($command === null || $command === '--help' || $command === '-h') {
            $this->writeStdout($this->usageText());
            return 0;
        }

        $remainingArgs = array_slice($argv, 2);

        return match ($command) {
            'create-schema' => $this->handleCreateSchema($remainingArgs),
            'import' => $this->handleImportCommand($remainingArgs),
            default => $this->usageError(sprintf('Unknown command: %s', $command)),
        };
    }

    /**
     * @param list<string> $args
     */
    private function handleCreateSchema(array $args): int
    {
        foreach ($args as $arg) {
            if ($arg === '--help' || $arg === '-h') {
                $this->writeStdout($this->usageText());
                return 0;
            }

            return $this->usageError(sprintf('Unexpected argument for create-schema: %s', $arg));
        }

        try {
            $pdo = $this->createPdo();
            (new SchemaManager($pdo))->createSchema();
            $this->writeStdout("Schema created successfully.\n");
            return 0;
        } catch (Throwable $e) {
            $this->writeStderr(sprintf("Error: %s\n", $e->getMessage()));
            return 1;
        }
    }

    /**
     * @param list<string> $args
     */
    private function handleImportCommand(array $args): int
    {
        $file = null;
        $dryRun = false;
        $format = 'text';

        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];

            if ($arg === '--help' || $arg === '-h') {
                $this->writeStdout($this->usageText());
                return 0;
            }

            if ($arg === '--dry-run') {
                $dryRun = true;
                continue;
            }

            if ($arg === '--file') {
                if (!isset($args[$i + 1]) || str_starts_with($args[$i + 1], '--')) {
                    return $this->usageError('Option --file requires a path argument.');
                }
                $file = $args[++$i];
                continue;
            }

            if (str_starts_with($arg, '--file=')) {
                $file = substr($arg, 7);
                continue;
            }

            if ($arg === '--format') {
                if (!isset($args[$i + 1]) || str_starts_with($args[$i + 1], '--')) {
                    return $this->usageError('Option --format requires a value (json or text).');
                }
                $format = strtolower($args[++$i]);
                continue;
            }

            if (str_starts_with($arg, '--format=')) {
                $format = strtolower(substr($arg, 9));
                continue;
            }

            return $this->usageError(sprintf('Unknown option or argument: %s', $arg));
        }

        if ($file === null || trim($file) === '') {
            return $this->usageError('Missing required option: --file <csv>.');
        }

        if (!in_array($format, ['json', 'text'], true)) {
            return $this->usageError(sprintf('Invalid --format "%s"; expected json or text.', $format));
        }

        if (!is_file($file) || !is_readable($file)) {
            $this->writeStderr(sprintf("Error: CSV file is missing or unreadable: %s\n", $file));
            return 1;
        }

        try {
            $pdo = $this->createPdo();
            $service = new ImportService($pdo, $this->config);

            if ($format === 'json') {
                $this->runJsonImport($service, $file, $dryRun);
            } else {
                $this->runTextImport($service, $file, $dryRun);
            }

            return 0;
        } catch (Throwable $e) {
            $this->writeStderr(sprintf("Error: %s\n", $e->getMessage()));
            return 1;
        }
    }

    private function runJsonImport(ImportService $service, string $file, bool $dryRun): void
    {
        $started = false;

        $onRow = function (RowOutcome $outcome) use (&$started): void {
            if (!$started) {
                $this->writeStdout('{"rows":[');
                $started = true;
            } else {
                $this->writeStdout(',');
            }

            $this->writeStdout(json_encode($outcome->toCliArray(), JSON_THROW_ON_ERROR));
        };

        if ($dryRun) {
            $service->preview($file, $onRow);
        } else {
            $service->apply($file, $onRow);
        }

        $this->writeStdout($started ? "]}\n" : "{\"rows\":[]}\n");
    }

    private function runTextImport(ImportService $service, string $file, bool $dryRun): void
    {
        $rejectedPrinted = false;

        $onRow = function (RowOutcome $outcome) use (&$rejectedPrinted): void {
            if (!$outcome->action->isRejected()) {
                return;
            }

            if (!$rejectedPrinted) {
                $this->writeStdout("Rejected / Conflicted Rows:\n");
                $rejectedPrinted = true;
            }

            $detail = $outcome->detail !== '' ? sprintf(' (%s)', $outcome->detail) : '';
            $this->writeStdout(sprintf(
                "  line %d: %s [%s]%s\n",
                $outcome->line,
                $outcome->action->value,
                $outcome->reason->value,
                $detail
            ));
        };

        $result = $dryRun ? $service->preview($file, $onRow) : $service->apply($file, $onRow);
        $summary = $result->summary;

        $this->writeStdout(sprintf(
            "Mode: %s\nFile: %s\nTotal rows: %d\nCreated: %d\nUpdated: %d\nUnchanged: %d\nSkipped: %d\nConflicts: %d\nElapsed: %d ms\n",
            $dryRun ? 'dry-run' : 'apply',
            $file,
            $summary->totalRows,
            $summary->created,
            $summary->updated,
            $summary->unchanged,
            $summary->skipped,
            $summary->conflicts,
            $result->elapsedMs
        ));
    }

    private function createPdo(): PDO
    {
        if ($this->pdoFactory !== null) {
            return ($this->pdoFactory)();
        }

        return Connection::create($this->config);
    }

    private function usageError(string $message): int
    {
        $this->writeStderr(sprintf("%s\n\n%s", $message, $this->usageText()));
        return 2;
    }

    private function usageText(): string
    {
        return <<<'TEXT'
Usage:
  php bin/sync create-schema
  php bin/sync import --file <csv> [--dry-run] [--format=json|text]

TEXT;
    }

    private function writeStdout(string $message): void
    {
        fwrite($this->stdout, $message);
    }

    private function writeStderr(string $message): void
    {
        fwrite($this->stderr, $message);
    }
}
