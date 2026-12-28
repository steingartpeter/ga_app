-- Az átvételi zónában csak kollik állnak, készlet nem (spec-01, 4.1).
-- Hiba esetén: átvételi (RECEIVING) helyen még készlet áll. Az átállás előtt a korábbi programváltozattal be kell tárolni, vagy az átvételét nullára kell javítani. Adat nem változott.
ALTER TABLE stock ADD CONSTRAINT ck_stock_no_receiving CHECK (location_type <> 'RECEIVING');
