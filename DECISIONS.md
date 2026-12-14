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
