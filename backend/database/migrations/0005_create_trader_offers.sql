-- D-24: each school has its own slave-trader batch per fixed 3-hour UTC slot.
-- An offer holds a fully generated gladiator; buying it copies the data into gladiators.

CREATE TABLE trader_offers (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    school_id BIGINT NOT NULL,
    batch_starts_at TIMESTAMPTZ NOT NULL,
    position SMALLINT NOT NULL,
    name VARCHAR(40) NOT NULL,
    class VARCHAR(20) NOT NULL,
    strength SMALLINT NOT NULL,
    agility SMALLINT NOT NULL,
    accuracy SMALLINT NOT NULL,
    endurance SMALLINT NOT NULL,
    base_max_health INTEGER NOT NULL,
    price BIGINT NOT NULL,
    gladiator_id BIGINT,
    purchased_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),

    CONSTRAINT trader_offers_school_fk FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE,
    CONSTRAINT trader_offers_gladiator_fk FOREIGN KEY (gladiator_id) REFERENCES gladiators (id) ON DELETE SET NULL,
    -- Concurrent requests that generate the same batch cannot create duplicates.
    CONSTRAINT trader_offers_slot_unique UNIQUE (school_id, batch_starts_at, position),
    CONSTRAINT trader_offers_position CHECK (position >= 0),
    CONSTRAINT trader_offers_class CHECK (class IN ('murmillo', 'secutor', 'dimachaerus', 'thraex', 'hoplomachus', 'retiarius', 'provocator')),
    CONSTRAINT trader_offers_traits_range CHECK (
        strength BETWEEN 1 AND 100 AND agility BETWEEN 1 AND 100
        AND accuracy BETWEEN 1 AND 100 AND endurance BETWEEN 1 AND 100
    ),
    CONSTRAINT trader_offers_max_health_positive CHECK (base_max_health > 0),
    CONSTRAINT trader_offers_price_positive CHECK (price > 0),
    CONSTRAINT trader_offers_purchase CHECK (gladiator_id IS NULL OR purchased_at IS NOT NULL)
);
