<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Config\AppConfig;
use EnrolmentSync\Core\ImportService;
use EnrolmentSync\Core\Model\ReasonCode;
use EnrolmentSync\Core\Model\RowAction;
use EnrolmentSync\Core\Model\RowOutcome;
use EnrolmentSync\Database\Connection;
use EnrolmentSync\Database\SchemaManager;
use PDO;
use PHPUnit\Framework\TestCase;

final class ImportServiceTest extends TestCase
{
    private PDO $pdo;
    private ImportService $service;
    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $loadConfig = require dirname(__DIR__, 2) . '/config/config.php';
        /** @var AppConfig $config */
        $config = $loadConfig();
        $this->pdo = Connection::create($config);
        (new SchemaManager($this->pdo))->createSchema();
        $this->pdo->exec('TRUNCATE TABLE enrolments RESTART IDENTITY');
        $this->service = new ImportService($this->pdo, $config);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function testSampleFileDryRunAndIdempotentApply(): void
    {
        $samplePath = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';

        $outcomes = [];
        $preview = $this->service->preview($samplePath, static function (RowOutcome $outcome) use (&$outcomes): void {
            $outcomes[$outcome->line] = $outcome;
        });

        self::assertSame(36, $preview->summary->totalRows);
        self::assertSame(32, $preview->summary->created);
        self::assertSame(2, $preview->summary->skipped);
        self::assertSame(2, $preview->summary->conflicts);

        self::assertSame(RowAction::Skip, $outcomes[5]->action);
        self::assertSame(ReasonCode::InvalidEmail, $outcomes[5]->reason);
        self::assertSame(RowAction::Skip, $outcomes[10]->action);
        self::assertSame(ReasonCode::MissingField, $outcomes[10]->reason);
        self::assertSame(RowAction::Conflict, $outcomes[15]->action);
        self::assertSame(ReasonCode::RoleConflictInFile, $outcomes[15]->reason);
        self::assertSame(RowAction::Conflict, $outcomes[16]->action);
        self::assertSame(ReasonCode::RoleConflictInFile, $outcomes[16]->reason);

        // Preview must not modify the database.
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

        // First apply inserts 32 rows.
        $firstApply = $this->service->apply($samplePath);
        self::assertSame(32, $firstApply->summary->created);
        self::assertSame(32, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

        // Second apply of the same file produces 0 creates/updates and 32 unchanged.
        $secondApply = $this->service->apply($samplePath);
        self::assertSame(0, $secondApply->summary->created);
        self::assertSame(0, $secondApply->summary->updated);
        self::assertSame(32, $secondApply->summary->unchanged);
    }

    public function testInFileDeduplicationStaleSourceAndDbStaleProtection(): void
    {
        $csv1 = $this->writeTempCsv([
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'a@example.com,Alice,Smith,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T09:00:00',
            // Duplicate with older timestamp -> stale_source
            'a@example.com,Alice,Smith,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-09T09:00:00',
            // Duplicate with newer timestamp -> duplicate_in_file (first occurrence wins)
            'a@example.com,Alice,Changed,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-11T09:00:00',
            // Invalid row sharing email+course must NOT cause role_conflict_in_file
            'a@example.com,,Smith,CS101,teacher,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T09:00:00',
        ]);

        $outcomes1 = [];
        $apply1 = $this->service->apply($csv1, static function (RowOutcome $o) use (&$outcomes1): void {
            $outcomes1[$o->line] = $o;
        });

        self::assertSame(1, $apply1->summary->created);
        self::assertSame(3, $apply1->summary->skipped);
        self::assertSame(0, $apply1->summary->conflicts);
        self::assertSame(ReasonCode::Ok, $outcomes1[1]->reason);
        self::assertSame(ReasonCode::StaleSource, $outcomes1[2]->reason);
        self::assertSame(ReasonCode::DuplicateInFile, $outcomes1[3]->reason);
        self::assertSame(ReasonCode::MissingField, $outcomes1[4]->reason);

        // Now try to overwrite DB record with an older source_updated_at.
        $csv2 = $this->writeTempCsv([
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'a@example.com,Alice,OlderName,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,suspended,2026-02-05T09:00:00',
        ]);

        $outcomes2 = [];
        $apply2 = $this->service->apply($csv2, static function (RowOutcome $o) use (&$outcomes2): void {
            $outcomes2[$o->line] = $o;
        });

        self::assertSame(0, $apply2->summary->updated);
        self::assertSame(1, $apply2->summary->skipped);
        self::assertSame(ReasonCode::StaleSource, $outcomes2[1]->reason);

        $storedLastName = $this->pdo->query("SELECT last_name FROM enrolments WHERE email = 'a@example.com'")->fetchColumn();
        self::assertSame('Smith', $storedLastName);
    }

    public function testWriteRejectsCsvExportsOnlySkippedAndConflictedRows(): void
    {
        $samplePath = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';
        $stream = fopen('php://temp', 'r+b');
        self::assertIsResource($stream);

        $count = $this->service->writeRejectsCsv($samplePath, $stream);
        self::assertSame(4, $count);

        rewind($stream);
        $csvContent = stream_get_contents($stream);
        fclose($stream);

        self::assertIsString($csvContent);
        self::assertStringContainsString('invalid_email', $csvContent);
        self::assertStringContainsString('missing_field', $csvContent);
        self::assertStringContainsString('role_conflict_in_file', $csvContent);
    }

    /**
     * @param list<string> $lines
     */
    private function writeTempCsv(array $lines): string
    {
        $path = tempnam(sys_get_temp_dir(), 'enrol_test_');
        self::assertIsString($path);
        file_put_contents($path, implode("\n", $lines) . "\n");
        $this->tempFiles[] = $path;
        return $path;
    }
}
