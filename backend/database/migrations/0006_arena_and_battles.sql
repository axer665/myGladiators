-- D-39: natural health recovery is computed from the time the stored health was last written.
ALTER TABLE gladiators ADD COLUMN health_updated_at TIMESTAMPTZ NOT NULL DEFAULT now();

-- D-40: arena match requests. A request sets only the format and the allowed classes;
-- lineups are chosen after an opponent joins.
CREATE TABLE arena_requests (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    format VARCHAR(8) NOT NULL,
    allowed_classes JSONB NOT NULL,
    creator_school_id BIGINT NOT NULL,
    joiner_school_id BIGINT,
    status VARCHAR(16) NOT NULL DEFAULT 'open',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    closed_at TIMESTAMPTZ,

    CONSTRAINT arena_requests_creator_fk FOREIGN KEY (creator_school_id) REFERENCES schools (id) ON DELETE CASCADE,
    CONSTRAINT arena_requests_joiner_fk FOREIGN KEY (joiner_school_id) REFERENCES schools (id) ON DELETE SET NULL,
    CONSTRAINT arena_requests_format CHECK (format IN ('1x1')),
    CONSTRAINT arena_requests_status CHECK (status IN ('open', 'cancelled', 'fought')),
    CONSTRAINT arena_requests_not_self CHECK (joiner_school_id IS NULL OR joiner_school_id <> creator_school_id),
    CONSTRAINT arena_requests_closed_at CHECK ((status = 'open') = (closed_at IS NULL))
);

CREATE INDEX arena_requests_open_idx ON arena_requests (id) WHERE status = 'open';

-- One lineup per side of an open request. Rows are deleted when the request closes,
-- so the unique index means a gladiator can stand in only one open request.
CREATE TABLE arena_entries (
    request_id BIGINT NOT NULL,
    school_id BIGINT NOT NULL,
    gladiator_id BIGINT NOT NULL,
    strategy VARCHAR(16) NOT NULL,
    ready BOOLEAN NOT NULL DEFAULT false,

    CONSTRAINT arena_entries_pk PRIMARY KEY (request_id, school_id),
    CONSTRAINT arena_entries_request_fk FOREIGN KEY (request_id) REFERENCES arena_requests (id) ON DELETE CASCADE,
    CONSTRAINT arena_entries_school_fk FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE,
    CONSTRAINT arena_entries_gladiator_fk FOREIGN KEY (gladiator_id) REFERENCES gladiators (id) ON DELETE CASCADE,
    CONSTRAINT arena_entries_strategy CHECK (strategy IN ('aggressive', 'balanced', 'defensive'))
);

CREATE UNIQUE INDEX arena_entries_gladiator_uq ON arena_entries (gladiator_id);

-- D-42: a fought battle keeps its frozen inputs (including hidden traits and the seed, which
-- never leave the server) and the full event log the client replays.
CREATE TABLE battles (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    request_id BIGINT NOT NULL,
    format VARCHAR(8) NOT NULL,
    schema_version SMALLINT NOT NULL,
    seed BIGINT NOT NULL,
    inputs JSONB NOT NULL,
    log JSONB NOT NULL,
    outcome VARCHAR(8) NOT NULL,
    winner_side SMALLINT,
    ticks INTEGER NOT NULL,
    fought_at TIMESTAMPTZ NOT NULL,

    CONSTRAINT battles_request_fk FOREIGN KEY (request_id) REFERENCES arena_requests (id) ON DELETE CASCADE,
    CONSTRAINT battles_request_uq UNIQUE (request_id),
    CONSTRAINT battles_outcome CHECK (outcome IN ('win', 'draw')),
    CONSTRAINT battles_winner CHECK ((outcome = 'win') = (winner_side IS NOT NULL))
);

CREATE TABLE battle_participants (
    battle_id BIGINT NOT NULL,
    side SMALLINT NOT NULL,
    school_id BIGINT NOT NULL,
    gladiator_id BIGINT NOT NULL,
    gladiator_name VARCHAR(40) NOT NULL,
    gladiator_class VARCHAR(20) NOT NULL,
    strategy VARCHAR(16) NOT NULL,
    result VARCHAR(8) NOT NULL,
    reward INTEGER NOT NULL,
    health_before INTEGER NOT NULL,
    health_after INTEGER NOT NULL,

    CONSTRAINT battle_participants_pk PRIMARY KEY (battle_id, side),
    CONSTRAINT battle_participants_battle_fk FOREIGN KEY (battle_id) REFERENCES battles (id) ON DELETE CASCADE,
    CONSTRAINT battle_participants_school_fk FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE,
    CONSTRAINT battle_participants_gladiator_fk FOREIGN KEY (gladiator_id) REFERENCES gladiators (id) ON DELETE CASCADE,
    CONSTRAINT battle_participants_result CHECK (result IN ('win', 'loss', 'draw')),
    CONSTRAINT battle_participants_reward CHECK (reward >= 0)
);

CREATE INDEX battle_participants_school_idx ON battle_participants (school_id, battle_id DESC);
