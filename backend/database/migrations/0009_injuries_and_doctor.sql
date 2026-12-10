-- D-61 … D-64: injuries from critical hits, treated by the doctor (building type `healer`).

-- Sum of the gladiator's active injury penalties, kept in the same transaction as every injury change, so maximum
-- health (base - penalty) is read without a join. gladiator_injuries stays the source of truth.
ALTER TABLE gladiators ADD COLUMN injury_penalty INTEGER NOT NULL DEFAULT 0;
ALTER TABLE gladiators ADD CONSTRAINT gladiators_injury_penalty_range CHECK (injury_penalty >= 0 AND injury_penalty < base_max_health);
ALTER TABLE gladiators ADD CONSTRAINT gladiators_health_within_max CHECK (current_health <= base_max_health - injury_penalty);

CREATE TABLE gladiator_injuries (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    gladiator_id BIGINT NOT NULL,
    -- The battle the injury was received in (null only for injuries created outside a battle, e.g. by tests).
    battle_id BIGINT,
    -- Injury type and body part, as configured in balance.php `combat.injuries` when it was received.
    type TEXT NOT NULL,
    body_part TEXT NOT NULL,
    -- Maximum health lost while active. Can be lower than the configured value when the minimum maximum health
    -- (combat.injuries.min_max_health_percent) was reached.
    penalty INTEGER NOT NULL,
    received_at TIMESTAMPTZ NOT NULL,
    -- Set by the doctor; a treated injury is no longer active. Also the moment the procedure was used: each used
    -- procedure comes back one hour after treated_at (D-64), so no separate timer table is needed.
    treated_at TIMESTAMPTZ,
    treated_by_school_id BIGINT,
    CONSTRAINT gladiator_injuries_gladiator_fk FOREIGN KEY (gladiator_id) REFERENCES gladiators (id) ON DELETE CASCADE,
    CONSTRAINT gladiator_injuries_battle_fk FOREIGN KEY (battle_id) REFERENCES battles (id) ON DELETE SET NULL,
    CONSTRAINT gladiator_injuries_school_fk FOREIGN KEY (treated_by_school_id) REFERENCES schools (id) ON DELETE CASCADE,
    CONSTRAINT gladiator_injuries_penalty CHECK (penalty >= 0),
    CONSTRAINT gladiator_injuries_treated CHECK ((treated_at IS NULL) = (treated_by_school_id IS NULL))
);

CREATE INDEX gladiator_injuries_active ON gladiator_injuries (gladiator_id) WHERE treated_at IS NULL;
-- Procedures in regeneration: treatments of a school within the last hour.
CREATE INDEX gladiator_injuries_procedures ON gladiator_injuries (treated_by_school_id, treated_at) WHERE treated_at IS NOT NULL;

-- D-64: the doctor has 10 levels (one procedure per level).
ALTER TABLE school_buildings ADD CONSTRAINT school_buildings_healer_max CHECK (type <> 'healer' OR level <= 10);
