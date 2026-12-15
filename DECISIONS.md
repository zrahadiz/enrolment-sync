# Decisions

This record starts at DEC-017; earlier planning did not leave numbered entries in the repository. The later entries below also capture relevant earlier working choices.

## DEC-017: Schema transaction ownership

**Status:** Accepted

Database schema initialisation transactions are managed by the PHP SchemaManager rather than by explicit BEGIN and COMMIT statements in the SQL file.

The SQL file contains schema definitions and initialisation statements, while the application controls transaction boundaries and error handling.

This centralises transaction ownership, makes rollback behaviour explicit, and improves testability.

Manual schema execution through PostgreSQL must use a single transaction to preserve atomic initialisation.

## DEC-018: Database integration test isolation

**Status:** Accepted

Database integration tests use a dedicated PostgreSQL database named sync_test and a separate non-superuser database role.

The development and test databases share the same PostgreSQL server to reduce local infrastructure complexity while maintaining database-level isolation.

Integration tests explicitly verify the configured database name and database user before executing schema initialisation or test operations.

Most database integration tests execute within a transaction that is rolled back after each test.

Tests that manage their own transactions, commit changes, or require multiple concurrent database connections must use a separate isolation and cleanup strategy.

The integration test database must never be used as the application's development or production database.

## DEC-019: Blank CSV records

**Status:** Accepted

Blank and space/tab-only logical data records are retained with their original data-record numbers. They are invalid individual records and will be classified as skip with reason missing_field by the validation/import stages. Reading continues with subsequent records. Whitespace-only content is retained without fabricating field values. A normal trailing record terminator does not create a blank record, and empty lines inside quoted fields remain part of the field.

## DEC-020: Maximum CSV record size

**Status:** Accepted

The reader defaults to a configurable maximum of 1,048,576 raw bytes per logical record. The count includes CSV syntax, embedded newlines, any terminating LF or CRLF, and a UTF-8 BOM when present in the header. The limit is checked during reading. An oversized record causes a file-level parsing failure identifying its logical record number; header errors use record 0. Unrecoverable parse failures must not result in partially applied enrolment changes.

## DEC-021: Local timestamp parsing

**Status:** Accepted

Timestamps use the offset-free form YYYY-MM-DDTHH:MM:SS with an optional fraction of one to six digits. Surrounding whitespace is trimmed. Longer fractions are rejected to avoid silently losing precision. Timestamps must represent valid calendar values and a unique local time in Pacific/Auckland; nonexistent daylight-saving times and repeated ambiguous times are rejected. Valid timestamps are converted to UTC.

## DEC-022: Row validation and public reason codes

**Status:** Accepted

Role and status values are trimmed and compared case-insensitively against their allowed values. All applicable field errors are retained. When several errors occur, the primary public reason is selected in this order: missing_field, invalid_email, bad_date, ends_before_start. Within a reason, errors follow the required field order.

The brief's fixed public reason list has no code for an invalid role, status or text encoding. These errors use missing_field as a compromise, with a specific field-level error explaining the actual problem; this stretches the literal meaning of that public code and should be clarified with the challenge owner. Text containing invalid UTF-8 or a NUL byte is rejected, because it cannot be safely stored as PostgreSQL text/JSON. Email syntax is checked with PHP's FILTER_VALIDATE_EMAIL, which does not accept internationalised email addresses.

## DEC-023: Staging dry runs and raw data

**Status:** Accepted

Persistent preview rows use PostgreSQL staging tables. A CLI dry run uses a private temporary SQLite file for staging and must not write to PostgreSQL. The temporary file is removed on normal cleanup and best-effort object destruction; abnormal termination may leave a file and requires an operational cleanup strategy. SQLite is a temporary processing store, not a replacement for the PostgreSQL application database.

Staged raw column names and values use a versioned, reversible base64 encoding inside JSON, preserving invalid UTF-8 and NUL bytes without placing them directly in PostgreSQL JSONB. The reject export decodes the values and protects spreadsheet consumers as described in DEC-029. The staging representation preserves decoded CSV fields, not the original CSV quoting or line terminators.

## DEC-024: File conflict and duplicate precedence

**Status:** Accepted

Validation happens before file-wide checks; invalid rows do not participate. When valid rows share a normalised email and course but contain different roles, every valid row in that group is a role conflict, including rows that would otherwise be duplicates. Otherwise the first valid email/course/role occurrence wins. Later occurrences with an older source timestamp than the first are stale; equal or newer occurrences are duplicates.

## DEC-025: Enrolments absent from a file

**Status:** Provisional

Retain existing enrolments that are absent from the imported file while the file's scope and missing-record behaviour are clarified. This does not establish compliance with the brief's statement that the file is the source of truth. Ask the challenge owner how to scope a snapshot, handle invalid rows, and represent absent-record changes in the preview before treating this requirement as resolved.

The developer has since approved a complete-snapshot direction: propose removal of absent enrolments, withhold removals when the file has invalid, conflicting or stale rows, and handle a header-only snapshot with additional confirmation. Rows classified as duplicate_in_file alone do not prevent removals. Web previews now save and display informational removal candidates, but apply still retains absent enrolments. CLI dry runs do not yet display removal candidates. Transactional deletion and empty-file confirmation remain to be implemented. A row-level timestamp cannot establish the age of an omission, so an old snapshot may remain undetectable.

## DEC-026: Database diff timestamps and shared names

**Status:** Accepted

