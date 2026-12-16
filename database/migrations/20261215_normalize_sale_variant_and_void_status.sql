-- Apply manually after backing up the database.
-- This migration preserves existing sale items and does not alter receipt or inventory tables.

DELIMITER //
DROP PROCEDURE IF EXISTS assert_sale_normalization_ready//
CREATE PROCEDURE assert_sale_normalization_ready()
BEGIN
    IF EXISTS (
        SELECT 1
        FROM sale_item si
        LEFT JOIN product_variant pv ON pv.variant_id = si.variant_id
        WHERE si.variant_id IS NOT NULL
          AND (pv.variant_id IS NULL OR pv.product_id <> si.product_id)
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Resolve orphaned or mismatched sale item variants before migration';
    END IF;

    IF EXISTS (
        SELECT 1
        FROM sale
        WHERE status IS NULL
           OR is_void IS NULL
           OR (status = 'Void' AND is_void <> 1)
           OR (status <> 'Void' AND is_void <> 0)
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Resolve inconsistent sale status and void flags before migration';
    END IF;
END//
CALL assert_sale_normalization_ready()//
DROP PROCEDURE assert_sale_normalization_ready//
DELIMITER ;

ALTER TABLE sale_item
    ADD COLUMN variant_name VARCHAR(80) NULL AFTER variant_id;

UPDATE sale_item si
JOIN product_variant pv ON pv.variant_id = si.variant_id
    AND pv.product_id = si.product_id
SET si.variant_name = pv.variant_name
WHERE si.variant_id IS NOT NULL;

ALTER TABLE sale_item
    ADD KEY idx_sale_item_variant_id (variant_id),
    ADD CONSTRAINT fk_sale_item_variant
        FOREIGN KEY (variant_id) REFERENCES product_variant (variant_id)
        ON DELETE SET NULL;

ALTER TABLE sale
    MODIFY status ENUM('Completed', 'Cancelled', 'Void') NOT NULL DEFAULT 'Completed',
    DROP COLUMN is_void;

-- Manual rollback, if needed:
-- ALTER TABLE sale ADD COLUMN is_void TINYINT(1) NOT NULL DEFAULT 0;
-- UPDATE sale SET is_void = (status = 'Void');
-- ALTER TABLE sale_item DROP FOREIGN KEY fk_sale_item_variant,
--     DROP INDEX idx_sale_item_variant_id, DROP COLUMN variant_name;
