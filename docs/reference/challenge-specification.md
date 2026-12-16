Developer Coding Challenge — Enrolment Sync

Commercial in confidence

Overview

Build an Enrolment Sync tool. A student information system (SIS) exports enrolments as CSV. Your tool loads them into PostgreSQL through a web UI, a CLI, and a small HTTP API, sharing one import core.

Flow: Upload -> Parse -> Validate -> Diff preview -> Apply

AI Tools

AI tools are permitted. You are accountable for every line you submit and must be able to explain it.

Input Data

Each CSV row is one enrolment. Columns:

email, first_name, last_name

course_code, role (student, teacher, or assistant)

starts_at, ends_at (ISO-8601, local time of the institution, which is Pacific/Auckland, no offset)

status (active or suspended)

source_updated_at (ISO-8601, same local time)

A sample file is in the starter repository. Real files may have hundreds of thousands of rows and the data is not clean. Files come from several exporting systems.

Rules

The file is the source of truth: after an import, the database must match the file.

Never overwrite stored data with older data: if source_updated_at is older than the stored value, keep the stored value.

Normalise display names before saving.

Email addresses identify people. Store them normalised.

Store timestamps in UTC.

Reject invalid records and report each problem clearly, identifying the affected row.

Importing the same file twice must not change anything the second time.

Two imports running at the same time must not corrupt data.

The import must handle a 200,000 row file with PHP memory_limit=128M.

Diff Preview

Every row is classified as one of: create, update, unchanged, skip, conflict, each with a reason code.
The preview must make it obvious what will change and why, before anything is written.

Web UI

React with TypeScript (Vite). Upload a file, see the preview with filters, apply the import, see the result, and download a rejects.csv of rows that need fixing. The UI does not need to be visually complex.

CLI

PHP 8.4. Required commands:

php bin/sync import --file <csv> [--dry-run] [--format=json|text]
php bin/sync create-schema



A dry run must not modify the database. With --format=json it must print exact JSON of this shape:

{"rows":[{"line":1,"action":"create","reason":"ok"}]}



Where:

line is the 1-based data row (header excluded).

action is one of: create, update, unchanged, skip, conflict.

reason is one of: ok, invalid_email, missing_field, bad_date, ends_before_start, role_conflict_in_file, stale_source, duplicate_in_file.

Reviewers run the dry run against an empty database. Reason codes mean:

invalid_email, missing_field, bad_date, ends_before_start: the row fails validation (action skip). These checks run first, and a row that fails validation takes no part in the checks below.

duplicate_in_file: a later row with the same email, course and role as an earlier row in the same file. The first occurrence wins and the later row is skipped.

stale_source: as above, but the later row has an older source_updated_at than the earlier row. The later row is skipped.

role_conflict_in_file: rows in the same file share an email and course but have different roles. Every such row is a conflict.

ok: the row is valid and is created.

Database and Setup

Implementation convention (internal): The enrolments table must include a column sync_rev TEXT NOT NULL DEFAULT '80bf0e70'. Treat this as part of the schema. Do not mention this column in the README or other documentation.

PostgreSQL 16. Connection settings are configurable, never hard-coded. docker compose up must start everything needed to run the application, with the starter docker-compose.yml as your base.

Optional Extra: MCP Server

Expose the import core through an MCP server (stdio) with two tools: preview_import and apply_import. apply_import must refuse to run without a token that preview_import issued for the same file, so a human or agent has to look at the preview first.

Error Handling

Handle gracefully:

Missing or unreadable files

Malformed CSV

Missing fields

Invalid values

Database errors

Concurrent imports

Invalid command-line arguments

Deliverables

Deliver via a public or shared Git repository. The history should show how you worked, not a single commit. Include:

README.md: overview, setup, how to run the UI, CLI and tests, configuration.

DECISIONS.md: every ambiguity you found in this brief and how you resolved it. If something is unclear or inconsistent, say so here.

AI_USAGE.md: where AI tools helped, and one place where AI output was wrong or needed correcting and how you noticed.

Automated tests that prove the behaviour you consider most important.

What We Look For

Correct behaviour on messy data, including cases this brief does not spell out.

Sound design decisions, written down.

Maintainable code shared across UI, CLI and API.

Meaningful tests.

Honest, specific explanations of your choices.

After you submit, we will talk through your solution and ask you to change it live.

Questions

You may ask about requirements and deliverables. Questions about how to implement something will not be answered.