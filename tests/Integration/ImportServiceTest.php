<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Core\ImportService;
use EnrolmentSync\Core\Model\ReasonCode;
use EnrolmentSync\Core\Model\RowAction;
use EnrolmentSync\Core\Model\RowOutcome;

final class ImportServiceTest extends DatabaseTestCase
{
    private ImportService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new ImportService($this->pdo, $this->config);
    }

    public function testSampleFileDryRunAndIdempotentApply(): void
    {
        $samplePath = $this->rootDir . '/sample/enrolments_sample.csv';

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

        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

        $firstApply = $this->service->apply($samplePath);
        self::assertSame(32, $firstApply->summary->created);
        self::assertSame(32, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

        $secondApply = $this->service->apply($samplePath);
        self::assertSame(0, $secondApply->summary->created);
        self::assertSame(0, $secondApply->summary->updated);
        self::assertSame(32, $secondApply->summary->unchanged);
    }

    public function testInFileDeduplicationStaleSourceAndValidUpdate(): void
    {
        $csv1 = $this->writeTempCsv([
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'a@example.com,Alice,Smith,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T09:00:00',
            'a@example.com,Alice,Smith,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-09T09:00:00',
            'a@example.com,Alice,Changed,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-11T09:00:00',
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

        // Older source_updated_at must not overwrite DB record.
        $csv2 = $this->writeTempCsv([
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'a@example.com,Alice,OlderName,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,suspended,2026-02-05T09:00:00',
        ]);

        $apply2 = $this->service->apply($csv2);
        self::assertSame(0, $apply2->summary->updated);
        self::assertSame(1, $apply2->summary->skipped);

        // Newer source_updated_at updates mutable fields cleanly.
        $csv3 = $this->writeTempCsv([
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'a@example.com,Alice,UpdatedName,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,suspended,2026-02-15T09:00:00',
        ]);

        $apply3 = $this->service->apply($csv3);
        self::assertSame(1, $apply3->summary->updated);
        self::assertSame(
            'UpdatedName',
            $this->pdo->query("SELECT last_name FROM enrolments WHERE email = 'a@example.com'")->fetchColumn()
        );
    }

    public function testWriteRejectsCsvExportsOnlySkippedAndConflictedRows(): void
    {
        $samplePath = $this->rootDir . '/sample/enrolments_sample.csv';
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
}
