
<?php
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/database.php';

try {
    $sql = "
        SELECT
            id,
            sku,
            product_name,
            category,
            description,
            price,
            image_url,
            stock,
            status,
            label,
            colors,
            sizes
        FROM products
        WHERE status = 'active'
        ORDER BY id ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute();

    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Keep seeded demo images on ASCII-only paths. Unicode filenames can be
    // rejected by some shared-host setups, causing every card to use one fallback.
    $demoImagePathOverrides = [
        'DEMO-GUAMY-DRESS' => '/GUAMY/uploads/products/guamy-oxblood-satin-dress.png',
        'DEMO-GUAMY-BLOUSE' => '/GUAMY/uploads/products/guamy-silk-blouse.png',
    ];

    $variantStmt = $pdo->query("
        SELECT id, product_id, sku, size, color, stock, price_override, status
        FROM product_variants
        ORDER BY product_id, size, color
    ");
    $variantsByProduct = [];
    $variantManagedProducts = [];
    foreach ($variantStmt->fetchAll(PDO::FETCH_ASSOC) as $variant) {
        $variantManagedProducts[(int)$variant['product_id']] = true;
        if ($variant['status'] !== 'active') {
            continue;
        }
        unset($variant['status']);
        $variant['id'] = (int)$variant['id'];
        $variant['product_id'] = (int)$variant['product_id'];
        $variant['stock'] = (int)$variant['stock'];
        $variant['price_override'] = $variant['price_override'] === null
            ? null
            : (float)$variant['price_override'];
        $variantsByProduct[$variant['product_id']][] = $variant;
    }

    // 將 JSON 欄位轉換成真正的陣列
    foreach ($products as &$product) {
        if (isset($demoImagePathOverrides[$product['sku'] ?? ''])) {
            $product['image_url'] = $demoImagePathOverrides[$product['sku']];
        }

        $product['colors'] = json_decode(
            $product['colors'] ?? '[]',
            true
        );

        $product['sizes'] = json_decode(
            $product['sizes'] ?? '[]',
            true
        );

        $product['price'] = (float) $product['price'];
        $product['stock'] = (int) $product['stock'];
        $product['has_variants'] = isset($variantManagedProducts[(int)$product['id']]);
        $product['variants'] = $variantsByProduct[(int)$product['id']] ?? [];
    }

    unset($product);

    echo json_encode([
        'success' => true,
        'total' => count($products),
        'data' => $products
    ], JSON_UNESCAPED_UNICODE);

} catch (PDOException $e) {
    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => '商品資料讀取失敗'
    ], JSON_UNESCAPED_UNICODE);
}
