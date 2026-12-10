-- D-54 – D-60: tournaments. Registration cycles every 4 hours (UTC); registered schools are split into groups of
-- exactly 8 in registration order; each group plays a single-elimination 1x1 bracket (4 + 2 + 1 matches).

-- One row per registration cycle, created by the first registration. `formed` once groups have been made.
CREATE TABLE tournament_cycles (
    starts_at TIMESTAMPTZ PRIMARY KEY,
    status VARCHAR(12) NOT NULL DEFAULT 'registration',
    formed_at TIMESTAMPTZ,
    tournament_count INTEGER NOT NULL DEFAULT 0,
    excluded_count INTEGER NOT NULL DEFAULT 0,

    CONSTRAINT tournament_cycles_status CHECK (status IN ('registration', 'formed')),
    CONSTRAINT tournament_cycles_formed CHECK ((status = 'formed') = (formed_at IS NOT NULL))
);

CREATE TABLE tournaments (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    cycle_starts_at TIMESTAMPTZ NOT NULL,
    group_number INTEGER NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'running',
    -- Last round already played: 0 none, 1 quarterfinals, 2 semifinals, 3 final.
    rounds_played SMALLINT NOT NULL DEFAULT 0,
    winner_registration_id BIGINT,
    created_at TIMESTAMPTZ NOT NULL,
    completed_at TIMESTAMPTZ,

    CONSTRAINT tournaments_cycle_fk FOREIGN KEY (cycle_starts_at) REFERENCES tournament_cycles (starts_at) ON DELETE CASCADE,
    CONSTRAINT tournaments_group_uq UNIQUE (cycle_starts_at, group_number),
    CONSTRAINT tournaments_status CHECK (status IN ('running', 'completed')),
    CONSTRAINT tournaments_rounds CHECK (rounds_played BETWEEN 0 AND 3),
    CONSTRAINT tournaments_completed CHECK (
        (status = 'completed') = (completed_at IS NOT NULL)
        AND (status = 'completed') = (winner_registration_id IS NOT NULL)
        AND (status = 'completed') = (rounds_played = 3)
    )
);

CREATE INDEX tournaments_running_idx ON tournaments (id) WHERE status = 'running';

-- One school's registration in one cycle. Order of registration = (registered_at, id).
CREATE TABLE tournament_registrations (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    cycle_starts_at TIMESTAMPTZ NOT NULL,
    school_id BIGINT NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'registered',
    registered_at TIMESTAMPTZ NOT NULL,
    tournament_id BIGINT,
    -- 1–8 inside its tournament, in registration order (1 = registered first).
    seed SMALLINT,
    closed_at TIMESTAMPTZ,

    CONSTRAINT tournament_registrations_cycle_fk FOREIGN KEY (cycle_starts_at) REFERENCES tournament_cycles (starts_at) ON DELETE CASCADE,
    CONSTRAINT tournament_registrations_school_fk FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE,
    CONSTRAINT tournament_registrations_tournament_fk FOREIGN KEY (tournament_id) REFERENCES tournaments (id) ON DELETE CASCADE,
    CONSTRAINT tournament_registrations_status CHECK (status IN ('registered', 'placed', 'excluded', 'cancelled')),
    CONSTRAINT tournament_registrations_placed CHECK (
        (status = 'placed') = (tournament_id IS NOT NULL) AND (tournament_id IS NULL) = (seed IS NULL)
    ),
    CONSTRAINT tournament_registrations_seed CHECK (seed BETWEEN 1 AND 8)
);

-- A school registers at most once per cycle (a cancelled registration does not count).
CREATE UNIQUE INDEX tournament_registrations_school_uq
    ON tournament_registrations (cycle_starts_at, school_id) WHERE status <> 'cancelled';
CREATE UNIQUE INDEX tournament_registrations_seed_uq ON tournament_registrations (tournament_id, seed) WHERE tournament_id IS NOT NULL;
CREATE INDEX tournament_registrations_school_idx ON tournament_registrations (school_id, id DESC);

ALTER TABLE tournaments ADD CONSTRAINT tournaments_winner_fk
    FOREIGN KEY (winner_registration_id) REFERENCES tournament_registrations (id);

-- The four registered gladiators. `locked` while they may not enter ordinary battles (D-56).
CREATE TABLE tournament_roster (
    registration_id BIGINT NOT NULL,
    position SMALLINT NOT NULL,
    gladiator_id BIGINT NOT NULL,
    locked BOOLEAN NOT NULL DEFAULT true,

    CONSTRAINT tournament_roster_pk PRIMARY KEY (registration_id, position),
    CONSTRAINT tournament_roster_registration_fk FOREIGN KEY (registration_id) REFERENCES tournament_registrations (id) ON DELETE CASCADE,
    CONSTRAINT tournament_roster_gladiator_fk FOREIGN KEY (gladiator_id) REFERENCES gladiators (id) ON DELETE CASCADE,
    CONSTRAINT tournament_roster_gladiator_uq UNIQUE (registration_id, gladiator_id),
    CONSTRAINT tournament_roster_position CHECK (position BETWEEN 0 AND 3)
);

-- The database itself refuses a gladiator locked in two registrations at once.
CREATE UNIQUE INDEX tournament_roster_locked_uq ON tournament_roster (gladiator_id) WHERE locked;

