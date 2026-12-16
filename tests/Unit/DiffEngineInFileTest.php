<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use DateTimeZone;
use EnrolmentSync\Core\CsvStreamReader;
use EnrolmentSync\Core\DiffEngine;
use EnrolmentSync\Core\Model\ReasonCode;
use EnrolmentSync\Core\Model\RowAction;
use EnrolmentSync\Core\Model\RowOutcome;
use EnrolmentSync\Core\Normalizer;
use EnrolmentSync\Core\Validator;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

final class DiffEngineInFileTest extends TestCase
{
    private string $tempCsv = '';

    protected function tearDown(): void
    {
        if ($this->tempCsv !== '' && is_file($this->tempCsv)) {
            @unlink($this->tempCsv);
        }
    }

    public function testInFileDuplicateStaleSourceAndRoleConflictPrecedence(): void
    {
        $this->tempCsv = (string) tempnam(sys_get_temp_dir(), 'diff_unit_');
        file_put_contents($this->tempCsv, implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            // Line 1: first occurrence wins
            'dup@example.com,Alice,One,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T09:00:00',
            // Line 2: older source_updated_at -> stale_source
            'dup@example.com,Alice,Two,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-09T09:00:00',
            // Line 3: newer source_updated_at -> duplicate_in_file (first wins)
            'dup@example.com,Alice,Three,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-12T09:00:00',
            // Line 4 & 5: same (email, course_code) with differing roles -> both conflict
            'conflict@example.com,Bob,One,MATH101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T09:00:00',
            'CONFLICT@EXAMPLE.COM,Bob,Two,MATH101,teacher,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T09:00:00',
            // Line 6: invalid row sharing (dup@example.com, CS101) with different role must NOT trigger role_conflict_in_file
            'dup@example.com,,Invalid,CS101,teacher,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T09:00:00',
        ]) . "\n");

        $stmt = $this->createStub(PDOStatement::class);
        $stmt->method('execute')->willReturn(true);
        $stmt->method('fetch')->willReturn(false);

        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturn($stmt);

        $engine = new DiffEngine(
            $pdo,
            new CsvStreamReader(),
            new Validator(new Normalizer(new DateTimeZone('Pacific/Auckland'))),
        );

        $outcomes = [];
        $summary = $engine->evaluate($this->tempCsv, static function (RowOutcome $o) use (&$outcomes): void {
            $outcomes[$o->line] = $o;
        });

        self::assertSame(6, $summary->totalRows);
        self::assertSame(1, $summary->created);
        self::assertSame(3, $summary->skipped);
        self::assertSame(2, $summary->conflicts);

        self::assertSame(RowAction::Create, $outcomes[1]->action);
        self::assertSame(ReasonCode::Ok, $outcomes[1]->reason);

        self::assertSame(RowAction::Skip, $outcomes[2]->action);
        self::assertSame(ReasonCode::StaleSource, $outcomes[2]->reason);

        self::assertSame(RowAction::Skip, $outcomes[3]->action);
        self::assertSame(ReasonCode::DuplicateInFile, $outcomes[3]->reason);

        self::assertSame(RowAction::Conflict, $outcomes[4]->action);
        self::assertSame(ReasonCode::RoleConflictInFile, $outcomes[4]->reason);

        self::assertSame(RowAction::Conflict, $outcomes[5]->action);
        self::assertSame(ReasonCode::RoleConflictInFile, $outcomes[5]->reason);

        self::assertSame(RowAction::Skip, $outcomes[6]->action);
        self::assertSame(ReasonCode::MissingField, $outcomes[6]->reason);
    }
}
