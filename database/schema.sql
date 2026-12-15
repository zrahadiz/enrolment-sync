CREATE TABLE IF NOT EXISTS people (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    email TEXT NOT NULL UNIQUE,
    first_name TEXT NOT NULL,
    last_name TEXT NOT NULL,
    source_updated_at TIMESTAMPTZ NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),

    CONSTRAINT people_email_not_empty
        CHECK (BTRIM(email) <> ''),

    CONSTRAINT people_first_name_not_empty
        CHECK (BTRIM(first_name) <> ''),

    CONSTRAINT people_last_name_not_empty
        CHECK (BTRIM(last_name) <> '')
);

CREATE TABLE IF NOT EXISTS courses (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    course_code TEXT NOT NULL UNIQUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),

    CONSTRAINT courses_code_not_empty
        CHECK (BTRIM(course_code) <> '')
);

CREATE TABLE IF NOT EXISTS enrolments (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    person_id BIGINT NOT NULL,
    course_id BIGINT NOT NULL,
    role TEXT NOT NULL,
    starts_at TIMESTAMPTZ NOT NULL,
    ends_at TIMESTAMPTZ NOT NULL,
    status TEXT NOT NULL,
    source_updated_at TIMESTAMPTZ NOT NULL,
    sync_rev TEXT NOT NULL DEFAULT '80bf0e70',
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),

    CONSTRAINT enrolments_person_fk
        FOREIGN KEY (person_id)
        REFERENCES people (id)
        ON DELETE RESTRICT,

    CONSTRAINT enrolments_course_fk
        FOREIGN KEY (course_id)
        REFERENCES courses (id)
        ON DELETE RESTRICT,

    CONSTRAINT enrolments_identity_unique
        UNIQUE (person_id, course_id),

    CONSTRAINT enrolments_role_valid
        CHECK (role IN ('student', 'teacher', 'assistant')),

    CONSTRAINT enrolments_status_valid
        CHECK (status IN ('active', 'suspended')),

    CONSTRAINT enrolments_date_range_valid
        CHECK (ends_at >= starts_at)
);

-- ============================================================
-- Import processing tables
-- ============================================================

CREATE TABLE IF NOT EXISTS import_jobs (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    filename TEXT NOT NULL,
    file_hash TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending',
    base_revision BIGINT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    applied_at TIMESTAMPTZ,

    CONSTRAINT import_jobs_status_valid
        CHECK (
            status IN (
                'pending',
                'processing',
                'previewed',
                'applying',
                'applied',
                'failed',
                'outdated'
            )
        ),

    CONSTRAINT import_jobs_hash_valid
        CHECK (file_hash ~ '^[a-f0-9]{64}$'),

    CONSTRAINT import_jobs_revision_valid
        CHECK (base_revision >= 0)
);

CREATE TABLE IF NOT EXISTS import_rows (
    import_job_id BIGINT NOT NULL,
    line_number BIGINT NOT NULL,

    raw_data JSONB NOT NULL,

    email TEXT,
    first_name TEXT,
    last_name TEXT,
    course_code TEXT,
    role TEXT,
    starts_at TIMESTAMPTZ,
    ends_at TIMESTAMPTZ,
    status TEXT,
    source_updated_at TIMESTAMPTZ,

    action TEXT,
    reason TEXT,

    validation_errors JSONB NOT NULL DEFAULT '[]'::JSONB,
    change_details JSONB NOT NULL DEFAULT '{}'::JSONB,

    PRIMARY KEY (import_job_id, line_number),

    CONSTRAINT import_rows_job_fk
        FOREIGN KEY (import_job_id)
        REFERENCES import_jobs (id)
        ON DELETE CASCADE,

    CONSTRAINT import_rows_line_valid
        CHECK (line_number > 0),

    CONSTRAINT import_rows_action_valid
        CHECK (
            action IN (
                'create',
                'update',
                'unchanged',
                'skip',
                'conflict'
            )
        ),

    CONSTRAINT import_rows_reason_valid
        CHECK (
            reason IN (
                'ok',
                'invalid_email',
                'missing_field',
                'bad_date',
                'ends_before_start',
                'role_conflict_in_file',
                'stale_source',
                'duplicate_in_file'
            )
        ),

    CONSTRAINT import_rows_result_complete
        CHECK (
            (action IS NULL AND reason IS NULL)
            OR
            (action IS NOT NULL AND reason IS NOT NULL)
        ),

    CONSTRAINT import_rows_errors_valid
        CHECK (JSONB_TYPEOF(validation_errors) = 'array'),

    CONSTRAINT import_rows_changes_valid
        CHECK (JSONB_TYPEOF(change_details) = 'object')
);

