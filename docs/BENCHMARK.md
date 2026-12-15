# Import benchmark

Run from the repository root, with the API and test database available:

```sh
docker compose exec -T api php scripts/benchmark-import.php 200000
```

The benchmark verifies that it is connected as the `sync_test` role to the `sync_test` database. It creates a randomly named schema and a private temporary directory, generates synthetic CSV records, runs the actual CLI dry run and apply, checks every JSON result, and removes its schema and temporary files. It does not use the application database. An abruptly terminated benchmark process may require manual cleanup of its isolated resources.

The fixture includes two valid role-conflict rows and two later duplicates placed at opposite ends of the file. One duplicate is older and the other is newer than its first occurrence. The expected output is 199,996 creates, two skips and two conflicts.

## Observed run

On 2026-12-14, using the project's PHP 8.4 container, PostgreSQL 16 and Docker Desktop Linux containers, the 200,000-record run completed with `memory_limit=128M`:

| CLI operation | Wall time | PHP peak allocated memory |
| --- | ---: | ---: |
| Dry run | 110.07 seconds | 4 MiB |
| Apply | 207.06 seconds | 4 MiB |

The dry run left the isolated domain and staging table counts and revision unchanged; the CLI uses a read-only PostgreSQL transaction for this path. After apply, the isolated database contained 199,996 people, 100 courses, 199,996 enrolments, one import job and 200,000 staged rows; the revision was 1. The benchmark verified each row of both JSON outputs. Output verification and fixture creation are outside the reported CLI wall times.

Peak memory is PHP's `memory_get_peak_usage(true)`, not the container's total resident memory. Times depend on the machine and environment. The benchmark harness was subsequently split into a helper and entry point to meet project lint rules; a 1,000-row smoke run verified the reorganized harness.

## Snapshot apply verification

On 2026-12-16, the 200,000-record benchmark completed again with the snapshot apply changes and `memory_limit=128M`. Dry run took 115.43 seconds and apply took 186.07 seconds; each reported 4 MiB peak PHP allocated memory. The expected row classifications and isolated database state were verified. The fixture contains rejected and conflicting records, so removal was withheld; this run does not measure a large deletion or a dry run against a large existing database.
