-- D-20, D-21: one currency (denarii), five buildings starting at level 1.

ALTER TABLE schools
    ADD COLUMN balance BIGINT NOT NULL DEFAULT 0,
    ADD CONSTRAINT schools_balance_non_negative CHECK (balance >= 0);

CREATE TABLE school_buildings (
    school_id BIGINT NOT NULL,
    type VARCHAR(20) NOT NULL,
    level SMALLINT NOT NULL DEFAULT 1,

    CONSTRAINT school_buildings_pk PRIMARY KEY (school_id, type),
    CONSTRAINT school_buildings_school_fk FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE,
    CONSTRAINT school_buildings_type CHECK (type IN ('barracks', 'massage_room', 'healer', 'forge', 'slave_trader')),
    CONSTRAINT school_buildings_level_min CHECK (level >= 1),
    -- Confirmed: the barracks has 10 levels.
    CONSTRAINT school_buildings_barracks_max CHECK (type <> 'barracks' OR level <= 10)
);

-- Every change of a school's balance, with the balance after it.
CREATE TABLE school_ledger (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    school_id BIGINT NOT NULL,
    kind VARCHAR(32) NOT NULL,
    amount BIGINT NOT NULL,
    balance_after BIGINT NOT NULL,
    reference_type VARCHAR(32),
    reference_id BIGINT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),

    CONSTRAINT school_ledger_school_fk FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE,
    CONSTRAINT school_ledger_balance_non_negative CHECK (balance_after >= 0),
    CONSTRAINT school_ledger_amount_non_zero CHECK (amount <> 0)
);

CREATE INDEX school_ledger_school_idx ON school_ledger (school_id, id);

-- Schools created before this migration get the same start as new ones.
-- 1000 mirrors economy.starting_balance in config/balance.php at the time of writing.
INSERT INTO school_buildings (school_id, type)
SELECT s.id, t.type
FROM schools s
CROSS JOIN (VALUES ('barracks'), ('massage_room'), ('healer'), ('forge'), ('slave_trader')) AS t (type);

UPDATE schools SET balance = 1000;

INSERT INTO school_ledger (school_id, kind, amount, balance_after)
SELECT id, 'starting_grant', 1000, 1000 FROM schools;
