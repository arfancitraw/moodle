<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

final class MemoryLimit200kTest extends DatabaseTestCase
{
    public function testProcesses200kRowsWithin128MegabytesMemoryLimit(): void
    {
        $csvPath = tempnam(sys_get_temp_dir(), 'enrol_200k_');
        self::assertIsString($csvPath);

        $jsonOutPath = tempnam(sys_get_temp_dir(), 'enrol_200k_json_');
        self::assertIsString($jsonOutPath);

        try {
            $fh = fopen($csvPath, 'wb');
            self::assertIsResource($fh);
            fwrite($fh, "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n");
            for ($i = 1; $i <= 200000; $i++) {
                fwrite(
                    $fh,
                    "user{$i}@example.com,First{$i},Last{$i},CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T08:00:00\n"
                );
            }
            fclose($fh);

            // 1. Dry-run JSON streaming under memory_limit=128M (redirected to file to avoid buffering ~10MB stdout in PHPUnit).
            $cmd = sprintf(
                '%s -d memory_limit=128M %s import --file %s --dry-run --format=json > %s',
                escapeshellarg(PHP_BINARY),
                escapeshellarg($this->rootDir . '/bin/sync'),
                escapeshellarg($csvPath),
                escapeshellarg($jsonOutPath)
            );
            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $proc = proc_open($cmd, $descriptors, $pipes, $this->rootDir);
            self::assertIsResource($proc);
            fclose($pipes[0]);
            fclose($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            $dryExit = proc_close($proc);

            self::assertSame(0, $dryExit, $stderr);
            self::assertSame('', $stderr);
            self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

            $jsonHead = file_get_contents($jsonOutPath, false, null, 0, 48);
            self::assertIsString($jsonHead);
            self::assertStringStartsWith('{"rows":[{"line":1,"action":"create"', $jsonHead);

            // 2. Live apply under memory_limit=128M.
            [$applyExit, $applyOut, $applyErr] = $this->execCli(
                ['import', '--file', $csvPath, '--format=text'],
                ['-d', 'memory_limit=128M']
            );
            self::assertSame(0, $applyExit, $applyErr);
            self::assertStringContainsString('Created: 200000', $applyOut);
            self::assertSame(200000, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());
        } finally {
            @unlink($csvPath);
            @unlink($jsonOutPath);
        }
    }
}
