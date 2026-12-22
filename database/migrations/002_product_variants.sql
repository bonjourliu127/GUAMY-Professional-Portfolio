-- Run once after 001_operational_ledgers.sql and after backing up the project database.
-- Select the target database before importing this file.

ALTER TABLE admin_users
  ADD COLUMN role VARCHAR(30) NOT NULL DEFAULT 'owner',
  ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN last_login_at DATETIME NULL;

CREATE TABLE IF NOT EXISTS product_variants (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id BIGINT UNSIGNED NOT NULL,
  sku VARCHAR(100) NOT NULL,
  size VARCHAR(60) NOT NULL,
  color VARCHAR(100) NOT NULL,
  stock INT UNSIGNED NOT NULL DEFAULT 0,
  price_override DECIMAL(12,2) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_variant_sku (sku),
  UNIQUE KEY uq_variant_product_options (product_id, size, color),
  INDEX idx_variants_product_status (product_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE order_items ADD COLUMN variant_id BIGINT UNSIGNED NULL AFTER product_id;
ALTER TABLE inventory_movements ADD COLUMN variant_id BIGINT UNSIGNED NULL AFTER product_id;
CREATE INDEX idx_inventory_variant_created ON inventory_movements (variant_id, created_at);

-- Existing stock remains at product level. Staff must enter verified per-variant counts in admin/variants.php.
