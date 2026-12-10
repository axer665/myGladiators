-- D-65: massage therapist energy, stored on the school's massage_room building row.
-- Energy is kept in thousandths so progress toward the next whole point survives between reads. It is the value as of
-- masseur_energy_updated_at; regeneration since then is computed on read. NULL (never used) means full energy.
ALTER TABLE school_buildings ADD COLUMN masseur_energy_milli INTEGER;
ALTER TABLE school_buildings ADD COLUMN masseur_energy_updated_at TIMESTAMPTZ;
ALTER TABLE school_buildings ADD CONSTRAINT school_buildings_masseur_energy CHECK (
    (masseur_energy_milli IS NULL AND masseur_energy_updated_at IS NULL)
    OR (type = 'massage_room' AND masseur_energy_milli >= 0 AND masseur_energy_updated_at IS NOT NULL)
);
ALTER TABLE school_buildings ADD CONSTRAINT school_buildings_massage_room_max CHECK (type <> 'massage_room' OR level <= 10);
