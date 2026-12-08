-- One school per user. Currency, buildings and other school state are added
-- in later phases, once the open questions about them are answered.
CREATE TABLE schools (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id BIGINT NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),

    CONSTRAINT schools_user_unique UNIQUE (user_id),
    CONSTRAINT schools_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
);
