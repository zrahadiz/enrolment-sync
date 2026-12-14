# Enrolment Sync: agent instructions

## Working agreement
- Read the original challenge specification (provided privately by the developer), docs/CONVENTIONS.md, DECISIONS.md, AI_USAGE.md, DEVELOPMENT_PLAN.md, README.md and existing code before editing. The original specification takes precedence over this handover. Flag discrepancies rather than silently resolving them.
- Inspect git status and recent history. Preserve existing work and do not reset, overwrite unrelated changes, or commit/push without permission.
- Work one milestone at a time. Explain the proposed changes, affected files, tradeoffs and tests. Stop after each milestone with actual verification results and remaining issues. The developer must be able to explain every line during a live walkthrough.
- Do not fabricate test results, AI mistakes, benchmarks or git history. Record actual AI assistance and verified corrections in AI_USAGE.md. Update DECISIONS.md for genuine ambiguity resolutions, subject to the developer's approval.
- Respect the original internal conventions in the supplied specification and starter files, including schema, logging and client conventions. Inspect the original git revision if starter comments were removed. Do not reproduce internal-only conventions in public documentation.

## Environment and architecture
- Windows host, Docker Desktop with Linux containers. PHP 8.4 and Composer run in the api container, not native Windows PHP. PostgreSQL 16 in db; Node 22 in web. Preserve starter Compose service names.
- PHP application at repository root, React TypeScript Vite frontend in web/. Existing dependencies: Slim 4, Slim PSR-7, Symfony Console 7.4, PDO PostgreSQL, PHPUnit 12, PHPStan level 6, PHP_CodeSniffer PSR-12.
- Shared import core for CLI and HTTP; keep controllers and commands thin. No duplicated import logic. Prefer straightforward typed code over speculative abstractions.
- PHP strict_types=1, PSR-12, no global state. TypeScript strict mode; no any without justification. UTF-8 without BOM, LF. Follow existing naming and autoloading (App\\ and Tests\\).
- Use parameterised SQL, bounded batches and streaming. Never load the entire CSV or all result rows into PHP memory. PHP memory_limit must remain 128M for the required performance test.
- Never expose credentials or raw personal data in logs. Treat uploaded CSV as untrusted. Use safe temporary paths, bounded input and safe CSV export. Do not send challenge files or data to external services.

## Verification
Run from the repository root:
```
docker compose exec api composer lint
docker compose exec api composer analyse
docker compose exec api composer test:unit
docker compose exec api composer test:integration
docker compose exec api composer test
```
Use `docker compose exec api php bin/sync create-schema` for schema initialisation. Integration tests use sync_test database and dedicated sync_test role; never run destructive tests against sync. Existing transaction-wrapped test base is not suitable for tests that commit or use concurrent connections; implement isolated cleanup for those tests. Do not weaken static analysis or tests to pass checks. Report commands not run and why.

## Scope control
Current focus: Phase 4 CSV import foundation. Inspect whether initial domain types and CsvRow tests already exist; do not assume they have been implemented. Do not start Phase 5 until Phase 4 is verified and approved. Optional MCP is last priority. See DEVELOPMENT_PLAN.md for acceptance criteria and unresolved requirements.
