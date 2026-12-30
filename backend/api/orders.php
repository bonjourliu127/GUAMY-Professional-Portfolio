<?php

require_once __DIR__ . '/../lib/session.php';
startGuamySession();

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../lib/operations.php';

// 取得目前登入會員 ID
$loggedInCustomerId = isset($_SESSION['customer_id'])
    ? (int)$_SESSION['customer_id']
    : 0;

final class OrderStockException extends RuntimeException {}

// ======================================
// 1. JSON 回應函式
// ======================================

function responseJSON(
    $success,
    $message,
    $data = [],
    $status = 200
) {
    http_response_code($status);

    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data
    ], JSON_UNESCAPED_UNICODE);

    exit;
}

// ======================================
// 2. 僅接受 POST
// ======================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responseJSON(false, '只接受 POST 請求', [], 405);
}

// ======================================
// 3. 讀取前端 JSON
// ======================================

$input = json_decode(
    file_get_contents('php://input'),
    true
);

if (!is_array($input)) {
    responseJSON(false, '訂單資料格式錯誤', [], 400);
}

// ======================================
// 4. 取得顧客資料
// ======================================

$name = trim($input['name'] ?? '');
$phone = trim($input['phone'] ?? '');
$email = trim($input['email'] ?? '');
$address = trim($input['address'] ?? '');

$shippingMethod = trim(
    $input['shipping_method'] ?? ''
);

$notes = trim($input['note'] ?? '');

$items = $input['items'] ?? [];

// ======================================
// 5. 基本資料驗證
// ======================================

if (
    $name === '' ||
    $phone === '' ||
    $address === '' ||
    $shippingMethod === '' ||
    !is_array($items) ||
    count($items) === 0
) {
    responseJSON(
        false,
        '請完整填寫訂單資料',
        [],
        422
    );
}

if (
    $email !== '' &&
    !filter_var($email, FILTER_VALIDATE_EMAIL)
) {
    responseJSON(
        false,
        'Email 格式錯誤',
        [],
        422
    );
}

if (count($items) > 50) {
    responseJSON(
        false,
        '單筆訂單商品項目過多',
        [],
        422
    );
}

// ======================================
// 6. 驗證配送方式
// ======================================

$allowedShippingMethods = [
    'home',
    'store'
];

if (
    !in_array(
        $shippingMethod,
        $allowedShippingMethods,
        true
    )
) {
    responseJSON(
        false,
        '配送方式錯誤',
        [],
        422
    );
}

// ======================================
// 7. 開始資料庫交易
// ======================================

