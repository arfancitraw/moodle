<?php

declare(strict_types=1);

namespace EnrolmentSync\Core;

use EnrolmentSync\Config\AppConfig;
use PDO;
use RuntimeException;

/**
 * Shared enrolment import service used by CLI, HTTP API, and MCP server.
 */
final class ImportService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AppConfig $config,
    ) {
    }

    /**
     * Preview an enrolment CSV import without modifying the database.
     *
     * @param callable(array{line: int, action: string, reason: string}): void|null $onRow
     */
    public function preview(string $csvPath, ?callable $onRow = null): ImportResult
    {
        throw new RuntimeException('ImportService::preview() is not yet implemented.');
    }

    /**
     * Apply an enrolment CSV import to PostgreSQL within a locked transaction.
     *
     * @param callable(array{line: int, action: string, reason: string}): void|null $onRow
     */
    public function apply(string $csvPath, ?callable $onRow = null): ImportResult
    {
        throw new RuntimeException('ImportService::apply() is not yet implemented.');
    }
}
