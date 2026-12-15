# Enrolment Sync — development handover and roadmap

> **Current checkpoint:** The import core, CLI, API, frontend, and fresh-start setup have been implemented. The sections below preserve the earlier roadmap and historical assumptions; they are not a current task checklist. The absent-enrolment policy in DEC-025 remains provisional and may require implementation changes after the challenge owner clarifies the source-of-truth requirement. Preview retention and cleanup also require an operational policy. See DECISIONS.md and README.md for current behaviour.

## 1. Purpose and authority
Build a SIS CSV enrolment synchronisation application for a developer coding challenge. The application must provide a web UI, CLI and small HTTP API using one shared PHP import core. Workflow: upload/read → parse → validate → preview diff → apply. The developer must understand and defend the implementation in a live walkthrough. AI assistance is allowed but must be honestly documented.

This handover records the prior planning conversation, not a fresh audit of the repository or a substitute for the original challenge. Read the original specification privately before implementation; reconcile differences with the developer. Do not publish confidential challenge materials.

## 2. Requirements baseline
- CSV required columns: email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at. Roles student/teacher/assistant; statuses active/suspended. Timestamps are ISO-8601 local Pacific/Auckland without offset; store UTC.
- Normalise names and email; email identifies people. Reject invalid records, report each problem with its row. Never overwrite stored data with older source timestamps. Same file imported twice must produce no further domain changes. Concurrent imports must be safe. Handle 200,000 rows with PHP memory_limit=128M.
- Each data record has action create/update/unchanged/skip/conflict and a reason. Preview clearly explains changes before apply. CLI JSON shape exactly {"rows":[{"line":1,"action":"create","reason":"ok"}]} (1-based data record number excluding header). Public reason codes: ok, invalid_email, missing_field, bad_date, ends_before_start, role_conflict_in_file, stale_source, duplicate_in_file.
- Reviewer dry-run rules on empty DB: validate first; invalid rows skip and do not participate in file checks. Same normalised email/course/role: first valid occurrence wins; later older source timestamp is stale_source, otherwise duplicate_in_file. Same normalised email/course with different valid roles: all such valid rows conflict. Confirm precedence for overlapping duplicate/conflict cases against original specification.
- Required CLI: php bin/sync import --file <csv> [--dry-run] [--format=json|text]; php bin/sync create-schema. Dry-run must not persist changes. JSON stdout must contain only JSON; diagnostics stderr. Handle missing/unreadable files, malformed CSV, invalid CLI arguments and DB failures.
- React TypeScript Vite UI: upload, preview/filter, apply, results, download rejects.csv. Small HTTP API. PostgreSQL 16 configurable connection. Docker Compose up starts working application. Automated tests, README, DECISIONS, AI_USAGE and genuine incremental git history. Optional MCP stdio preview/apply with token tied to file; defer until required scope complete.

## 3. Current progress (reported by developer)
Phases 1–3 complete; developer reports all integration tests passing. Phase 4 initial implementation was proposed but completion not confirmed. Verify actual files, git status and checks before continuing.

### Environment
Windows project D:\\belajar\\bikinWeb\\moddle\\enrolment-sync. Native PHP DLLs were blocked by Windows Smart App Control; Docker PHP chosen instead. Do not disable security controls. Root Dockerfile based on php:8.4-cli, installs pdo_pgsql, pgsql, intl, zip and Composer 2. PHP config UTC and 128M memory. Compose db PostgreSQL 16, api PHP, web Node 22. API/web commands may still be sleep infinity placeholders. Local ports 5432, 8080, 5173. .env ignored; .env.example tracked.

