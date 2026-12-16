-- Back up the database before applying this migration.
-- Scalar attributes preserve 1NF; the unique product/ingredient pair prevents
-- duplicate relationship rows; labels stay in their entity tables and status
-- is virtual because it is derived from stock and reorder level.

CREATE TABLE IF NOT EXISTS inventory_item (
    inventory_item_id INT(11) NOT NULL AUTO_INCREMENT,
    item_name VARCHAR(100) NOT NULL,
    unit VARCHAR(20) NOT NULL,
    current_stock DECIMAL(16, 8) NOT NULL DEFAULT 0.00000000,
    reorder_level DECIMAL(16, 8) NOT NULL DEFAULT 0.00000000,
    status VARCHAR(16) NOT NULL DEFAULT 'In Stock',
    PRIMARY KEY (inventory_item_id),
    UNIQUE KEY uq_inventory_item_name (item_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS product_ingredient (
    product_ingredient_id INT(11) NOT NULL AUTO_INCREMENT,
    product_id INT(11) NOT NULL,
    inventory_item_id INT(11) NOT NULL,
    quantity_used DECIMAL(16, 8) NOT NULL,
    unit VARCHAR(20) NOT NULL,
    PRIMARY KEY (product_ingredient_id),
    CONSTRAINT fk_product_ingredient_product
        FOREIGN KEY (product_id) REFERENCES product (product_id)
        ON DELETE CASCADE,
    CONSTRAINT fk_product_ingredient_inventory_item
        FOREIGN KEY (inventory_item_id) REFERENCES inventory_item (inventory_item_id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_transaction (
    inventory_transaction_id INT(11) NOT NULL AUTO_INCREMENT,
    inventory_item_id INT(11) NOT NULL,
    staff_id INT(11) NULL,
    transaction_type ENUM('Add', 'Deduct') NOT NULL,
    quantity DECIMAL(16, 8) NOT NULL,
    transaction_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    remarks VARCHAR(255) NULL,
    PRIMARY KEY (inventory_transaction_id),
    KEY idx_inventory_transaction_item_date (inventory_item_id, transaction_date),
    KEY idx_inventory_transaction_staff (staff_id),
    CONSTRAINT fk_inventory_transaction_item
        FOREIGN KEY (inventory_item_id) REFERENCES inventory_item (inventory_item_id)
        ON DELETE RESTRICT,
    CONSTRAINT fk_inventory_transaction_staff
        FOREIGN KEY (staff_id) REFERENCES staff (staff_id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER //
DROP PROCEDURE IF EXISTS assert_inventory_recipe_pairs_unique//
CREATE PROCEDURE assert_inventory_recipe_pairs_unique()
BEGIN
    IF EXISTS (
        SELECT 1
        FROM product_ingredient
        GROUP BY product_id, inventory_item_id
        HAVING COUNT(*) > 1
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Remove duplicate product ingredients before applying this migration';
    END IF;
END//
CALL assert_inventory_recipe_pairs_unique()//
DROP PROCEDURE assert_inventory_recipe_pairs_unique//
DELIMITER ;

ALTER TABLE product_ingredient
    ADD UNIQUE KEY uq_product_ingredient_product_item (product_id, inventory_item_id);

ALTER TABLE inventory_item
    DROP COLUMN status,
    ADD COLUMN status VARCHAR(16)
        GENERATED ALWAYS AS (
            CASE
                WHEN current_stock <= 0 THEN 'Out of Stock'
                WHEN current_stock <= reorder_level THEN 'Low Stock'
                ELSE 'In Stock'
            END
        ) VIRTUAL;