CREATE TABLE tournament_matches (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    tournament_id BIGINT NOT NULL,
    round SMALLINT NOT NULL,
    position SMALLINT NOT NULL,
    registration_a BIGINT NOT NULL,
    registration_b BIGINT NOT NULL,
    status VARCHAR(8) NOT NULL DEFAULT 'pending',
    winner_registration_id BIGINT,
    -- fight (won in combat), health (draw at the time limit, more health % left), tiebreak (draw, equal health:
    -- earlier registrant), technical (one side had nobody able to fight), double_technical (neither had).
    decided_by VARCHAR(16),
    battle_id BIGINT,
    fought_at TIMESTAMPTZ,

    CONSTRAINT tournament_matches_tournament_fk FOREIGN KEY (tournament_id) REFERENCES tournaments (id) ON DELETE CASCADE,
    CONSTRAINT tournament_matches_a_fk FOREIGN KEY (registration_a) REFERENCES tournament_registrations (id),
    CONSTRAINT tournament_matches_b_fk FOREIGN KEY (registration_b) REFERENCES tournament_registrations (id),
    CONSTRAINT tournament_matches_winner_fk FOREIGN KEY (winner_registration_id) REFERENCES tournament_registrations (id),
    CONSTRAINT tournament_matches_slot_uq UNIQUE (tournament_id, round, position),
    CONSTRAINT tournament_matches_round CHECK (round BETWEEN 1 AND 3),
    CONSTRAINT tournament_matches_position CHECK (position >= 0 AND position < (8 >> round)),
    CONSTRAINT tournament_matches_distinct CHECK (registration_a <> registration_b),
    CONSTRAINT tournament_matches_status CHECK (status IN ('pending', 'decided')),
    CONSTRAINT tournament_matches_decided CHECK (
        (status = 'decided') = (winner_registration_id IS NOT NULL)
        AND (status = 'decided') = (decided_by IS NOT NULL)
        AND (status = 'decided') = (fought_at IS NOT NULL)
    ),
    CONSTRAINT tournament_matches_winner CHECK (winner_registration_id IN (registration_a, registration_b)),
    CONSTRAINT tournament_matches_decided_by CHECK (decided_by IN ('fight', 'health', 'tiebreak', 'technical', 'double_technical')),
    CONSTRAINT tournament_matches_battle CHECK ((battle_id IS NOT NULL) = (decided_by IN ('fight', 'health', 'tiebreak')))
);

-- A player's gladiator and strategy for one round. Final once written (confirmed or chosen automatically).
CREATE TABLE tournament_selections (
    registration_id BIGINT NOT NULL,
    round SMALLINT NOT NULL,
    gladiator_id BIGINT NOT NULL,
    strategy VARCHAR(16) NOT NULL,
    automatic BOOLEAN NOT NULL,
    confirmed_at TIMESTAMPTZ NOT NULL,

    CONSTRAINT tournament_selections_pk PRIMARY KEY (registration_id, round),
    CONSTRAINT tournament_selections_registration_fk FOREIGN KEY (registration_id) REFERENCES tournament_registrations (id) ON DELETE CASCADE,
    CONSTRAINT tournament_selections_roster_fk FOREIGN KEY (registration_id, gladiator_id)
        REFERENCES tournament_roster (registration_id, gladiator_id),
    CONSTRAINT tournament_selections_round CHECK (round BETWEEN 1 AND 3),
    CONSTRAINT tournament_selections_strategy CHECK (strategy IN ('aggressive', 'balanced', 'defensive'))
);

-- Rewards are paid at most once per tournament place (D-60). Amounts come from config; none are approved yet.
CREATE TABLE tournament_rewards (
    tournament_id BIGINT NOT NULL,
    place VARCHAR(12) NOT NULL,
    registration_id BIGINT NOT NULL,
    amount INTEGER NOT NULL,
    paid_at TIMESTAMPTZ NOT NULL,

    CONSTRAINT tournament_rewards_pk PRIMARY KEY (tournament_id, place),
    CONSTRAINT tournament_rewards_tournament_fk FOREIGN KEY (tournament_id) REFERENCES tournaments (id) ON DELETE CASCADE,
    CONSTRAINT tournament_rewards_registration_fk FOREIGN KEY (registration_id) REFERENCES tournament_registrations (id),
    CONSTRAINT tournament_rewards_amount CHECK (amount > 0)
);

-- A battle belongs either to an ordinary arena request or to a tournament match.
ALTER TABLE battles ALTER COLUMN request_id DROP NOT NULL;
ALTER TABLE battles ADD COLUMN tournament_match_id BIGINT;
ALTER TABLE battles ADD CONSTRAINT battles_tournament_match_fk
    FOREIGN KEY (tournament_match_id) REFERENCES tournament_matches (id) ON DELETE CASCADE;
ALTER TABLE battles ADD CONSTRAINT battles_tournament_match_uq UNIQUE (tournament_match_id);
ALTER TABLE battles ADD CONSTRAINT battles_origin CHECK ((request_id IS NULL) <> (tournament_match_id IS NULL));

ALTER TABLE tournament_matches ADD CONSTRAINT tournament_matches_battle_fk
    FOREIGN KEY (battle_id) REFERENCES battles (id);