### Existing implementation
- composer.json/lock: Slim 4, slim/psr7, Symfony Console 7.4, PHPUnit 12, PHPStan 2 level 6, PHPCS 3 PSR-12. PSR-4 App\\ → src/, Tests\\ → tests/.
- phpunit.xml Unit and Integration suites; phpstan.neon, phpcs.xml, .editorconfig, .gitattributes.
- src/Database/DatabaseConfig.php, ConnectionFactory.php (PDO exceptions, native prepares, associative fetch, UTC session), SchemaManager.php (PHP owns transaction, rollback helper).
- database/schema.sql (no BEGIN/COMMIT; SchemaManager owns transaction), bin/sync, src/Console/CreateSchemaCommand.php, scripts/check-connection.php.
- Unit tests RuntimeConfigurationTest, DatabaseConfigTest. Integration tests DatabaseTestCase, ConnectionFactoryTest, SchemaManagerTest, DatabaseConstraintsTest. DatabaseTestCase has final protected PDO connection to avoid PHP 8.4 hook-related PHPStan error. Dedicated sync_test DB/role, TEST_DB_* environment, rollback after most tests. Expected prior suite count 35, but verify actual output.
- Manual test DB provisioning exists; automate/document fresh-clone setup before delivery.
- Starter sample/enrolments_sample.csv has 36 data rows, extra notes column. Prior manual expectation on empty DB: 32 create, 2 skip (invalid email row 5, missing last name row 10), 2 conflict (rows 15–16 same email after normalisation, different roles). Verify fixture and expected results, not yet an executed import test.

### Schema
Normalised tables: people (unique email, names, source timestamp), courses (unique course_code), enrolments (unique person_id/course_id, role, status, dates, source timestamp, required original schema conventions), import_jobs (filename, hash, status, base_revision, timestamps), import_rows (job/line PK, raw JSON, normalised fields, action/reason, validation_errors, change_details), sync_state (singleton revision). Inspect actual SQL for constraints and indexes. Keep normalised design, do not replace it with a flat enrolments table.

## 4. Accepted decisions and open questions
Read DECISIONS.md for authoritative project decisions. Current direction:
- Identity is normalised email + course code, role is an attribute. Role changes across files allowed if newer; conflicting roles within one file rejected.
- Email trim/lowercase; course code trim/preserve case; names trim/collapse whitespace, Unicode NFC, preserve case. Extra columns accepted; preserve raw data for rejects, ignore extra columns in domain logic.
- Retain absent enrolments for now; only explicit suspended status changes status. IMPORTANT: this is provisional because challenge says file is source of truth. Ask reviewer/developer about full snapshot scope, absent records, invalid rows and how absent-record changes appear in preview. Do not silently claim full snapshot compliance.
- Older timestamp skips; equal timestamp identical unchanged; equal timestamp differing data skip (reason mapping unresolved). Newer timestamp advances watermark even when other fields match. Person name freshness is independent of enrolment freshness; newest eligible row wins, equal timestamp preserves existing name, earliest among newest for new person. Preview must accurately reflect shared person changes, including effects across courses. Define eligibility and row attribution before implementation.
- Partial valid rows apply atomically; invalid/conflicting rows excluded. DB failures roll back all domain writes.
- Persistent web preview staging; CLI dry-run temporary staging only (confirm whether temporary DB writes satisfy strict wording). Preview based on consistent snapshot and sync_state revision. Apply locks revision row, checks preview freshness, rejects outdated previews, increments revision only for domain changes. All application writers use same locking protocol; unique constraints and timestamp guards provide additional protection.
- Unresolved: invalid role/status and malformed row reason mapping within exact public codes; validation precedence for multiple problems; duplicate/conflict precedence; stale comparisons; DST ambiguous/nonexistent local times and supported ISO formats; rejects.csv inclusion rules; empty/header-only file semantics; preview retention/cleanup. Resolve explicitly with developer, record decisions, test them. Never invent additional public codes without approval.

## 5. Remaining roadmap

### Phase 4 — CSV import foundation (current)
4A. Inspect/create Domain/ImportAction.php, ReasonCode.php, NormalisedEnrolment.php; Csv/CsvHeader.php, CsvRow.php and CsvRowTest. Backed enums with exact values, readonly DTO with DateTimeImmutable timestamps. Existing proposed code may already be present.
4B. Streaming CsvReader and CsvReadException. Generator with resource cleanup in finally; native fgetcsv with explicit empty escape parameter is proposed. Support BOM, CRLF/LF, quoted commas, escaped quotes, multiline records, reordered headers and extra columns. Detect missing/duplicate headers, unreadable/empty files, malformed quotes/column counts; fgetcsv alone is permissive, so design/test explicit malformed-input handling and bounded record size. Preserve raw values and logical data record numbers. Define blank-row policy. Never silently lose records.
4C. EmailNormaliser, NameNormaliser, DateTimeNormaliser; strict validation, Unicode handling, Pacific/Auckland → UTC, reject rollover dates, offsets where disallowed and DST gaps; decide ambiguous fold handling. Course/role/status normalisation explicit.
4D. ValidationError, ValidationResult, RowValidator. Collect all applicable field problems, deterministic primary reason, construct NormalisedEnrolment only when valid. Invalid rows excluded from later checks. Test valid/invalid email, missing fields, role/status, date formats/ranges, summer/winter timezone, DST, Unicode and messy fixture. Test large streaming input without collecting generator into array.
Exit: unit tests, lint, PHPStan, full suite pass; no domain writes or file-level diff yet. Report measured reader memory separately from end-to-end benchmark.

