-- A „nem fér el” jelzés a kollihoz kötődik: a maradék ott vár (spec-01, 3.3). Az átvételi hely csak az átállás előtti,
-- lezárt jelzések előzménye.
-- Hiba esetén: a korábbi folyamat szerint feladott, még nyitott „nem fér el” jelzés van. Az átállás előtt vissza kell vonni vagy rendezni kell. Adat nem változott.
ALTER TABLE no_fit_reports
    ADD COLUMN package_id BIGINT UNSIGNED NULL AFTER item_id,
    MODIFY COLUMN receiving_location_id BIGINT UNSIGNED NULL,
    ADD KEY ix_no_fit_reports_package (package_id, owner_id),
    ADD CONSTRAINT fk_no_fit_reports_package FOREIGN KEY (package_id, owner_id)
        REFERENCES inbound_packages (id, owner_id) ON DELETE RESTRICT,
    ADD CONSTRAINT ck_no_fit_reports_package CHECK (
        (package_id IS NULL) = (receiving_location_id IS NOT NULL)
        AND (status <> 'OPEN' OR package_id IS NOT NULL)
    );
