<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

final class ConcurrencyTest extends DatabaseTestCase
{
    public function testConcurrentImportsSerializeCleanlyAndPreserveNewestSource(): void
    {
        $linesA = ['email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at'];
        $linesB = ['email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at'];

        for ($i = 1; $i <= 200; $i++) {
            $email = sprintf('user%d@example.com', $i);
            // Even rows: File B is newer; Odd rows: File A is newer.
            if ($i % 2 === 0) {
                $linesA[] = "{$email},FirstA,LastA,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T09:00:00";
                $linesB[] = "{$email},FirstB,LastB,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,suspended,2026-02-10T09:00:00";
            } else {
                $linesA[] = "{$email},FirstA,LastA,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T09:00:00";
                $linesB[] = "{$email},FirstB,LastB,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,suspended,2026-02-01T09:00:00";
            }
        }

        $fileA = $this->writeTempCsv($linesA);
        $fileB = $this->writeTempCsv($linesB);

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $procA = proc_open(
            [PHP_BINARY, $this->rootDir . '/bin/sync', 'import', '--file', $fileA, '--format=json'],
            $descriptors,
            $pipesA,
            $this->rootDir
        );
        $procB = proc_open(
            [PHP_BINARY, $this->rootDir . '/bin/sync', 'import', '--file', $fileB, '--format=json'],
            $descriptors,
            $pipesB,
            $this->rootDir
        );

        self::assertIsResource($procA);
        self::assertIsResource($procB);

        fclose($pipesA[0]);
        fclose($pipesB[0]);

        $outA = (string) stream_get_contents($pipesA[1]);
        $errA = (string) stream_get_contents($pipesA[2]);
        fclose($pipesA[1]);
        fclose($pipesA[2]);

        $outB = (string) stream_get_contents($pipesB[1]);
        $errB = (string) stream_get_contents($pipesB[2]);
        fclose($pipesB[1]);
        fclose($pipesB[2]);

        $codeA = proc_close($procA);
        $codeB = proc_close($procB);

        self::assertSame(0, $codeA, $errA);
        self::assertSame(0, $codeB, $errB);
        self::assertSame('', $errA);
        self::assertSame('', $errB);

        json_decode($outA, true, 512, JSON_THROW_ON_ERROR);
        json_decode($outB, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn());

        $oddLast = $this->pdo->query("SELECT last_name FROM enrolments WHERE email = 'user1@example.com'")->fetchColumn();
        $evenLast = $this->pdo->query("SELECT last_name FROM enrolments WHERE email = 'user2@example.com'")->fetchColumn();
        self::assertSame('LastA', $oddLast);
        self::assertSame('LastB', $evenLast);
    }
}
