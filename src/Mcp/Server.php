<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\Config\AppConfig;
use RuntimeException;

/**
 * Stdio MCP server skeleton exposing preview_import and apply_import.
 */
final class Server
{
    public function __construct(
        private readonly AppConfig $config,
    ) {
    }

    /**
     * Start the stdio JSON-RPC loop.
     */
    public function run(): int
    {
        throw new RuntimeException('MCP server is not yet implemented.');
    }
}
