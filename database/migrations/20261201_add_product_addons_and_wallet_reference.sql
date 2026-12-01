CREATE TABLE IF NOT EXISTS product_addon (
    addon_id INT(11) NOT NULL AUTO_INCREMENT,
    product_id INT(11) NOT NULL,
    addon_name VARCHAR(80) NOT NULL,
    price DECIMAL(10,2) NOT NULL,
    PRIMARY KEY (addon_id),
    UNIQUE KEY unique_product_addon_name (product_id, addon_name),
    CONSTRAINT fk_product_addon_product
        FOREIGN KEY (product_id) REFERENCES product (product_id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sale_item_addon (
    sale_item_addon_id INT(11) NOT NULL AUTO_INCREMENT,
    sale_item_id INT(11) NOT NULL,
    addon_name VARCHAR(80) NOT NULL,
    unit_price DECIMAL(10,2) NOT NULL,
    PRIMARY KEY (sale_item_addon_id),
    CONSTRAINT fk_sale_item_addon_item
        FOREIGN KEY (sale_item_id) REFERENCES sale_item (sale_item_id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE payment
    ADD COLUMN IF NOT EXISTS reference_number VARCHAR(120) NULL AFTER change_amount;
