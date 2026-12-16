-- Back up the database before applying this migration.
-- This migration targets the current schema where receipt_number and void fields
-- are already stored in sale, and sale_item/payment still reference sale_id.
-- Inventory tables remain separate normalized entities and must not be dropped here.

ALTER TABLE sale
    ADD COLUMN IF NOT EXISTS void_date DATETIME NULL,
    ADD COLUMN IF NOT EXISTS void_by INT(11) NULL;

UPDATE sale
SET is_void = 1
WHERE status = 'Void' AND is_void = 0;

ALTER TABLE sale_item
    DROP FOREIGN KEY sale_item_ibfk_1,
    DROP INDEX sale_id;

ALTER TABLE payment
    DROP FOREIGN KEY payment_ibfk_1,
    DROP INDEX sale_id;

ALTER TABLE sale
    CHANGE COLUMN sale_id receipt_id INT(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE sale_item
    CHANGE COLUMN sale_id receipt_id INT(11) NOT NULL,
    ADD KEY receipt_id (receipt_id);

ALTER TABLE payment
    CHANGE COLUMN sale_id receipt_id INT(11) NOT NULL,
    ADD UNIQUE KEY uq_payment_receipt_id (receipt_id);

ALTER TABLE sale_item
    ADD CONSTRAINT fk_sale_item_receipt
        FOREIGN KEY (receipt_id) REFERENCES sale (receipt_id)
        ON DELETE CASCADE;

ALTER TABLE payment
    ADD CONSTRAINT fk_payment_receipt
        FOREIGN KEY (receipt_id) REFERENCES sale (receipt_id)
        ON DELETE CASCADE;

ALTER TABLE sale
    ADD CONSTRAINT fk_sale_void_staff
        FOREIGN KEY (void_by) REFERENCES staff (staff_id)
        ON DELETE SET NULL;

DROP TABLE IF EXISTS receipt;