An older enrolment timestamp is skipped. An equal timestamp with identical enrolment values is unchanged; equal timestamps with different enrolment values are skipped and explained in the change details. The fixed public reason list has no exact reason for the latter case, so stale_source is used as a documented compromise. A newer timestamp advances the enrolment watermark even when other fields match.

Only rows eligible for enrolment creation, update or unchanged can propose a shared person name. The newest eligible timestamp wins; ties choose the earliest data record. Existing person data changes only when that timestamp is newer than the person's stored timestamp. A person change includes its owner line and is shown on each eligible row for that person; it affects all enrolments of that person. Rows skipped for stale or equal-timestamp differences cannot change a name.

Preview lookups use a repeatable-read or serializable PostgreSQL snapshot. Temporary dry-run staging requires a read-only PostgreSQL transaction. Persistent preview results and their base revision are saved in the same transaction; the caller must commit or roll back that transaction. A savepoint rolls back staged diff writes if diff calculation fails. All writers must follow the revision protocol before apply can be considered concurrency-safe.

## DEC-027: Repeated and outdated preview applications

**Status:** Accepted

Applying an already-applied preview returns an already-applied result without changing domain data. An outdated preview is marked outdated and applies no domain changes; a fresh preview is required. Apply serialises application writers using the singleton revision row, verifies the preview against its base revision and stored values, and commits domain changes, job status and any revision increment together. The revision advances only when domain data changes.

## DEC-028: CLI result and exit status

**Status:** Accepted as the current working policy

The CLI exits successfully after a completed preview or import even when individual rows are skipped or conflicted; those outcomes are reported per row. A missing file or processing failure returns a non-zero status. Missing required command values or an unsupported output format return status 2. Symfony Console handles other invalid options. JSON output contains only the required rows object on standard output; diagnostics go to standard error.

## DEC-029: Reject CSV contents and byte recovery

**Status:** Accepted

The reject download contains all skipped and conflicted rows, including duplicate and stale rows. The developer chose original input columns in order followed by a single readable reason column. If an input header already uses `reason`, the added header is named `reject_reason` or given a unique suffix.

Invalid UTF-8 or NUL-containing values and headers are base64-encoded. Formula-like cells receive a leading apostrophe. The reason identifies affected 1-based column positions, so the original bytes can be recovered when a reject row exists. A blank logical record is identified in its reason; empty placeholders keep the output aligned with the header. Header-only imports do not retain their original header, and exports with no rejected rows cannot include recovery hints for exceptional header bytes.

## DEC-030: Empty and header-only files

**Status:** Provisional working policy

An empty file is invalid because it has no header. A file containing a valid header and no data records is accepted with zero row results. A dry run does not write to PostgreSQL; applying it records an import job but does not change enrolments or the domain revision. This follows the current provisional policy of retaining absent enrolments (DEC-025); the outcome must be revisited if an empty snapshot is supposed to remove or suspend existing enrolments.

## DEC-031: Preview and temporary-file retention

**Status:** Current implementation; retention requirements unresolved

Preview jobs and their staged rows persist in PostgreSQL, including after apply or when outdated. There is no automatic expiry or cleanup command. This keeps results and reject exports available but can increase storage use and retain personal data. A deployment needs an agreed retention period and a safe cleanup process before handling real data.

Temporary upload, staging and diff files are removed during normal cleanup. An abrupt process termination can leave files with the prefixes sync_upload_, sync_stage_ or sync_diff_ in the configured system temporary directory. Operators should remove only confirmed orphaned files when no import is using them, in accordance with their retention policy. Do not delete active temporary files or unrelated system files.

## DEC-032: Identity, normalization and partial imports

**Status:** Accepted working policy

Normalized email identifies a person. A normalized email and course code identify an enrolment; role is an enrolment attribute rather than part of its database identity. Role changes between files are permitted when the incoming data is eligible and newer, while conflicting roles within one file are handled under DEC-024.

Email is trimmed and lowercased. Course codes are trimmed and retain case. Names use Unicode NFC, collapse whitespace and retain case. Extra CSV columns are accepted and preserved for reject export but do not update domain fields.

Invalid and conflicting rows are excluded while eligible rows can be applied together. A database failure rolls back domain writes in the apply transaction. This partial-import policy does not resolve how invalid rows should affect a full-snapshot interpretation of the file.

## DEC-033: Interactive resolution of role conflicts

**Status:** Superseded: the developer confirmed that the challenge requires every row in the group to be a conflict.

The original classification treats every valid row in a conflicting email and course group as a conflict (DEC-024). That remains the initial preview and CLI behaviour. In the web workflow, the developer chose to resolve each group separately, in order of its earliest data-record number. The user selects exactly one valid row; every other row in the group remains rejected, including any duplicates. The selected row is still subject to the normal database timestamp and change checks and can be skipped as stale.

This interactive choice permits one row that the original brief says must be marked as a conflict. It is an explicit product decision pending clarification from the challenge owner, not a claim that the brief requires this behaviour. Choices are saved with the preview. Once all groups have choices, the whole database diff is recalculated against one consistent snapshot, without applying domain changes. HTTP apply requires all choices and still checks the preview revision. The CLI continues to exclude all role-conflicting rows without prompting. Preview retention under DEC-031 also applies to these saved choices.

The interactive selection workflow has since been removed. Both web and CLI retain all role-conflicting rows as conflicts. Unapplied previews with saved selections are marked outdated on apply and require a fresh preview; existing applied changes are not reversed. The legacy selection table is retained so older previews can be detected without deleting data.
