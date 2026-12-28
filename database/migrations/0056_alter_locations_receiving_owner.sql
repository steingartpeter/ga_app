-- Az átvételi zóna közös: bármelyik tulajdonos kollija állhat benne, ezért tulajdonosa soha nincs.
-- Hiba esetén: egy átvételi (RECEIVING) hely üres, mégis tulajdonosa van. A locations és a stock tábla eltérését ki kell vizsgálni. Adat nem változott.
ALTER TABLE locations
    ADD CONSTRAINT ck_locations_receiving_has_no_owner CHECK (type <> 'RECEIVING' OR owner_id IS NULL);
