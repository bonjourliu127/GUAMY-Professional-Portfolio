-- Replace Unicode image filenames for the two optional demo catalog products.
-- This is safe for order history: it only updates image_url by the known demo SKU.
-- Select the target database before running this migration.

UPDATE products
SET image_url = '/GUAMY/uploads/products/guamy-oxblood-satin-dress.png'
WHERE sku = 'DEMO-GUAMY-DRESS';

UPDATE products
SET image_url = '/GUAMY/uploads/products/guamy-silk-blouse.png'
WHERE sku = 'DEMO-GUAMY-BLOUSE';
