<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Config\AppConfig;
use EnrolmentSync\Database\Connection;
use EnrolmentSync\Database\SchemaManager;
use PDO;
use PHPUnit\Framework\TestCase;

final class SchemaManagerTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $loadConfig = require dirname(__DIR__, 2) . '/config/config.php';
        /** @var AppConfig $config */
        $config = $loadConfig();
        $this->pdo = Connection::create($config);
    }

    public function testCreateSchemaIsIdempotentAndSetsUtcTimezone(): void
    {
        $timezone = $this->pdo->query('SHOW TIME ZONE')->fetchColumn();
        self::assertSame('UTC', $timezone);

        $manager = new SchemaManager($this->pdo);
        $manager->createSchema();
        $manager->createSchema();

        $columns = $this->pdo->query(
            "SELECT column_name, data_type, column_default
             FROM information_schema.columns
             WHERE table_schema = 'public' AND table_name = 'enrolments'"
        )->fetchAll();

        $byName = [];
        foreach ($columns as $column) {
            $byName[$column['column_name']] = $column;
        }

        self::assertArrayHasKey('id', $byName);
        self::assertArrayHasKey('email', $byName);
        self::assertArrayHasKey('first_name', $byName);
        self::assertArrayHasKey('last_name', $byName);
        self::assertArrayHasKey('course_code', $byName);
        self::assertArrayHasKey('role', $byName);
        self::assertArrayHasKey('starts_at', $byName);
        self::assertArrayHasKey('ends_at', $byName);
        self::assertArrayHasKey('status', $byName);
        self::assertArrayHasKey('source_updated_at', $byName);
        self::assertArrayHasKey('sync_rev', $byName);
        self::assertArrayHasKey('created_at', $byName);
        self::assertArrayHasKey('updated_at', $byName);

        self::assertSame('timestamp with time zone', $byName['starts_at']['data_type']);
        self::assertSame('timestamp with time zone', $byName['ends_at']['data_type']);
        self::assertSame('timestamp with time zone', $byName['source_updated_at']['data_type']);
        self::assertStringContainsString('80bf0e70', (string) $byName['sync_rev']['column_default']);
    }
}
