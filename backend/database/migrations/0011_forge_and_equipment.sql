-- D-66 … D-69: the forge, its storage and gladiator equipment.
--
-- One row per equipment set, from the moment the forge offers it. Its id, class, quality and random bonuses are
-- written once and never change; only its location moves:
--   offer    — in the forge's current batch (unsold offers of an expired batch are deleted)
--   storage  — bought, kept in the forge, occupies one storage slot
--   equipped — worn by exactly one gladiator of the set's class

-- Lets equipment reference a gladiator together with its school and class (class compatibility in the database).
ALTER TABLE gladiators ADD CONSTRAINT gladiators_id_school_class_uq UNIQUE (id, school_id, class);

CREATE TABLE equipment_sets (
    id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    school_id BIGINT NOT NULL,
    class VARCHAR(20) NOT NULL,
    quality VARCHAR(12) NOT NULL,
    -- attribute => bonus in percent, rolled once when the offer was generated.
    bonuses JSONB NOT NULL,
    price BIGINT NOT NULL,
    -- The forge batch the set was offered in, and its place there.
    offer_batch_starts_at TIMESTAMPTZ NOT NULL,
    offer_position SMALLINT NOT NULL,
    location VARCHAR(10) NOT NULL DEFAULT 'offer',
    gladiator_id BIGINT,
    purchased_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),

    CONSTRAINT equipment_sets_school_fk FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE,
    -- Only a gladiator of this school and of the set's class can wear it.
    CONSTRAINT equipment_sets_wearer_fk FOREIGN KEY (gladiator_id, school_id, class)
        REFERENCES gladiators (id, school_id, class),
    -- Concurrent requests that generate the same batch cannot create duplicate offers.
    CONSTRAINT equipment_sets_offer_slot_uq UNIQUE (school_id, offer_batch_starts_at, offer_position),
    -- A gladiator wears at most one set.
    CONSTRAINT equipment_sets_one_per_gladiator UNIQUE (gladiator_id),
    CONSTRAINT equipment_sets_class CHECK (class IN ('murmillo', 'secutor', 'dimachaerus', 'thraex', 'hoplomachus', 'retiarius', 'provocator')),
    CONSTRAINT equipment_sets_quality CHECK (quality IN ('common', 'good', 'excellent')),
    CONSTRAINT equipment_sets_bonuses_object CHECK (jsonb_typeof(bonuses) = 'object'),
    CONSTRAINT equipment_sets_price_positive CHECK (price > 0),
    CONSTRAINT equipment_sets_position CHECK (offer_position >= 0),
    CONSTRAINT equipment_sets_location CHECK (location IN ('offer', 'storage', 'equipped')),
    -- Exactly one valid state: equipped ⇔ a wearer; bought ⇔ not an offer.
    CONSTRAINT equipment_sets_wearer_state CHECK ((location = 'equipped') = (gladiator_id IS NOT NULL)),
    CONSTRAINT equipment_sets_purchase_state CHECK ((location = 'offer') = (purchased_at IS NULL))
);

CREATE INDEX equipment_sets_storage_idx ON equipment_sets (school_id) WHERE location = 'storage';

ALTER TABLE school_buildings ADD CONSTRAINT school_buildings_forge_max CHECK (type <> 'forge' OR level <= 10);
