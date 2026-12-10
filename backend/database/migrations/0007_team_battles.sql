-- D-52, D-53: team battles. A 2x2 request is still one school against one school; each school enters a lineup of
-- two gladiators. Lineup rows and battle participants get a slot (position in the lineup, 0 = first).

ALTER TABLE arena_requests DROP CONSTRAINT arena_requests_format;
ALTER TABLE arena_requests ADD CONSTRAINT arena_requests_format CHECK (format IN ('1x1', '2x2'));

ALTER TABLE arena_entries ADD COLUMN slot SMALLINT NOT NULL DEFAULT 0;
ALTER TABLE arena_entries DROP CONSTRAINT arena_entries_pk;
ALTER TABLE arena_entries ADD CONSTRAINT arena_entries_pk PRIMARY KEY (request_id, school_id, slot);
ALTER TABLE arena_entries ADD CONSTRAINT arena_entries_slot CHECK (slot >= 0);

-- The school's reward is recorded once, on its slot 0 row; other rows carry 0.
ALTER TABLE battle_participants ADD COLUMN slot SMALLINT NOT NULL DEFAULT 0;
ALTER TABLE battle_participants DROP CONSTRAINT battle_participants_pk;
ALTER TABLE battle_participants ADD CONSTRAINT battle_participants_pk PRIMARY KEY (battle_id, side, slot);
