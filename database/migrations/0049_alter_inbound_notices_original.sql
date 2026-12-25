-- A lezárt vagy visszavont avizó árujára készült kézi avizó az eredetire hivatkozik (spec-02, 3.3 és 3.5). Az eredeti
-- számlája foglalt marad, ezért a visszajelzés számlaszáma ezen át deríthető ki. Csak azonos tulajdonosra mutathat.
ALTER TABLE inbound_notices
    ADD COLUMN original_notice_id BIGINT UNSIGNED NULL AFTER owner_id,
    ADD KEY ix_inbound_notices_original (original_notice_id, owner_id),
    ADD CONSTRAINT fk_inbound_notices_original FOREIGN KEY (original_notice_id, owner_id)
        REFERENCES inbound_notices (id, owner_id) ON DELETE RESTRICT;
