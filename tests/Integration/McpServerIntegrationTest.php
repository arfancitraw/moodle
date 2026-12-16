<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Config\AppConfig;
use EnrolmentSync\Database\Connection;
use EnrolmentSync\Database\SchemaManager;
use EnrolmentSync\Mcp\SyncMcpServer;
use PDO;
use PHPUnit\Framework\TestCase;

final class McpServerIntegrationTest extends TestCase
{
    private AppConfig $config;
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
        $this->config = $config;
        $this->pdo = Connection::create($config);
        (new SchemaManager($this->pdo))->createSchema();
        $this->pdo->exec('TRUNCATE TABLE enrolments RESTART IDENTITY');
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
    }

    public function testStdioLifecycleToolsListTokenGuardrailAndApply(): void
    {
        $samplePath = $this->rootDir . '/sample/enrolments_sample.csv';
        $otherFile = tempnam(sys_get_temp_dir(), 'mcp_other_');
        self::assertIsString($otherFile);
        file_put_contents(
            $otherFile,
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . "other@example.com,Other,User,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T08:00:00\n"
        );
        $this->tempFiles[] = $otherFile;

        // Session 1: initialize, notifications/initialized, tools/list, apply without token, preview_import.
        $responses1 = $this->runSession([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
            [
                'jsonrpc' => '2.0',
                'id' => 3,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'apply_import',
                    'arguments' => ['file_path' => $samplePath],
                ],
            ],
            [
                'jsonrpc' => '2.0',
                'id' => 4,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'preview_import',
                    'arguments' => ['file_path' => $samplePath],
                ],
            ],
        ]);

        // Notification produces no response -> 4 responses total.
        self::assertCount(4, $responses1);
        self::assertSame('enrolment-sync-mcp', $responses1[0]['result']['serverInfo']['name']);

        $toolNames = array_column($responses1[1]['result']['tools'], 'name');
        self::assertSame(['preview_import', 'apply_import'], $toolNames);

        // apply_import without preview_token is rejected.
        self::assertTrue($responses1[2]['result']['isError']);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

        // preview_import succeeds and returns preview_token without writing to DB.
        self::assertFalse($responses1[3]['result']['isError']);
        $previewPayload = json_decode($responses1[3]['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        $token = (string) $previewPayload['preview_token'];
        self::assertNotSame('', $token);
        self::assertSame(32, $previewPayload['summary']['created']);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

        // Session 2: token for samplePath rejected on otherFile, then accepted on samplePath.
        $responses2 = $this->runSession([
            [
                'jsonrpc' => '2.0',
                'id' => 5,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'apply_import',
                    'arguments' => ['file_path' => $otherFile, 'preview_token' => $token],
                ],
            ],
            [
                'jsonrpc' => '2.0',
                'id' => 6,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'apply_import',
                    'arguments' => ['file_path' => $samplePath, 'preview_token' => $token],
                ],
            ],
        ]);

        self::assertTrue($responses2[0]['result']['isError']);
        self::assertFalse($responses2[1]['result']['isError']);

        $applyPayload = json_decode($responses2[1]['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($applyPayload['applied']);
        self::assertSame(32, $applyPayload['summary']['created']);
        self::assertSame(32, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());
    }

    /**
     * @param list<array<string, mixed>> $requests
     * @return list<array<string, mixed>>
     */
    private function runSession(array $requests): array
    {
        $stdin = fopen('php://temp', 'r+b');
        $stdout = fopen('php://temp', 'r+b');
        $stderr = fopen('php://temp', 'r+b');
        self::assertIsResource($stdin);
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        foreach ($requests as $req) {
            fwrite($stdin, json_encode($req, JSON_THROW_ON_ERROR) . "\n");
        }
        rewind($stdin);

        $server = new SyncMcpServer($this->config, $stdin, $stdout, $stderr, fn (): PDO => $this->pdo);
        $exitCode = $server->listen();
        self::assertSame(0, $exitCode);

        rewind($stdout);
        $rawOut = trim((string) stream_get_contents($stdout));
        fclose($stdin);
        fclose($stdout);
        fclose($stderr);

        if ($rawOut === '') {
            return [];
        }

        $responses = [];
        foreach (explode("\n", $rawOut) as $line) {
            $responses[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        }

        return $responses;
    }
}
