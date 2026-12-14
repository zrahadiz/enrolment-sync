# Architecture and Implementation Decisions

This document records architectural decisions, requirement interpretations, assumptions, and implementation trade-offs for Enrolment Sync.

## DEC-001: Normalised database architecture

**Status:** Accepted

The domain database separates people, courses, and enrolments into individual relational tables.

This reduces duplication of personal information and maintains referential integrity.

Import staging records intentionally retain a denormalised structure because they represent potentially invalid or incomplete source data.

## DEC-002: Person and enrolment identity

**Status:** Accepted

A person is uniquely identified by a normalised email address.

A course is uniquely identified by its course code.

An enrolment is uniquely identified by the combination of a person and a course. Role is an attribute of an enrolment rather than part of its identity.

Different roles for the same person and course within one source file are treated as conflicts. A newer valid source record may change an existing enrolment's role.

## DEC-003: Missing enrolments

**Status:** Accepted assumption, pending requirement clarification

The application performs non-destructive, row-based synchronisation.

Existing enrolments absent from an incoming CSV are retained without modification.

Although the CSV is described as the source of truth, the requirements do not explicitly define the scope of each export or how missing enrolments should be reconciled.

Automatically deleting or suspending missing enrolments could cause unintended changes when importing partial exports.

An enrolment may be suspended through an explicit incoming record with a suspended status.

If complete-snapshot reconciliation is required, the snapshot scope and missing-record behaviour must be clarified.

## DEC-004: Source timestamp protection

**Status:** Accepted

Older source records must not overwrite newer stored data.

Records with equal source timestamps and different source values are skipped to protect existing information.

Records with equal timestamps and identical effective source values are unchanged.

Newer source timestamps advance the stored freshness watermark even when other source fields remain identical.

## DEC-005: Personal information freshness

**Status:** Accepted implementation decision

People have independent source timestamps because one person may appear in multiple course enrolments.

The newest eligible source record determines personal information.

When equally recent source records disagree, existing personal information at that timestamp is preserved. For a new person, the earliest eligible CSV row among the newest records is selected deterministically.

Changes to shared personal information must be represented in the import preview.

## DEC-006: Email normalisation

**Status:** Accepted

Email addresses are trimmed and converted to lowercase before identity matching.

Validation is performed against the normalised value.

## DEC-007: Course code normalisation

**Status:** Accepted

Course codes are trimmed but retain their original letter case.

Course identifiers differing only by letter case are treated as distinct courses.

## DEC-008: Display name normalisation

**Status:** Accepted

Display names are trimmed, consecutive whitespace is collapsed, and Unicode is normalised to NFC.

Original letter casing is preserved.

## DEC-009: Timestamp interpretation

**Status:** Accepted

Source timestamps are interpreted as local times in the Pacific/Auckland timezone and converted to UTC.

PostgreSQL TIMESTAMPTZ columns represent absolute instants.

Application database sessions use UTC.

## DEC-010: Partial import behaviour

**Status:** Accepted

Valid source records may be applied even when other records are rejected.

Rejected records are reported individually and must not modify domain data.

Accepted changes are applied within a single transaction. Unexpected database failures roll back the transaction.

## DEC-011: Additional CSV columns

**Status:** Accepted

Additional CSV columns are accepted but ignored for synchronisation purposes.

Original parsed field values may be retained temporarily for rejection reporting.

## DEC-012: Memory-efficient import processing

**Status:** Accepted architecture, pending performance verification

CSV records are processed incrementally and inserted into database-backed staging using bounded batches.

Database queries perform duplicate detection, role conflict detection, and comparison with existing domain records.

CLI results are streamed and web preview results are paginated.

The implementation must be verified with a 200,000-row dataset under a PHP memory limit of 128 MB.

## DEC-013: Preview persistence and dry-run isolation

**Status:** Accepted implementation assumption

Web previews persist import metadata, staged records, and row-level diff results so that preview and apply can occur in separate HTTP requests.

CLI dry runs use temporary staging and must not leave persistent changes in the database.

This assumes session-local temporary database operations are permitted during dry runs.

## DEC-014: Concurrency and outdated previews

**Status:** Accepted

A database revision counter coordinates import operations.

Preview generation captures a consistent database snapshot and its revision.

Apply operations acquire a database row lock and verify the preview revision before modifying domain data.

An outdated preview is rejected and must be regenerated.

The revision increases only when synchronised domain data changes.

All domain writes must pass through the shared synchronisation service.

## DEC-015: Shared import engine

**Status:** Accepted

The HTTP API and CLI use the same import services, validation rules, diff engine, and database access layer.

Entry points are responsible for input handling and result presentation rather than implementing separate synchronisation logic.

## DEC-016: Import history and staging retention

**Status:** Proposed

Import metadata and staged records are retained temporarily to support previews, application results, and rejection exports.

Expired import data should be removed through a defined cleanup mechanism.

The retention period and cleanup implementation will be determined during API development.
