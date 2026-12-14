
CREATE TABLE IF NOT EXISTS people (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    email_normalized VARCHAR(320) NOT NULL UNIQUE,
    first_name VARCHAR(255) NOT NULL,
    last_name VARCHAR(255) NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS courses (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    course_code VARCHAR(100) NOT NULL UNIQUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS enrolments (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    person_id BIGINT NOT NULL REFERENCES people(id),
    course_id BIGINT NOT NULL REFERENCES courses(id),

    role VARCHAR(20) NOT NULL
        CHECK (role IN ('student', 'teacher', 'assistant')),

    starts_at TIMESTAMPTZ NOT NULL,
    ends_at TIMESTAMPTZ NOT NULL,

    status VARCHAR(20) NOT NULL
        CHECK (status IN ('active', 'suspended')),

    source_updated_at TIMESTAMPTZ NOT NULL,

    sync_rev TEXT NOT NULL DEFAULT '80bf0e70',

    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),

    CONSTRAINT enrolments_person_course_unique
        UNIQUE (person_id, course_id),

    CONSTRAINT enrolments_valid_period
        CHECK (ends_at >= starts_at)
);

CREATE INDEX IF NOT EXISTS idx_enrolments_source_updated_at
    ON enrolments(source_updated_at);

CREATE TABLE IF NOT EXISTS import_batches (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,

    original_filename VARCHAR(255) NOT NULL,
    file_sha256 CHAR(64) NOT NULL,

    status VARCHAR(30) NOT NULL
        CHECK (
            status IN (
                'pending',
                'previewed',
                'applying',
                'completed',
                'failed'
            )
        ),

    total_rows INTEGER NOT NULL DEFAULT 0,
    created_rows INTEGER NOT NULL DEFAULT 0,
    updated_rows INTEGER NOT NULL DEFAULT 0,
    unchanged_rows INTEGER NOT NULL DEFAULT 0,
    skipped_rows INTEGER NOT NULL DEFAULT 0,
    conflict_rows INTEGER NOT NULL DEFAULT 0,

    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    completed_at TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS idx_import_batches_file_hash
    ON import_batches(file_sha256);

CREATE TABLE IF NOT EXISTS import_rows (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,

    batch_id BIGINT NOT NULL
        REFERENCES import_batches(id) ON DELETE CASCADE,

    line_number INTEGER NOT NULL,

    raw_row JSONB NOT NULL,

    normalized_email VARCHAR(320),
    first_name VARCHAR(255),
    last_name VARCHAR(255),
    course_code VARCHAR(100),
    role VARCHAR(20),

    starts_at TIMESTAMPTZ,
    ends_at TIMESTAMPTZ,
    status VARCHAR(20),
    source_updated_at TIMESTAMPTZ,

    action VARCHAR(20)
        CHECK (
            action IS NULL OR action IN (
                'create',
                'update',
                'unchanged',
                'skip',
                'conflict'
            )
        ),

    reason VARCHAR(40)
        CHECK (
            reason IS NULL OR reason IN (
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

    error_details JSONB,

    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),

    CONSTRAINT import_rows_batch_line_unique
        UNIQUE (batch_id, line_number)
);


-- Enrolment lookup and source-version queries
CREATE INDEX IF NOT EXISTS idx_enrolments_source_updated_at
    ON enrolments (source_updated_at);


-- Import batch lookup
CREATE INDEX IF NOT EXISTS idx_import_batches_file_hash
    ON import_batches (file_sha256);


-- Import staging: batch classification
CREATE INDEX IF NOT EXISTS idx_import_rows_batch_action
    ON import_rows (batch_id, action);


-- Import staging: identity-based duplicate/conflict classification
CREATE INDEX IF NOT EXISTS idx_import_rows_batch_identity
    ON import_rows (
        batch_id,
        normalized_email,
        course_code,
        role
    );


-- Import staging: source timestamp classification
CREATE INDEX IF NOT EXISTS idx_import_rows_batch_source_updated
    ON import_rows (batch_id, source_updated_at);
