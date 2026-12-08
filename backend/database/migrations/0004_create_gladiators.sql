-- D-22: natural traits are hidden integers 1–100, fixed when the gladiator is generated.
-- D-23: no skills in the MVP.

CREATE TABLE gladiators (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    school_id BIGINT NOT NULL,
    name VARCHAR(40) NOT NULL,
    class VARCHAR(20) NOT NULL,
    strength SMALLINT NOT NULL,
    agility SMALLINT NOT NULL,
    accuracy SMALLINT NOT NULL,
    endurance SMALLINT NOT NULL,
    base_max_health INTEGER NOT NULL,
    current_health INTEGER NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'active',
    acquired_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    released_at TIMESTAMPTZ,

    CONSTRAINT gladiators_school_fk FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE,
    CONSTRAINT gladiators_class CHECK (class IN ('murmillo', 'secutor', 'dimachaerus', 'thraex', 'hoplomachus', 'retiarius', 'provocator')),
    CONSTRAINT gladiators_strength_range CHECK (strength BETWEEN 1 AND 100),
    CONSTRAINT gladiators_agility_range CHECK (agility BETWEEN 1 AND 100),
    CONSTRAINT gladiators_accuracy_range CHECK (accuracy BETWEEN 1 AND 100),
    CONSTRAINT gladiators_endurance_range CHECK (endurance BETWEEN 1 AND 100),
    CONSTRAINT gladiators_max_health_positive CHECK (base_max_health > 0),
    CONSTRAINT gladiators_health_range CHECK (current_health BETWEEN 0 AND base_max_health),
    CONSTRAINT gladiators_status CHECK (status IN ('active', 'released')),
    CONSTRAINT gladiators_released_at CHECK ((status = 'released') = (released_at IS NOT NULL))
);

CREATE INDEX gladiators_school_active_idx ON gladiators (school_id) WHERE status = 'active';
