# AI Usage

## AI-assisted development

ChatGPT was used to assist with architecture discussions, implementation planning, code suggestions, and explanations of PHP and PostgreSQL behaviour.

Suggested implementations are reviewed and verified using static analysis, automated tests, and manual execution.

## Example 1: Schema transaction management

The initial AI-assisted SchemaManager implementation executed a SQL file containing explicit BEGIN and COMMIT statements, while PHP was responsible for rolling back failed schema operations.

During verification, PHPStan reported an if.alwaysFalse error for the transaction state check in the exception handler.

The implementation was revised to centralise transaction ownership in PHP and separate rollback handling into a dedicated method.

The revised implementation requires verification through PHPStan, PHPUnit, repeated schema initialisation, and integration tests covering transaction rollback.

## Phase 4A: Import foundation

Codex assisted with reviewing the challenge and repository, planning Phase 4, and implementing the initial import types and CSV row representation. The developer reviews the design and code, and verification results are reported alongside the milestone.

## Phase 4B: CSV reader

Codex discussed bounded record reading and blank-record handling with the developer, who chose the documented policies, and assisted with implementing and testing the streaming reader.

## Phase 4C: Normalisation

Codex assisted with implementing and testing email, name, course code and timestamp normalisation. The developer chose the timestamp format, precision and daylight-saving ambiguity policies.

The first timestamp implementation included a defensive false check on Auckland timezone transitions. PHPStan reported that this check was always false for the named timezone; the redundant branch was removed and the checks were rerun.

## Phase 4D: Row validation

Codex assisted with the validation design and implementation. The developer chose the public reason-code compromise, validation precedence and role/status case handling after discussing the ambiguity in the brief.

## Phase 5A: Staging foundation

Codex assisted with the staging design and implementation. The developer approved temporary SQLite staging for dry runs and reversible byte-safe storage of raw fields.

## Phase 5B: File-wide classification

Codex assisted with the SQL classification and tests. The developer approved giving role conflicts precedence over duplicates when both apply to the same email and course.

## Phase 5C: Snapshot lookup

Codex assisted with the bounded PostgreSQL snapshot reader and database diff implementation. The developer chose the equal-timestamp reason and restricted shared-name candidates to eligible rows. Tests include an injected staged-write failure to check rollback and a separate-connection snapshot check.

## Phase 5D: Applying a preview

Codex assisted with the transactional apply service and tests. The developer chose the already-applied response and outdated-preview status.

The initial integration-test helper was named count, which conflicted with a final PHPUnit method. The test run and PHPStan exposed the conflict, and the helper was renamed. PHPStan also flagged an inline transaction-state check; rollback was moved to a helper, following the existing schema-management pattern.

## Phase 6A: Import CLI

Codex assisted with the shared import runner, CLI command and separate-process integration tests. PHPStan identified a redundant null check in the initial runner, which was removed before verification.

## Phase 6B: Performance measurement

Codex assisted with the synthetic CLI benchmark and bounded diff-batch tuning. The first 200,000-row dry run passed, but the benchmark was stopped during apply after the overall run had exceeded ten minutes while processing 10-row diff batches. Cleanup of its isolated schema and temporary directory was verified. The batch limit was raised to 200 while retaining the encoded-byte cap, and a fresh 200,000-row run completed successfully.

## Phase 7A: HTTP foundation

Codex assisted with the Slim application entry point, liveness endpoint, container server command and route tests.

PHPStan reported that the initial Slim application return type lacked its generic type. The factory was revised to construct the application with an explicit response factory and document the container type before rerunning the checks.

## Phase 7B: HTTP preview and retrieval

Codex assisted with reusing the import staging core for HTTP previews, bounded uploads, paginated result retrieval and their tests.

PHPStan reported the initial upload loop's repeated EOF check as always true. The loop was restructured to check EOF after an empty read, and the analysis and upload tests were rerun.

## Phase 7C: HTTP apply and reject export

Codex assisted with connecting the transactional apply service to HTTP and with the bounded reject CSV exporter and tests. The developer chose to include all skipped and conflicted rows and to preserve invalid field bytes using base64 with column positions.

## Phase 8A: Frontend preview

Codex assisted with the React and TypeScript setup, CSV upload and paginated preview interface, API integration, and frontend tests. Apply and reject download controls are reserved for a later milestone.

## Phase 8B: Frontend apply and results

Codex assisted with the apply confirmation and result states, outdated-preview recovery, reject download link, and frontend workflow tests.