### Phase 5 — Shared import engine and diff
5A. Staging abstraction for persistent jobs and temporary dry-run rows; bounded batches (initial 500, measure), parameterised SQL, indexes. Avoid N+1 and PDO result buffering of all rows. Store detailed errors and changes. Handle malformed UTF-8 safely for JSONB.
5B. File-level classification using set-based SQL/window functions or equivalent bounded approach. Validation first, role conflicts across whole file, duplicate/stale ordering. Test conflicts far apart in large file and invalid rows excluded.
5C. DB diff classification: create/update/unchanged/skip/conflict, timestamp guards, shared person freshness and deterministic name updates. Preview old/new values and reasons. Compare normalised timestamps/fields. Ensure exact sample dry-run contract.
5D. Apply service: transaction, lock sync_state, compare base revision, reject stale preview, conditional writes, unique constraints, rollback on failure, idempotency. Atomic job status and domain writes where appropriate. Test same file twice, older/newer/equal timestamps, role changes, multiple courses, failure rollback, concurrent imports and stale preview. Use separate test cleanup strategy for committing/multi-connection tests.
Exit: shared engine tested independently of UI and CLI; no unresolved correctness issue hidden by documentation.

### Phase 6 — CLI and performance
Implement Symfony ImportCommand, required flags and formats, deterministic ordering, exact JSON contract, stream output via cursor/keyset pagination, no progress output on JSON stdout. Define exit codes for invalid arguments, file/DB failures and row rejects. Dry-run no persistent writes; test domain and job state before/after. Generate synthetic 200k-row fixture without committing huge data. Measure PHP peak memory and elapsed time under 128M for preview and apply; test distant duplicates/conflicts. Verify actual sample output and idempotency. Do not raise memory limit to pass.

### Phase 7 — HTTP API
Slim routes proposed (confirm contracts): POST /api/imports/preview, GET /api/imports/{id}, GET /api/imports/{id}/rows?action=skip&page=1&limit=50, POST /api/imports/{id}/apply, GET /api/imports/{id}/rejects.csv, GET /api/health. Thin handlers using shared core. Bounded pagination, clear HTTP errors, safe upload/temp cleanup, CSV formula injection protection, stale preview response (e.g. 409), repeat apply semantics. No PII in logs. API integration tests. Replace api placeholder command with working server; configure frontend proxy/CORS appropriately.

### Phase 8 — React frontend
React + TypeScript + Vite, Node 22. Simple functional UI, optional UI library only if justified. Upload → preview summary and paginated/filterable rows → explicit apply confirmation → results and rejects download. Show field changes, line numbers and reasons, loading/errors, stale preview recovery. Avoid loading all rows in browser. Strict types and accessible controls. Follow original client convention. Replace web placeholder command; verify Docker Compose startup and production build. Test main workflows.

### Phase 9 — Final verification and delivery
Automate or document repeatable schema and test DB setup from fresh clone. Ensure docker compose up starts db/api/web as required, with dependency install/startup strategy and health checks. Run full tests, lint, static analysis, frontend typecheck/build, sample CLI, 200k benchmark, concurrency and dry-run checks. README setup/config/UI/CLI/tests/troubleshooting, DECISIONS all ambiguities, AI_USAGE actual assistance and verified corrections. Review security, confidential material, git diff/history and deliverables. Optional MCP only after mandatory requirements pass. Prepare live walkthrough of architecture, SQL, validation, memory, concurrency and tradeoffs.

## 6. Milestone report template
For each milestone report: objective; files changed; implementation and rationale; decisions needing approval; exact verification commands and actual results; known limitations; suggested logical commit message; next milestone. Stop for developer review before moving on. Never commit/push automatically unless requested.
