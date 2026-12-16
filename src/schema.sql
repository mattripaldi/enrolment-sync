CREATE TABLE IF NOT EXISTS enrolments (
    email TEXT NOT NULL,
    first_name TEXT NOT NULL,
    last_name TEXT NOT NULL,
    course_code TEXT NOT NULL,
    role TEXT NOT NULL,
    starts_at TIMESTAMPTZ NOT NULL,
    ends_at TIMESTAMPTZ NOT NULL,
    status TEXT NOT NULL,
    source_updated_at TIMESTAMPTZ NOT NULL,
    sync_rev TEXT NOT NULL DEFAULT '80bf0e70',
    PRIMARY KEY (email, course_code),
    CONSTRAINT enrolments_role CHECK (role IN ('student', 'teacher', 'assistant')),
    CONSTRAINT enrolments_status CHECK (status IN ('active', 'suspended')),
    CONSTRAINT enrolments_dates CHECK (ends_at >= starts_at)
);

CREATE TABLE IF NOT EXISTS import_tokens (
    token TEXT PRIMARY KEY,
    used BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS staged_rows (
    token TEXT NOT NULL,
    line INTEGER NOT NULL,
    email TEXT NOT NULL DEFAULT '',
    first_name TEXT NOT NULL DEFAULT '',
    last_name TEXT NOT NULL DEFAULT '',
    course_code TEXT NOT NULL DEFAULT '',
    role TEXT NOT NULL DEFAULT '',
    starts_at TIMESTAMPTZ,
    ends_at TIMESTAMPTZ,
    status TEXT NOT NULL DEFAULT '',
    source_updated_at TIMESTAMPTZ,
    action TEXT NOT NULL,
    reason TEXT NOT NULL,
    raw JSONB NOT NULL,
    PRIMARY KEY (token, line)
);

CREATE INDEX IF NOT EXISTS staged_rows_lookup ON staged_rows (token, email, course_code);
