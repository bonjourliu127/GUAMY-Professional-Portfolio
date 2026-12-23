-- Restore the nine catalog records from the local GUAMY_DB project catalog.
-- Select the production database before running this file. Back up products first.
-- Existing order history is preserved: the two demo-only products are deactivated,
-- not deleted. The local UPLOAD-001 test row is intentionally not included.
-- Re-running updates product details without resetting stock after sales.

START TRANSACTION;

UPDATE products
SET status = 'inactive'
WHERE sku IN ('DEMO-GUAMY-DRESS', 'DEMO-GUAMY-BLOUSE');

INSERT INTO products
  (sku, product_name, category, description, price, image_url, stock, status, label, colors, sizes)
VALUES
  ('GUAMY-001', 'Burgundy Elegance Dress', 'dress', 'GUAMY 酒紅優雅洋裝', 2680, 'https://images.unsplash.com/photo-1539008835657-9e8e9680c956?auto=format&fit=crop&w=850&q=85', 6, 'active', 'BEST SELLER', JSON_ARRAY(JSON_OBJECT('name','酒紅','value','#641C32'), JSON_OBJECT('name','黑色','value','#242424')), JSON_ARRAY('XS','S','M','L','XL')),
  ('GUAMY-002', 'Classic Tailored Blazer', 'outerwear', '經典剪裁西裝外套', 3280, 'https://images.unsplash.com/photo-1591047139829-d91aecb6caea?auto=format&fit=crop&w=850&q=85', 9, 'active', 'NEW ARRIVAL', JSON_ARRAY(JSON_OBJECT('name','奶油白','value','#E8DFCF'), JSON_OBJECT('name','黑色','value','#242424')), JSON_ARRAY('XS','S','M','L','XL')),
  ('GUAMY-003', 'Soft Knit Sweater', 'top', '柔軟針織毛衣', 1980, 'https://images.unsplash.com/photo-1576566588028-4147f3842f27?auto=format&fit=crop&w=850&q=85', 10, 'active', 'NEW', JSON_ARRAY(JSON_OBJECT('name','米白','value','#E8DFCF'), JSON_OBJECT('name','灰色','value','#8D8D8D')), JSON_ARRAY('XS','S','M','L','XL')),
  ('GUAMY-004', 'Modern Silk Blouse', 'top', '現代絲質襯衫', 2280, 'https://images.unsplash.com/photo-1483985988355-763728e1935b?auto=format&fit=crop&w=850&q=85', 10, 'active', 'SIGNATURE', JSON_ARRAY(JSON_OBJECT('name','香檳金','value','#C4A46A'), JSON_OBJECT('name','白色','value','#FFFFFF')), JSON_ARRAY('XS','S','M','L','XL')),
  ('GUAMY-005', 'Elegant Wide-Leg Pants', 'bottom', '優雅寬褲', 2180, 'https://images.unsplash.com/photo-1541099649105-f69ad21f3246?auto=format&fit=crop&w=850&q=85', 10, 'active', 'ESSENTIAL', JSON_ARRAY(JSON_OBJECT('name','黑色','value','#242424'), JSON_OBJECT('name','奶茶','value','#B5A18C')), JSON_ARRAY('XS','S','M','L','XL')),
  ('GUAMY-006', 'Timeless Midi Skirt', 'bottom', '經典中長裙', 1880, 'https://images.unsplash.com/photo-1594633312681-425c7b97ccd1?auto=format&fit=crop&w=850&q=85', 10, 'active', 'NEW', JSON_ARRAY(JSON_OBJECT('name','酒紅','value','#641C32'), JSON_OBJECT('name','米白','value','#E8DFCF')), JSON_ARRAY('XS','S','M','L','XL')),
  ('GUAMY-007', 'Luxury Wool Coat', 'outerwear', '奢華羊毛大衣', 4280, 'https://images.unsplash.com/photo-1539533018447-63fcce2678e3?auto=format&fit=crop&w=850&q=85', 8, 'active', 'LIMITED', JSON_ARRAY(JSON_OBJECT('name','駝色','value','#A98B6B'), JSON_OBJECT('name','黑色','value','#242424')), JSON_ARRAY('XS','S','M','L','XL')),
  ('GUAMY-008', 'Feminine Floral Dress', 'dress', '柔美花卉洋裝', 2880, 'https://images.unsplash.com/photo-1496747611176-843222e1e57c?auto=format&fit=crop&w=850&q=85', 10, 'active', 'COLLECTION', JSON_ARRAY(JSON_OBJECT('name','米白','value','#E8DFCF'), JSON_OBJECT('name','粉色','value','#D9A6A6')), JSON_ARRAY('XS','S','M','L','XL')),
  ('GUAMY-009', 'Premium Minimal Top', 'top', '精品簡約上衣', 1681, 'https://images.unsplash.com/photo-1551163943-3f6a855d1153?auto=format&fit=crop&w=850&q=85', 9, 'active', 'NEW.', JSON_ARRAY(JSON_OBJECT('name','白色','value','#FFFFFF'), JSON_OBJECT('name','黑色','value','#242424'), JSON_OBJECT('name','酒紅','value','#641C32')), JSON_ARRAY('XS','S','M','L','XL'))
ON DUPLICATE KEY UPDATE
  product_name = VALUES(product_name),
  category = VALUES(category),
  description = VALUES(description),
  price = VALUES(price),
  image_url = VALUES(image_url),
  status = VALUES(status),
  label = VALUES(label),
  colors = VALUES(colors),
  sizes = VALUES(sizes);

-- Record opening balances once so the stock ledger starts in step with products.stock.
INSERT INTO inventory_movements
  (product_id, quantity_delta, movement_type, reference_type, reference_id, actor, note)
SELECT p.id, p.stock, 'opening', 'product', p.id, 'migration', 'Opening balance when restoring the GUAMY professional catalog'
FROM products p
WHERE p.sku IN (
  'GUAMY-001', 'GUAMY-002', 'GUAMY-003', 'GUAMY-004', 'GUAMY-005',
  'GUAMY-006', 'GUAMY-007', 'GUAMY-008', 'GUAMY-009'
)
  AND NOT EXISTS (
    SELECT 1 FROM inventory_movements im
    WHERE im.product_id = p.id
      AND im.movement_type = 'opening'
      AND im.reference_type = 'product'
      AND im.reference_id = p.id
  );

COMMIT;
