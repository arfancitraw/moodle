<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Config\AppConfig;
use EnrolmentSync\Database\Connection;
use EnrolmentSync\Database\SchemaManager;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Base class for PostgreSQL 16 integration tests with deterministic TRUNCATE isolation.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected AppConfig $config;
    protected PDO $pdo;
    protected string $rootDir;
    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->rootDir = dirname(__DIR__, 2);
        $loadConfig = require $this->rootDir . '/config/config.php';
        /** @var AppConfig $config */
        $config = $loadConfig();
        $this->config = $config;
        $this->pdo = Connection::create($config);
        (new SchemaManager($this->pdo))->createSchema();
        $this->pdo->exec('TRUNCATE TABLE enrolments RESTART IDENTITY');
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
    }

    /**
     * Create a temporary CSV file that is automatically removed in tearDown().
     *
     * @param list<string> $lines
     */
    protected function writeTempCsv(array $lines): string
    {
        $path = tempnam(sys_get_temp_dir(), 'enrol_test_');
        self::assertIsString($path);
        file_put_contents($path, implode("\n", $lines) . "\n");
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * Execute `php bin/sync` in a subprocess and return [exitCode, stdout, stderr].
     *
     * @param list<string> $args
     * @param list<string> $phpFlags
     * @return array{0: int, 1: string, 2: string}
     */
    protected function execCli(array $args, array $phpFlags = []): array
    {
        $cmd = array_merge([PHP_BINARY], $phpFlags, [$this->rootDir . '/bin/sync'], $args);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($cmd, $descriptors, $pipes, $this->rootDir);
        self::assertIsResource($process);

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        return [$exitCode, $stdout, $stderr];
    }
}