CREATE TABLE IF NOT EXISTS import_conflict_resolutions (
    import_job_id BIGINT NOT NULL,
    group_line_number BIGINT NOT NULL,
    selected_line_number BIGINT NOT NULL,
    PRIMARY KEY (import_job_id, group_line_number),
    CONSTRAINT conflict_resolution_group_fk
        FOREIGN KEY (import_job_id, group_line_number)
        REFERENCES import_rows (import_job_id, line_number) ON DELETE CASCADE,
    CONSTRAINT conflict_resolution_selected_fk
        FOREIGN KEY (import_job_id, selected_line_number)
        REFERENCES import_rows (import_job_id, line_number) ON DELETE CASCADE
);

-- Snapshot candidates are saved with the preview so later database changes
-- cannot silently change what the user was shown.
CREATE TABLE IF NOT EXISTS import_snapshot_previews (
    import_job_id BIGINT PRIMARY KEY REFERENCES import_jobs (id) ON DELETE CASCADE,
    disposition TEXT NOT NULL CHECK (disposition IN ('allowed', 'withheld', 'empty'))
);

CREATE TABLE IF NOT EXISTS import_snapshot_removals (
    import_job_id BIGINT NOT NULL REFERENCES import_snapshot_previews (import_job_id) ON DELETE CASCADE,
    enrolment_id BIGINT NOT NULL,
    email TEXT NOT NULL,
    first_name TEXT NOT NULL,
    last_name TEXT NOT NULL,
    course_code TEXT NOT NULL,
    role TEXT NOT NULL,
    status TEXT NOT NULL,
    PRIMARY KEY (import_job_id, enrolment_id)
);

-- Older stored previews leave these fields NULL and must be recreated before apply.
ALTER TABLE import_snapshot_removals ADD COLUMN IF NOT EXISTS starts_at TIMESTAMPTZ;
ALTER TABLE import_snapshot_removals ADD COLUMN IF NOT EXISTS ends_at TIMESTAMPTZ;
ALTER TABLE import_snapshot_removals ADD COLUMN IF NOT EXISTS source_updated_at TIMESTAMPTZ;
ALTER TABLE import_snapshot_removals ADD COLUMN IF NOT EXISTS person_source_updated_at TIMESTAMPTZ;

-- ============================================================
-- Synchronisation control
-- ============================================================

CREATE TABLE IF NOT EXISTS sync_state (
    id SMALLINT PRIMARY KEY DEFAULT 1,
    revision BIGINT NOT NULL DEFAULT 0,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),

    CONSTRAINT sync_state_singleton
        CHECK (id = 1),

    CONSTRAINT sync_state_revision_valid
        CHECK (revision >= 0)
);

INSERT INTO sync_state (id, revision)
VALUES (1, 0)
ON CONFLICT (id) DO NOTHING;

-- ============================================================
-- Indexes
-- ============================================================

CREATE INDEX IF NOT EXISTS idx_enrolments_course_id
    ON enrolments (course_id);

CREATE INDEX IF NOT EXISTS idx_import_rows_identity
    ON import_rows (
        import_job_id,
        email,
        course_code,
        role,
        line_number
    );

CREATE INDEX IF NOT EXISTS idx_import_rows_action
    ON import_rows (
        import_job_id,
        action,
        line_number
    );

CREATE INDEX IF NOT EXISTS idx_import_jobs_created_at
    ON import_jobs (created_at DESC);

