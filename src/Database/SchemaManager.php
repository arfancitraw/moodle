<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use PDO;

/**
 * Manages idempotent PostgreSQL 16 schema creation for Enrolment Sync.
 */
final class SchemaManager
{
    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    /**
     * Create the enrolments table and supporting indexes if they do not already exist.
     */
    public function createSchema(): void
    {
        $statements = [
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS enrolments (
                id BIGSERIAL PRIMARY KEY,
                email VARCHAR(320) NOT NULL,
                first_name VARCHAR(150) NOT NULL,
                last_name VARCHAR(150) NOT NULL,
                course_code VARCHAR(100) NOT NULL,
                role VARCHAR(32) NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
                starts_at TIMESTAMPTZ NOT NULL,
                ends_at TIMESTAMPTZ NOT NULL,
                status VARCHAR(32) NOT NULL CHECK (status IN ('active', 'suspended')),
                source_updated_at TIMESTAMPTZ NOT NULL,
                sync_rev TEXT NOT NULL DEFAULT '80bf0e70',
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
                CONSTRAINT uq_enrolments_email_course_role UNIQUE (email, course_code, role)
            )
            SQL,
            <<<'SQL'
            CREATE INDEX IF NOT EXISTS idx_enrolments_email_course
                ON enrolments (email, course_code)
            SQL,
            <<<'SQL'
            CREATE INDEX IF NOT EXISTS idx_enrolments_course_code
                ON enrolments (course_code)
            SQL,
        ];

        $this->pdo->beginTransaction();

        try {
            foreach ($statements as $sql) {
                $this->pdo->exec($sql);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
