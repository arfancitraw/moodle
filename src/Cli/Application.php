<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Config\AppConfig;
use EnrolmentSync\Database\Connection;
use EnrolmentSync\Database\SchemaManager;
use Throwable;

/**
 * CLI command dispatcher for bin/sync.
 */
final class Application
{
    public function __construct(
        private readonly AppConfig $config,
    ) {
    }

    /**
     * Run the CLI application and return a POSIX exit code.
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

        try {
            return match ($command) {
                'create-schema' => $this->handleCreateSchema(),
                'import' => $this->handleImport(),
                default => $this->handleUnknownCommand($command),
            };
        } catch (Throwable $e) {
            $this->writeStderr(sprintf("Error: %s\n", $e->getMessage()));
            return 1;
        }
    }

    private function handleCreateSchema(): int
    {
        $pdo = Connection::create($this->config);
        $schemaManager = new SchemaManager($pdo);
        $schemaManager->createSchema();

        $this->writeStdout("Schema created successfully.\n");
        return 0;
    }

    private function handleImport(): int
    {
        $this->writeStderr("Command 'import' is not yet implemented.\n");
        return 1;
    }

    private function handleUnknownCommand(string $command): int
    {
        $this->writeStderr(sprintf("Unknown command: %s\n\n%s", $command, $this->usageText()));
        return 1;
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
        fwrite(STDOUT, $message);
    }

    private function writeStderr(string $message): void
    {
        fwrite(STDERR, $message);
    }
}
