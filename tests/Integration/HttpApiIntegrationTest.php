<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Http\HttpException;
use EnrolmentSync\Http\ImportController;
use EnrolmentSync\Http\UploadStorage;
use PDO;

final class HttpApiIntegrationTest extends DatabaseTestCase
{
    private string $storageDir;
    private ImportController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storageDir = sys_get_temp_dir() . '/enrol_http_test_' . bin2hex(random_bytes(4));
        $storage = new UploadStorage($this->storageDir, $this->config->previewTokenSecret);
        $this->controller = new ImportController($this->config, $storage, fn (): PDO => $this->pdo);
    }

    protected function tearDown(): void
    {
        $files = glob($this->storageDir . '/*');
        if (is_array($files)) {
            foreach ($files as $file) {
                @unlink($file);
            }
        }
        @rmdir($this->storageDir);
        parent::tearDown();
    }

    public function testHealthPreviewApplyReplayAndRejectsCsvFlow(): void
    {
        $health = $this->controller->health();
        self::assertSame('ok', $health['status']);
        self::assertSame('connected', $health['database']);

        $samplePath = $this->rootDir . '/sample/enrolments_sample.csv';
        $preview = $this->controller->preview([
            'file' => [
                'name' => 'enrolments_sample.csv',
                'tmp_name' => $samplePath,
                'error' => UPLOAD_ERR_OK,
                'size' => filesize($samplePath),
            ],
        ]);

        self::assertSame(36, $preview['summary']['total_rows']);
        self::assertSame(32, $preview['summary']['created']);
        self::assertSame(2, $preview['summary']['skipped']);
        self::assertSame(2, $preview['summary']['conflicts']);
        self::assertFalse($preview['truncated']);
        self::assertCount(36, $preview['rows']);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

        $token = (string) $preview['import_token'];
        $apply = $this->controller->apply((string) json_encode(['import_token' => $token]));
        self::assertTrue($apply['applied']);
        self::assertSame(32, $apply['summary']['created']);
        self::assertSame(32, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

        $stream = fopen('php://temp', 'r+b');
        self::assertIsResource($stream);
        $rejectedCount = $this->controller->downloadRejects($token, $stream);
        self::assertSame(4, $rejectedCount);

        rewind($stream);
        $rejectsCsv = (string) stream_get_contents($stream);
        fclose($stream);
        self::assertStringContainsString('line,action,reason,error_detail,email', $rejectsCsv);
        self::assertStringContainsString('john@example.com@example.com', $rejectsCsv);

        $this->expectException(HttpException::class);
        $this->expectExceptionCode(409);
        $this->controller->apply((string) json_encode(['import_token' => $token]));
    }

    public function testPreviewReturnsFieldDiffsForUpdatedRow(): void
    {
        $csv1 = $this->writeTempCsv([
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'a@example.com,Alice,Smith,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T08:00:00',
        ]);
        $csv2 = $this->writeTempCsv([
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'a@example.com,Alice,Jones,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,suspended,2026-02-02T08:00:00',
        ]);

        $p1 = $this->controller->preview([
            'file' => ['name' => 'first.csv', 'tmp_name' => $csv1, 'error' => UPLOAD_ERR_OK, 'size' => filesize($csv1)],
        ]);
        $this->controller->apply((string) json_encode(['import_token' => $p1['import_token']]));

        $p2 = $this->controller->preview([
            'file' => ['name' => 'second.csv', 'tmp_name' => $csv2, 'error' => UPLOAD_ERR_OK, 'size' => filesize($csv2)],
        ]);

        self::assertSame(1, $p2['summary']['updated']);
        self::assertSame('update', $p2['rows'][0]['action']);
        self::assertSame(['old' => 'Smith', 'new' => 'Jones'], $p2['rows'][0]['changes']['last_name']);
        self::assertSame(['old' => 'active', 'new' => 'suspended'], $p2['rows'][0]['changes']['status']);
    }
}