The developer reported that the running page did not show the new apply controls. Codex confirmed that Vite was serving an older transformed module despite the updated source, and enabled file polling for the Windows-to-container development setup.

## Phase 9A: Setup and documentation

Codex assisted with making first-start dependency and schema setup explicit, documenting local use and the isolated test database, and checking the startup workflow.

In a fresh Windows-mounted checkout, Vitest workers timed out twice before running tests; both fork and thread worker modes were affected. The same frontend tests passed in a container-local copy. Codex moved frontend dependencies to a Docker volume to reduce dependency access through the Windows mount, and verified the setup again.

## Phase 9B: Acceptance review

Codex assisted with a browser-to-database acceptance check using synthetic data in a separate local Compose project, documented the existing empty-file and retention behaviour, and added an integration test for empty and header-only imports. The source-of-truth behaviour remains provisional pending clarification from the challenge owner.

## Frontend maintainability refactor

Codex assisted with separating the upload, apply and preview display into React components while keeping the import workflow state in the application. A test was added for retrying a failed preview-row request.

## Staging maintainability refactor

Codex assisted with extracting file-wide classification from the staging coordinator and naming existing batch and pagination limits. An integration test verifies that classification remains inside the caller's transaction.

## Diff maintainability refactor

Codex assisted with separating shared-person result assembly from database diff orchestration, naming existing batch limits, and adding focused tests for timestamp, skip and malformed-data cases.

The first lint run flagged one overlong test line; it was reformatted before rerunning lint.

## Preview-row loading refactor

Codex assisted with separating preview-row requests, filtering, pagination and retry state into a React hook. An interaction test checks that changing the filter aborts the previous in-flight request.

## Upload interaction refactor

Codex assisted with moving file-input and drag-and-drop interactions into the upload panel while keeping file-size validation in the application. Tests cover dropped files and the size limit.

## Apply workflow refactor

Codex assisted with grouping apply confirmation, result and error state in a React hook. An interaction test verifies retrying after a connection failure when the server reports that the preview was already applied.

## Reject export refactor

Codex assisted with separating reject-field encoding and spreadsheet escaping from CSV streaming. Unit tests check byte recovery, header encoding and formula protection.

## Review tables and reject format

Codex assisted with separating accepted and rejected preview rows into independently paginated tables and changing the reject CSV format. The developer chose original input columns followed by a readable reason; encoded bytes and spreadsheet-escaped positions are identified in that reason where needed.

## Interactive conflict resolution

Codex assisted with designing and implementing sequential conflict choices, persisted selections, a recalculated preview and a browser dialog. The developer chose one row per normalized person and course, with all other rows rejected. This is recorded as an explicit departure from the original all-rows-conflict requirement pending clarification. Initial verification found the schema table-list test needed the new table and that a new test fixture omitted the sample file's extra column; both were corrected. Vitest's default worker timed out on the mounted workspace, so the same tests were also run with a thread pool and from a temporary container directory.

## Swiss editorial interface

Codex assisted with restyling the existing interface using a Swiss editorial visual direction and responsive layouts. The existing import interactions were retained.

## Restoring the conflict rule

After the developer confirmed the challenge requires every row in a role-conflict group to remain a conflict, Codex assisted with removing interactive selection and protecting older previews that contain saved selections.

The first lint run found an overlong line in the new integration test; it was reformatted before rerunning lint.

## Snapshot synchronization foundation

Codex assisted with a first-stage removal safety policy and its tests after the developer approved snapshot synchronization. This foundation is not yet connected to preview or apply.

The first lint run flagged the formatting of a multiline loop in the new unit test; it was rewritten before lint was rerun.

## Snapshot removal preview

Codex assisted with connecting the safety policy to a persisted, paginated web preview of missing enrolments. Applying removals is not yet implemented. The first lint run flagged an overlong method declaration, which was reformatted before rerunning lint.

A later lint run caught an extra blank line after the builder was simplified; it was removed.

## Snapshot apply

Codex assisted with connecting snapshot removals to transactional apply, adding an explicit empty-file confirmation, and testing the safeguards. The developer approved the complete-snapshot and withheld-removal policies.

The first lint run flagged an overlong CLI call; it was reformatted before rerunning lint.

The first frontend test run found duplicate React keys after adding confirmation reset behavior; distinct keys were assigned to the two preview panels.

## Removal preview availability

During the final review, Codex identified that apply remained available after the removal list failed to load. A regression test reproduced the issue before the UI was changed to require a successful removal-list response when removals are planned.
