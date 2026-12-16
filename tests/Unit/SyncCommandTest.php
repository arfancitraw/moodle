<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Cli\SyncCommand;
use EnrolmentSync\Config\AppConfig;
use PHPUnit\Framework\TestCase;

final class SyncCommandTest extends TestCase
{
    private AppConfig $config;

    protected function setUp(): void
    {
        $this->config = new AppConfig(
            dbHost: '127.0.0.1',
            dbPort: 5432,
            dbName: 'sync',
            dbUser: 'sync',
            dbPassword: 'sync',
            institutionTimezone: 'Pacific/Auckland',
            previewTokenSecret: 'test-secret',
        );
    }

    public function testHelpExitsZeroAndWritesUsageToStdout(): void
    {
        [$code, $stdout, $stderr] = $this->runCommand(['bin/sync', '--help']);

        self::assertSame(0, $code);
        self::assertStringContainsString('php bin/sync create-schema', $stdout);
        self::assertSame('', $stderr);
    }

    public function testUnknownCommandExitsTwoWithStderr(): void
    {
        [$code, $stdout, $stderr] = $this->runCommand(['bin/sync', 'bogus']);

        self::assertSame(2, $code);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Unknown command: bogus', $stderr);
    }

    public function testImportMissingFileFlagExitsTwo(): void
    {
        [$code, $stdout, $stderr] = $this->runCommand(['bin/sync', 'import', '--dry-run']);

        self::assertSame(2, $code);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Missing required option: --file', $stderr);
    }

    public function testImportUnknownFlagAndInvalidFormatExitTwo(): void
    {
        [$code1, $stdout1, $stderr1] = $this->runCommand(['bin/sync', 'import', '--file', 'a.csv', '--bogus']);
        self::assertSame(2, $code1);
        self::assertSame('', $stdout1);
        self::assertStringContainsString('Unknown option', $stderr1);

        [$code2, $stdout2, $stderr2] = $this->runCommand(['bin/sync', 'import', '--file=a.csv', '--format=xml']);
        self::assertSame(2, $code2);
        self::assertSame('', $stdout2);
        self::assertStringContainsString('Invalid --format', $stderr2);
    }

    public function testImportUnreadableFileExitsOneWithCleanStdout(): void
    {
        [$code, $stdout, $stderr] = $this->runCommand(['bin/sync', 'import', '--file', '/nonexistent/missing.csv', '--format=json']);

        self::assertSame(1, $code);
        self::assertSame('', $stdout);
        self::assertStringContainsString('missing or unreadable', $stderr);
    }

    /**
     * @param list<string> $argv
     * @return array{0: int, 1: string, 2: string}
     */
    private function runCommand(array $argv): array
    {
        $stdout = fopen('php://temp', 'r+b');
        $stderr = fopen('php://temp', 'r+b');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        $command = new SyncCommand($this->config, $stdout, $stderr);
        $code = $command->run($argv);

        rewind($stdout);
        rewind($stderr);
        $out = (string) stream_get_contents($stdout);
        $err = (string) stream_get_contents($stderr);
        fclose($stdout);
        fclose($stderr);

        return [$code, $out, $err];
    }
}
