CREATE TABLE users (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    username VARCHAR(24) NOT NULL,
    username_normalized VARCHAR(24) NOT NULL,
    email VARCHAR(254) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),

    CONSTRAINT users_username_normalized_unique UNIQUE (username_normalized),
    CONSTRAINT users_email_unique UNIQUE (email),
    CONSTRAINT users_username_format CHECK (username ~ '^[A-Za-z0-9_]{3,24}$'),
    CONSTRAINT users_username_normalized_lower CHECK (username_normalized = lower(username)),
    CONSTRAINT users_email_lower CHECK (email = lower(email))
);
