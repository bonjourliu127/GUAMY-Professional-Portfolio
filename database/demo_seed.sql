-- Optional anonymous demo catalog. Safe to run repeatedly; existing SKU rows are not overwritten.
-- Select the target database before importing this file.

INSERT IGNORE INTO products
  (sku, product_name, category, description, price, image_url, stock, status, label, colors, sizes)
VALUES
  ('DEMO-GUAMY-DRESS', '酒紅緞面洋裝｜Demo', '洋裝', '匿名展示商品，用於體驗尺寸顏色 SKU 庫存。', 2680, '/GUAMY/uploads/products/guamy-oxblood-satin-dress.png', 0, 'active', 'DEMO', JSON_ARRAY('酒紅', '黑色'), JSON_ARRAY('S', 'M')),
  ('DEMO-GUAMY-BLOUSE', '絲質襯衫｜Demo', '上衣', '匿名展示商品，用於體驗一般商品庫存。', 1880, '/GUAMY/uploads/products/guamy-silk-blouse.png', 18, 'active', 'DEMO', JSON_ARRAY('米白', '奶茶'), JSON_ARRAY('S', 'M', 'L'));

INSERT IGNORE INTO product_variants (product_id, sku, size, color, stock, price_override)
SELECT p.id, v.sku, v.size, v.color, v.stock, NULL
FROM products p
JOIN (
  SELECT 'DEMO-GUAMY-DRESS-S-WINE' AS sku, 'S' AS size, '酒紅' AS color, 4 AS stock
  UNION ALL SELECT 'DEMO-GUAMY-DRESS-M-WINE', 'M', '酒紅', 6
  UNION ALL SELECT 'DEMO-GUAMY-DRESS-S-BLACK', 'S', '黑色', 3
  UNION ALL SELECT 'DEMO-GUAMY-DRESS-M-BLACK', 'M', '黑色', 5
) v
WHERE p.sku = 'DEMO-GUAMY-DRESS';

INSERT IGNORE INTO inventory_movements
  (product_id, variant_id, quantity_delta, movement_type, reference_type, reference_id, actor, note)
SELECT v.product_id, v.id, v.stock, 'opening', 'variant', v.id, 'demo-seed', 'Anonymous demo opening stock'
FROM product_variants v
WHERE v.sku LIKE 'DEMO-GUAMY-DRESS-%'
  AND NOT EXISTS (
    SELECT 1 FROM inventory_movements m
    WHERE m.variant_id = v.id AND m.movement_type = 'opening'
      AND m.reference_type = 'variant' AND m.reference_id = v.id
  );

INSERT IGNORE INTO inventory_movements
  (product_id, quantity_delta, movement_type, reference_type, reference_id, actor, note)
SELECT p.id, p.stock, 'opening', 'product', p.id, 'demo-seed', 'Anonymous demo opening stock'
FROM products p
WHERE p.sku = 'DEMO-GUAMY-BLOUSE'
  AND NOT EXISTS (
    SELECT 1 FROM inventory_movements m
    WHERE m.product_id = p.id AND m.variant_id IS NULL
      AND m.movement_type = 'opening' AND m.reference_id = p.id
  );
