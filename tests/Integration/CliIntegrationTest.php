<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Config\AppConfig;
use EnrolmentSync\Database\Connection;
use EnrolmentSync\Database\SchemaManager;
use PDO;
use PHPUnit\Framework\TestCase;

final class CliIntegrationTest extends TestCase
{
    private PDO $pdo;
    private string $rootDir;
    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->rootDir = dirname(__DIR__, 2);
        $loadConfig = require $this->rootDir . '/config/config.php';
        /** @var AppConfig $config */
        $config = $loadConfig();
        $this->pdo = Connection::create($config);
        (new SchemaManager($this->pdo))->createSchema();
        $this->pdo->exec('TRUNCATE TABLE enrolments RESTART IDENTITY');
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function testCreateSchemaSubcommandIsIdempotent(): void
    {
        [$code1, $out1, $err1] = $this->execCli(['create-schema']);
        self::assertSame(0, $code1, $err1);
        self::assertStringContainsString('Schema created successfully', $out1);

        [$code2, $out2, $err2] = $this->execCli(['create-schema']);
        self::assertSame(0, $code2, $err2);
        self::assertStringContainsString('Schema created successfully', $out2);
    }

    public function testDryRunJsonOutputsExactContractAndLeavesDbEmpty(): void
    {
        [$code, $stdout, $stderr] = $this->execCli([
            'import',
            '--file',
            $this->rootDir . '/sample/enrolments_sample.csv',
            '--dry-run',
            '--format=json',
        ]);

        self::assertSame(0, $code, $stderr);
        self::assertSame('', $stderr);

        $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('rows', $decoded);
        self::assertCount(36, $decoded['rows']);

        $byLine = [];
        foreach ($decoded['rows'] as $row) {
            self::assertSame(['line', 'action', 'reason'], array_keys($row));
            $byLine[$row['line']] = $row;
        }

        self::assertSame(['line' => 1, 'action' => 'create', 'reason' => 'ok'], $byLine[1]);
        self::assertSame(['line' => 5, 'action' => 'skip', 'reason' => 'invalid_email'], $byLine[5]);
        self::assertSame(['line' => 10, 'action' => 'skip', 'reason' => 'missing_field'], $byLine[10]);
        self::assertSame(['line' => 15, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'], $byLine[15]);
        self::assertSame(['line' => 16, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'], $byLine[16]);

        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());
    }

    public function testApplyAndReapplyIdempotencyAndEmptyCsvJson(): void
    {
        $sample = $this->rootDir . '/sample/enrolments_sample.csv';

        [$code1, $out1, $err1] = $this->execCli(['import', '--file', $sample, '--format=json']);
        self::assertSame(0, $code1, $err1);
        $decoded1 = json_decode($out1, true, 512, JSON_THROW_ON_ERROR);
        $creates = array_filter($decoded1['rows'], static fn (array $r): bool => $r['action'] === 'create');
        self::assertCount(32, $creates);

        [$code2, $out2, $err2] = $this->execCli(['import', '--file', $sample, '--format=json']);
        self::assertSame(0, $code2, $err2);
        $decoded2 = json_decode($out2, true, 512, JSON_THROW_ON_ERROR);
        $unchanged = array_filter($decoded2['rows'], static fn (array $r): bool => $r['action'] === 'unchanged');
        self::assertCount(32, $unchanged);

        // Header-only CSV outputs {"rows":[]}
        $emptyCsv = tempnam(sys_get_temp_dir(), 'empty_csv_');
        self::assertIsString($emptyCsv);
        file_put_contents($emptyCsv, "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n");
        $this->tempFiles[] = $emptyCsv;

        [$code3, $out3, $err3] = $this->execCli(['import', '--file', $emptyCsv, '--dry-run', '--format=json']);
        self::assertSame(0, $code3, $err3);
        self::assertSame("{\"rows\":[]}\n", $out3);
    }

    /**
     * @param list<string> $args
     * @return array{0: int, 1: string, 2: string}
     */
    private function execCli(array $args): array
    {
        $cmd = array_merge([PHP_BINARY, $this->rootDir . '/bin/sync'], $args);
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
