## DEC-017: Schema transaction ownership

**Status:** Accepted

Database schema initialisation transactions are managed by the PHP SchemaManager rather than by explicit BEGIN and COMMIT statements in the SQL file.

The SQL file contains schema definitions and initialisation statements, while the application controls transaction boundaries and error handling.

This centralises transaction ownership, makes rollback behaviour explicit, and improves testability.

Manual schema execution through PostgreSQL must use a single transaction to preserve atomic initialisation.
