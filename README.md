# Enrolment Sync

Enrolment Sync imports a student information system (SIS) CSV into PostgreSQL. The web UI and CLI share the same PHP import core: read and validate records, preview the proposed changes, then apply eligible records in a transaction. The UI also provides a CSV download of skipped and conflicting records.

## Requirements and startup

Install Docker Desktop with Linux containers and Docker Compose. Run the following from the repository root:

```sh
docker compose up --build -d
docker compose logs -f api web
```

On first startup, the API container installs Composer dependencies and initializes the application schema. The web container installs its locked npm dependencies and starts Vite. Downloads can take several minutes; the application is ready when the API and web servers have started. Package registries must be reachable on first startup. Open **http://localhost:5173**. The API listens on **http://localhost:8080**.

If PHP dependencies change later, run `docker compose exec -T api composer install`; automatic installation is only triggered when `vendor/autoload.php` is missing. The web container runs `npm ci` each time it starts and keeps its dependencies in a Docker volume, while the source remains mounted from the checkout.

The default configuration is intended for local development. Ports are published to localhost, and the API has no authentication. Do not expose it publicly. To customize settings, copy `.env.example` to `.env` before starting. Change the local database password if appropriate. PostgreSQL initializes its user, password and database only when its data volume is first created; changing those variables later does not update an existing volume.

The schema command can be run explicitly after the API is ready:

```sh
docker compose exec -T api php bin/sync create-schema
```

Schema initialization is repeatable for the current schema; it is not a database migration system. To stop the containers while keeping the database volume, use `docker compose down`.

## Using the web UI

1. Choose a CSV file and select **Preview import**. A preview job is stored, but enrolments are not changed.
2. Review accepted and rejected records in their separate tables, with independent filters and pagination. Every row in a group with conflicting roles is rejected. **Download rejects.csv** exports skipped and conflicted rows in the input column order with one additional reason column.
3. Select **Apply import**, then **Confirm apply**. Eligible changes are applied together; skipped and conflicting rows are excluded. If another import makes the preview outdated, create a fresh preview before applying.

The preview lists existing enrolments with no matching validated record. Applying a clean complete snapshot removes those enrolments together with the other eligible changes. Removals are withheld when any row is invalid, conflicting or stale; an invalid row might correspond to an unmatched enrolment. A header-only file represents an empty snapshot and requires an additional acknowledgement before it can remove all enrolments.

When removals are planned, the unmatched-enrolment list must load before Apply is enabled. If it cannot be loaded, use **Try again** in that section.

Applying a preview changes the configured application database. The sample file at `sample/enrolments_sample.csv` is useful for trying the flow. On an empty database it produces 32 creates, two skips and two conflicts. The web and CLI exclude both conflicting rows.

Previews with selections from the former conflict-resolution workflow must be recreated before apply. The legacy selections table remains in place to detect them; already-applied imports are not reversed.

After updating an existing installation, run `docker compose exec -T api php bin/sync create-schema` to add the snapshot preview tables and verification columns. Existing previews without snapshot metadata require a fresh preview to see the list.

## CSV format and behaviour

Required headers are `email`, `first_name`, `last_name`, `course_code`, `role`, `starts_at`, `ends_at`, `status` and `source_updated_at`. Extra columns are accepted. Roles are student, teacher or assistant; statuses are active or suspended. Dates use local Pacific/Auckland time, without an offset, in `YYYY-MM-DDTHH:MM:SS` format with optional fractional seconds (one to six digits). Accepted dates are stored in UTC.

Email and names are normalized. Records are classified as create, update, unchanged, skip or conflict. Older source data does not overwrite newer stored data. Repeating an applied import does not make further domain changes. Input records have a default maximum size of 1 MiB; HTTP uploads have a maximum size of 100 MiB.

Each file is treated as a complete enrolment snapshot. The CSV has no snapshot-level timestamp, so an old file may omit a newer enrolment without producing a detectable stale row. Confirm that the file is current and complete before applying it. Rows with older source timestamps never overwrite newer stored values; any detected stale row withholds all removals. See [DECISIONS.md](DECISIONS.md) for the tradeoffs.

An empty file without a header is rejected. A valid header-only file has zero row results and requires explicit confirmation to remove the existing enrolments. Preview jobs and staged rows remain in the database, and no automatic retention cleanup is currently provided. Temporary files are normally removed, but abrupt termination can leave orphaned files; see DEC-031 before operating on real data.

## CLI

Paths passed to the CLI are inside the API container; the repository is mounted at `/app`. A dry run does not modify PostgreSQL:

```sh
docker compose exec -T api php bin/sync import --file /app/sample/enrolments_sample.csv --dry-run --format=json
docker compose exec -T api php bin/sync import --file /app/sample/enrolments_sample.csv --dry-run --format=text
```

Remove `--dry-run` to apply the eligible records to the configured application database. JSON results are written to standard output; diagnostics go to standard error.

When a dry run finds unmatched enrolments, their count and whether removals are allowed are written to standard error; use the web preview to inspect the individual enrolments. To apply a header-only snapshot, explicitly add `--allow-empty-snapshot`. Older previews without snapshot metadata, or with incomplete details for candidates that would be removed, are marked outdated and must be recreated.

The local HTTP endpoints are documented in [docs/API.md](docs/API.md).

## Tests and quality checks

PHP and Composer run inside the API container. Integration tests require a dedicated `sync_test` database owned by the non-superuser `sync_test` role; they must never run against the application database. For a **new local PostgreSQL volume using the default configuration**, create these once:

```sh
docker compose exec -T db psql -U sync -d postgres -c "CREATE ROLE sync_test LOGIN PASSWORD 'sync_test' NOSUPERUSER NOCREATEDB NOCREATEROLE"
docker compose exec -T db psql -U sync -d postgres -c "CREATE DATABASE sync_test OWNER sync_test"
```

If either already exists, do not recreate it blindly: verify that it is the dedicated test role/database, that the role owns the database and is not a superuser, and that its password matches `TEST_DB_PASSWORD`. With a customized PostgreSQL administrator, replace `-U sync` with that administrator. The tests enforce the names `sync_test` for both role and database. The default test password is for local development only.

```sh
docker compose exec -T api composer lint
docker compose exec -T api composer analyse
docker compose exec -T api composer test:unit
docker compose exec -T api composer test:integration
docker compose exec -T api composer test
docker compose exec -T web npm run typecheck
docker compose exec -T web npm run test
docker compose exec -T web npm run build
```

Integration tests use the dedicated database and some create and remove isolated schemas. The 200,000-record benchmark and its isolation requirements are described in [docs/BENCHMARK.md](docs/BENCHMARK.md).

## Troubleshooting

- Check `docker compose ps` and `docker compose logs api web db` if a service fails or dependencies are still installing. Check that the configured localhost ports are free.
- If a preview is outdated, create a new preview. Reapplying an already-applied preview does not repeat domain changes.
- On Windows, Vite polls for source changes in the container. If a browser is showing an old page, refresh it; a refresh returns the UI to file selection.
- The health endpoint checks the HTTP process, not database readiness. See [docs/API.md](docs/API.md) for API errors and reject-export details.