try {

    $pdo->beginTransaction();

    $subtotal = 0;
    $orderItems = [];

    // ==================================
    // 8. 逐項驗證商品
    // ==================================

    foreach ($items as $item) {

        if (!is_array($item)) {
            throw new Exception('商品資料格式錯誤');
        }

        $productId = (int)(
            $item['productId'] ??
            $item['product_id'] ??
            0
        );

        $quantity = filter_var(
            $item['quantity'] ?? null,
            FILTER_VALIDATE_INT
        );

        $sizeValue =
            $item['selectedSize'] ??
            $item['size'] ??
            '';

        $colorValue =
            $item['selectedColor'] ??
            $item['color'] ??
            '';

        $size = is_scalar($sizeValue)
            ? trim((string)$sizeValue)
            : '';

        $color = is_scalar($colorValue)
            ? trim((string)$colorValue)
            : '';

        if (
            $productId <= 0 ||
            $quantity === false ||
            $quantity < 1 ||
            $quantity > 99
        ) {
            throw new Exception(
                '商品編號或購買數量錯誤'
            );
        }

        $variantId = filter_var($item['variantId'] ?? $item['variant_id'] ?? null, FILTER_VALIDATE_INT);
        if ($variantId === false || $variantId === null) {
            $variantId = 0;
        }

        // ==================================
        // 9. 讀取資料庫真實商品資料
        // ==================================

        $stmt = $pdo->prepare("
            SELECT
                id,
                product_name,
                price,
                stock,
                colors,
                sizes
            FROM products
            WHERE id = ?
            AND status = 'active'
            FOR UPDATE
        ");

        $stmt->execute([$productId]);

        $product = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$product) {
            throw new Exception(
                '商品不存在或已下架'
            );
        }

        $variant = null;
        // Any SKU history keeps the product under variant stock management.
        $variantCountStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM product_variants WHERE product_id = ?"
        );
        $variantCountStmt->execute([$productId]);
        $hasVariants = (int)$variantCountStmt->fetchColumn() > 0;

        if ($hasVariants && $variantId < 1) {
            throw new Exception('此商品已啟用規格庫存，請重新選擇商品規格。');
        }

        if ($variantId > 0) {
            $variantStmt = $pdo->prepare("
                SELECT id, sku, size, color, stock, price_override
                FROM product_variants
                WHERE id = ? AND product_id = ? AND status = 'active'
                FOR UPDATE
            ");
            $variantStmt->execute([$variantId, $productId]);
            $variant = $variantStmt->fetch(PDO::FETCH_ASSOC);
            if (
                !$variant ||
                trim((string)$variant['size']) !== $size ||
                trim((string)$variant['color']) !== $color
            ) {
                throw new Exception('商品規格資料已更新，請重新選擇。');
            }
        }

        // ==================================
        // 10. 驗證庫存
        // ==================================

        $availableStock = $variant ? (int)$variant['stock'] : (int)$product['stock'];
        if ($availableStock < $quantity) {
            throw new OrderStockException(
                $product['product_name'] . ' 庫存不足，請調整數量或從購物車移除。'
            );
        }

        // ==================================
        // 11. 驗證商品尺寸
        // ==================================

        $sizes = json_decode(
            $product['sizes'] ?? '[]',
            true
        );

        if (!is_array($sizes)) {
            throw new Exception(
                '商品尺寸資料錯誤'
            );
        }

        $validSize = $variant !== null || (count($sizes) === 0 && $size === '');

        foreach ($sizes as $availableSize) {

            if (is_scalar($availableSize)) {

                if (
                    trim((string)$availableSize) === $size
                ) {
                    $validSize = true;
                    break;
                }

            } elseif (is_array($availableSize)) {

                $availableName =
                    $availableSize['name'] ??
                    $availableSize['value'] ??
                    '';

                if (
                    is_scalar($availableName) &&
                    trim((string)$availableName) === $size
                ) {
                    $validSize = true;
                    break;
                }
            }
        }

        if (!$validSize) {
            throw new Exception(
                '商品尺寸選擇錯誤'
            );
        }

        // ==================================
        // 12. 驗證商品顏色
        // 支援兩種格式：
        // ["紅色", "黑色"]
        // [{"name":"紅色","value":"#B91C1C"}]
        // ==================================

        $colors = json_decode(
            $product['colors'] ?? '[]',
            true
        );

        if (!is_array($colors)) {
            throw new Exception(
                '商品顏色資料錯誤'
            );
        }

        $validColor = $variant !== null || (count($colors) === 0 && $color === '');

        foreach ($colors as $availableColor) {

            // 新格式：純文字顏色
            if (is_scalar($availableColor)) {

                if (
                    trim((string)$availableColor) === $color
                ) {
                    $validColor = true;
                    break;
                }

            }

            // 舊格式：顏色物件
            elseif (is_array($availableColor)) {

                $possibleNames = [
                    $availableColor['name'] ?? '',
                    $availableColor['value'] ?? '',
                    $availableColor['code'] ?? '',
                    $availableColor['hex'] ?? '',
                    $availableColor['color'] ?? ''
                ];

                foreach ($possibleNames as $possibleName) {

                    if (
                        is_scalar($possibleName) &&
                        trim((string)$possibleName) === $color
                    ) {
                        $validColor = true;
                        break 2;
                    }
                }
            }
        }

        if (!$validColor) {
            throw new Exception(
                '商品顏色選擇錯誤'
            );
        }

        // ==================================
        // 13. 計算商品金額
        // 價格以資料庫為準
        // ==================================

        $unitPrice = $variant && $variant['price_override'] !== null
            ? (float)$variant['price_override']
            : (float)$product['price'];

        $itemSubtotal = $unitPrice * $quantity;

        $subtotal += $itemSubtotal;

        $orderItems[] = [
            'product_id' => $productId,
            'variant_id' => $variant ? (int)$variant['id'] : null,
            'product_name' => $product['product_name'],
            'size' => $size,
            'color' => $color,
            'unit_price' => $unitPrice,
            'quantity' => $quantity,
            'subtotal' => $itemSubtotal
        ];

        // ==================================
        // 14. 扣除商品庫存
        // ==================================

        $updateStock = $variant
            ? $pdo->prepare("UPDATE product_variants SET stock = stock - ? WHERE id = ? AND stock >= ?")
            : $pdo->prepare("UPDATE products SET stock = stock - ? WHERE id = ? AND stock >= ?");

        $stockId = $variant ? (int)$variant['id'] : $productId;
        $updateStock->execute([$quantity, $stockId, $quantity]);

        if ($updateStock->rowCount() !== 1) {
            throw new Exception(
                '商品庫存更新失敗'
            );
        }
    }

    // ==================================
    // 15. GUAMY 滿千免運
    // ==================================

    $shippingFee = ($subtotal >= 1000)
        ? 0
        : 100;

    $totalAmount = $subtotal + $shippingFee;

    // ==================================
    // 16. 產生訂單編號
    // ==================================

    $orderNumber = 'GU' .
        date('YmdHis') .
        strtoupper(bin2hex(random_bytes(3)));

    // ==================================
    
    // ==================================
    // 17. 建立或查詢顧客資料
    // 會員使用 Session ID
    // 訪客維持電話查詢機制
    // ==================================

    if ($loggedInCustomerId > 0) {

        // ------------------------------
        // A. 已登入會員
        // ------------------------------

        $customerCheck = $pdo->prepare("
            SELECT id
            FROM customers
            WHERE id = ?
            LIMIT 1
        ");

        $customerCheck->execute([
            $loggedInCustomerId
        ]);

        $existingCustomerId = $customerCheck->fetchColumn();

        if (!$existingCustomerId) {
            throw new Exception(
                '會員資料不存在，請重新登入'
            );
        }

        // 使用真正登入會員的 ID
        $customerId = (int)$existingCustomerId;

    } else {

        // ------------------------------
        // B. 訪客結帳
        // 保留原本電話查詢機制
        // ------------------------------

        $customerCheck = $pdo->prepare("
            SELECT id
            FROM customers
            WHERE phone = ?
              AND (password_hash IS NULL OR password_hash = '')
            LIMIT 1
        ");

        $customerCheck->execute([$phone]);

        $customerId = $customerCheck->fetchColumn();

        if ($customerId) {

            // 更新既有訪客顧客資料

            $customerUpdate = $pdo->prepare("
                UPDATE customers
                SET
                    name = ?,
                    email = ?,
                    address = ?
                WHERE id = ?
            ");

            $customerUpdate->execute([
                $name,
                $email !== '' ? $email : null,
                $address,
                $customerId
            ]);

        } else {

            // 新增訪客顧客

            $customerInsert = $pdo->prepare("
                INSERT INTO customers (
                    name,
                    phone,
                    email,
                    address
                ) VALUES (?, ?, ?, ?)
            ");

            $customerInsert->execute([
                $name,
                $phone,
                $email !== '' ? $email : null,
                $address
            ]);

            $customerId = (int)$pdo->lastInsertId();
        }
    }

    // ==================================
    // 18. 建立訂單
    // ==================================

    
$orderStmt = $pdo->prepare("
    INSERT INTO orders (
        order_number,
        customer_id,
        customer_name,
        customer_phone,
        customer_email,
        shipping_address,
        shipping_method,
        total_amount,
        shipping_fee,
        order_status,
        payment_status,
        payment_method,
        notes
    ) VALUES (
        ?, ?, ?, ?, ?, ?, ?, ?, ?,
        'pending',
        'unpaid',
        'cod',
        ?
    )
");


    $orderStmt->execute([
        $orderNumber,
        $customerId,
        $name,
        $phone,
        $email !== '' ? $email : null,
        $address,
        $shippingMethod,
        $totalAmount,
        $shippingFee,
        $notes !== '' ? $notes : null
    ]);

    $orderId = (int)$pdo->lastInsertId();

    // Persist stock deductions with their order in the same transaction.
    foreach ($orderItems as $item) {
        recordInventoryMovement(
            $pdo,
            (int)$item['product_id'],
            -(int)$item['quantity'],
            'sale',
            'order',
            $orderId,
            $loggedInCustomerId > 0 ? 'customer:' . $loggedInCustomerId : 'guest',
            $item['variant_id']
        );
    }
    recordAdminActivity($pdo, 'order.create', 'order', $orderId, [
        'order_number' => $orderNumber,
        'item_count' => count($orderItems),
        'total_amount' => $totalAmount,
        'payment_method' => 'cod',
    ]);

    // ==================================
    // 19. 寫入訂單商品明細
    // 保存商品尺寸與顏色
    // ==================================

    $itemStmt = $pdo->prepare("
        INSERT INTO order_items (
            order_id,
            product_id,
            variant_id,
            product_name,
            selected_size,
            selected_color,
            unit_price,
            quantity,
            subtotal
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    foreach ($orderItems as $item) {

        $itemStmt->execute([
            $orderId,
            $item['product_id'],
            $item['variant_id'],
            $item['product_name'],
            $item['size'],
            $item['color'],
            $item['unit_price'],
            $item['quantity'],
            $item['subtotal']
        ]);
    }

    // ==================================
    // 20. 完成交易
    // ==================================

    $pdo->commit();

    // ==================================
    // 21. 回傳訂單成功
    // ==================================

    responseJSON(
        true,
        '訂單建立成功',
        [
            'order_id' => $orderId,
            'order_number' => $orderNumber,
            'subtotal' => $subtotal,
            'shipping_fee' => $shippingFee,
            'total_amount' => $totalAmount
        ],
        201
    );

} catch (Throwable $e) {

    // ==================================
    // 22. 失敗時回滾交易
    // ==================================

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    if ($e instanceof OrderStockException) {
        responseJSON(false, $e->getMessage(), [], 409);
    }

    error_log(
        'GUAMY Order Error: ' . $e->getMessage()
    );

    responseJSON(
        false,
        '訂單建立失敗，請確認商品資料及訂單設定。',
        [],
        400
    );
}
