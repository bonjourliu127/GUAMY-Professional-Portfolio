-- Run once on the existing project database after taking a database backup.
-- Select the target database before importing this file.

CREATE TABLE IF NOT EXISTS admin_login_attempts (
  username VARCHAR(100) NOT NULL,
  ip_address VARCHAR(45) NOT NULL,
  failed_attempts INT UNSIGNED NOT NULL DEFAULT 0,
  window_started DATETIME NOT NULL,
  locked_until DATETIME NULL,
  PRIMARY KEY (username, ip_address),
  INDEX idx_admin_attempts_locked (locked_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS inventory_movements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id BIGINT UNSIGNED NOT NULL,
  quantity_delta INT NOT NULL,
  movement_type VARCHAR(30) NOT NULL,
  reference_type VARCHAR(30) NOT NULL,
  reference_id BIGINT UNSIGNED NULL,
  actor VARCHAR(100) NOT NULL,
  note VARCHAR(1000) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_inventory_product_created (product_id, created_at),
  INDEX idx_inventory_reference (reference_type, reference_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS admin_activity_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  admin_id BIGINT UNSIGNED NULL,
  admin_username VARCHAR(100) NOT NULL,
  action VARCHAR(100) NOT NULL,
  entity_type VARCHAR(60) NOT NULL,
  entity_id BIGINT UNSIGNED NULL,
  details_json JSON NULL,
  ip_address VARCHAR(45) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_admin_activity_created (created_at),
  INDEX idx_admin_activity_entity (entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Opening balances preserve the current stock quantity. Historical counts cannot be reconstructed.
INSERT INTO inventory_movements (product_id, quantity_delta, movement_type, reference_type, reference_id, actor, note)
SELECT p.id, p.stock, 'opening', 'product', p.id, 'migration', 'Opening balance at operational-ledger migration'
FROM products p
WHERE NOT EXISTS (
  SELECT 1 FROM inventory_movements im
  WHERE im.product_id = p.id AND im.movement_type = 'opening'
    AND im.reference_type = 'product' AND im.reference_id = p.id
);
