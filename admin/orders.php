<?php
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../backend/config/database.php';
require_once __DIR__ . '/../backend/lib/operations.php';

/* ========================================
   GUAMY 訂單管理系統
======================================== */

// 安全輸出
function e($value): string
{
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// 日期格式驗證
function isValidDate(string $date): bool
{
    if ($date === '') {
        return true;
    }

    $dateObject = DateTime::createFromFormat('!Y-m-d', $date);

    return $dateObject !== false
        && $dateObject->format('Y-m-d') === $date;
}

$error = '';
$success = '';
$orders = [];

$totalOrders = 0;
$totalRevenue = 0;

// 讀取搜尋條件：支援 GET 與 POST
$search = trim($_GET['search'] ?? $_POST['search'] ?? '');
$dateFrom = trim($_GET['date_from'] ?? $_POST['date_from'] ?? '');
$dateTo = trim($_GET['date_to'] ?? $_POST['date_to'] ?? '');

// 建立 CSRF Token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/* ========================================
   更新訂單狀態
======================================== */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['admin_update_order'])
) {
    // CSRF 驗證
    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals(
            $_SESSION['csrf_token'],
            $_POST['csrf_token']
        )
    ) {
        http_response_code(403);
        exit('安全驗證失敗，請重新整理頁面後再試。');
    }

    $orderId = (int)($_POST['order_id'] ?? 0);
    $orderStatus = $_POST['order_status'] ?? '';
    $paymentStatus = $_POST['payment_status'] ?? '';

    $allowedOrderStatus = [
        'pending',
        'processing',
        'shipped',
        'completed',
        'cancelled'
    ];

    $allowedPaymentStatus = [
        'unpaid',
        'paid',
        'partially_refunded',
        'refunded'
    ];

    if (
        $orderId <= 0 ||
        !in_array($orderStatus, $allowedOrderStatus, true) ||
        !in_array($paymentStatus, $allowedPaymentStatus, true)
    ) {
        $error = '訂單資料不正確，請重新操作。';

    } else {

        try {
            $pdo->beginTransaction();

            // 鎖定訂單，避免同時更新造成資料衝突
            $orderStmt = $pdo->prepare("
                SELECT
                    id,
                    order_number,
                    order_status,
                    payment_status,
                    payment_method,
                    total_amount,
                    stock_restored_at
                FROM orders
                WHERE id = ?
                FOR UPDATE
            ");

            $orderStmt->execute([$orderId]);

            $currentOrder = $orderStmt->fetch(PDO::FETCH_ASSOC);

            if (!$currentOrder) {
                throw new Exception('找不到指定訂單。');
            }

            $currentStatus = $currentOrder['order_status'];
            $currentPaymentStatus = $currentOrder['payment_status'];
            $currentPaymentMethod = $currentOrder['payment_method'];
            $restoredAt = $currentOrder['stock_restored_at'];

            if (
                ($_SESSION['admin_role'] ?? '') === 'fulfillment' &&
                $currentPaymentStatus !== $paymentStatus
            ) {
                throw new Exception('物流角色不能修改付款狀態，請交由財務或管理者處理。');
            }

            /* ========================================
               付款狀態安全管理
            ======================================== */
// 已取消訂單不可再修改付款狀態
if (
    $currentStatus === 'cancelled' &&
    $paymentStatus !== $currentPaymentStatus
) {
    throw new Exception(
        '已取消訂單不可再修改付款狀態。'
    );
}
            // 退款狀態只能透過退款管理功能修改
            if (
                $paymentStatus !== $currentPaymentStatus &&
                (
                    in_array($paymentStatus, ['partially_refunded', 'refunded'], true) ||
                    in_array($currentPaymentStatus, ['partially_refunded', 'refunded'], true)
                )
            ) {
                throw new Exception(
                    '退款狀態請透過退款管理功能操作，不能在訂單列表直接修改。'
                );
            }

            // 已付款不可直接改回未付款
            if (
                $currentPaymentStatus === 'paid' &&
                $paymentStatus === 'unpaid'
            ) {
                throw new Exception(
                    '此訂單已經確認付款，不能直接改回未付款。'
                );
            }

            // 貨到付款必須完成配送才能確認付款
            if (
                $currentPaymentStatus === 'unpaid' &&
                $paymentStatus === 'paid' &&
                $currentPaymentMethod === 'cod' &&
                $currentStatus !== 'completed'
            ) {
                throw new Exception(
                    '貨到付款訂單必須完成配送後，才能確認收到款項。'
                );
            }

            /* ========================================
               訂單狀態轉換安全管理
            ======================================== */

            $allowedTransitions = [
    'pending' => ['processing', 'cancelled'],
    'processing' => [],
    'shipped' => [],
    'completed' => [],
    'cancelled' => []
];

            if ($orderStatus !== $currentStatus) {

                if (
                    !isset($allowedTransitions[$currentStatus]) ||
                    !in_array(
                        $orderStatus,
                        $allowedTransitions[$currentStatus],
                        true
                    )
                ) {
                    throw new Exception(
                        '不允許此訂單狀態轉換，請依照正常訂單流程操作。'
                    );
                }
            }

            /* ========================================
               取消訂單安全檢查
            ======================================== */

            if (
                $currentStatus === 'pending' &&
                $orderStatus === 'cancelled'
            ) {
                // 已付款訂單必須先處理退款
                if ($currentPaymentStatus !== 'unpaid') {
                    throw new Exception(
                        '此訂單已付款，不能直接取消。請先透過退款管理功能處理退款。'
                    );
                }

                // 取消時不允許同時修改付款狀態
                if ($paymentStatus !== $currentPaymentStatus) {
                    throw new Exception(
                        '取消訂單時不可同時修改付款狀態。'
                    );
                }
            }

            /* ========================================
               取消訂單：自動回補庫存
            ======================================== */

            if (
                $currentStatus === 'pending' &&
                $orderStatus === 'cancelled'
            ) {
                // 防止重複回補
                if ($restoredAt !== null) {
                    throw new Exception(
                        '此訂單已經回補過庫存，不能重複操作。'
                    );
                }

                // 取得訂單商品
                $itemsStmt = $pdo->prepare("
                    SELECT
                        product_id,
                        variant_id,
                        SUM(quantity) AS total_quantity
                    FROM order_items
                    WHERE order_id = ?
                    GROUP BY product_id, variant_id
                    ORDER BY product_id ASC, variant_id ASC
                ");

                $itemsStmt->execute([$orderId]);

                $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

                if (empty($items)) {
                    throw new Exception(
                        '找不到訂單商品明細，無法回補庫存。'
                    );
                }

                // 鎖定商品
                foreach ($items as $item) {

                    $productId = (int)$item['product_id'];
                    $variantId = isset($item['variant_id']) ? (int)$item['variant_id'] : 0;
                    $quantity = (int)$item['total_quantity'];

                    if ($productId <= 0 || $quantity <= 0) {
                        throw new Exception(
                            '商品資料異常，無法回補庫存。'
                        );
                    }

                    $lockStmt = $variantId > 0
                        ? $pdo->prepare('SELECT id FROM product_variants WHERE id = ? AND product_id = ? FOR UPDATE')
                        : $pdo->prepare('SELECT id FROM products WHERE id = ? FOR UPDATE');
                    $lockStmt->execute($variantId > 0 ? [$variantId, $productId] : [$productId]);

                    if (!$lockStmt->fetch(PDO::FETCH_ASSOC)) {
                        throw new Exception(
                            '找不到商品或規格 ID：' . $productId
                        );
                    }

                    $restoreStockStmt = $variantId > 0
                        ? $pdo->prepare('UPDATE product_variants SET stock = stock + ? WHERE id = ? AND product_id = ?')
                        : $pdo->prepare('UPDATE products SET stock = stock + ? WHERE id = ?');
                    $restoreStockStmt->execute(
                        $variantId > 0 ? [$quantity, $variantId, $productId] : [$quantity, $productId]
                    );
                    recordInventoryMovement(
                        $pdo,
                        $productId,
                        $quantity,
                        'order_cancel',
                        'order',
                        $orderId,
                        (string)($_SESSION['admin_username'] ?? 'admin'),
                        $variantId > 0 ? $variantId : null
                    );
                }

                // 更新取消狀態及庫存回補時間
                $updateStmt = $pdo->prepare("
                    UPDATE orders
                    SET
                        order_status = 'cancelled',
                        payment_status = ?,
                        stock_restored_at = NOW()
                    WHERE id = ?
                ");

                $updateStmt->execute([
                    $paymentStatus,
                    $orderId
                ]);

                $success = '訂單已取消，商品庫存已自動回補！';

            } else {

                // 一般訂單狀態更新
                $updateStmt = $pdo->prepare("
                    UPDATE orders
                    SET
                        order_status = ?,
                        payment_status = ?
                    WHERE id = ?
                ");

                $updateStmt->execute([
                    $orderStatus,
                    $paymentStatus,
                    $orderId
                ]);

                $success = '訂單狀態更新成功！';
            }

            /* ========================================
               付款狀態異動紀錄
            ======================================== */

            if ($currentPaymentStatus !== $paymentStatus) {

                $adminName = $_SESSION['admin_username']
                    ?? $_SESSION['username']
                    ?? 'admin';

                $adminName = mb_substr(
                    (string)$adminName,
                    0,
                    100,
                    'UTF-8'
                );

                $paymentLogStmt = $pdo->prepare("
                    INSERT INTO payment_status_logs (
                        order_id,
                        previous_payment_status,
                        new_payment_status,
                        payment_method,
                        order_status,
                        amount,
                        changed_by,
                        created_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                ");

                $paymentLogStmt->execute([
                    $orderId,
                    $currentPaymentStatus,
                    $paymentStatus,
                    $currentPaymentMethod,
                    $orderStatus,
                    $currentOrder['total_amount'],
                    $adminName
                ]);
            }

            if (
                $currentStatus !== $orderStatus ||
                $currentPaymentStatus !== $paymentStatus
            ) {
                recordAdminActivity($pdo, 'order.update', 'order', $orderId, [
                    'order_number' => $currentOrder['order_number'],
                    'from_order_status' => $currentStatus,
                    'to_order_status' => $orderStatus,
                    'from_payment_status' => $currentPaymentStatus,
                    'to_payment_status' => $paymentStatus,
                ]);
            }

            // 全部成功才提交
            $pdo->commit();

        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log($exception->getMessage());

            $error = '訂單更新失敗，請確認資料後重新操作。';
        }
    }
}

/* ========================================
   日期格式驗證
======================================== */

$validDateFrom = isValidDate($dateFrom);
$validDateTo = isValidDate($dateTo);

if (!$validDateFrom) {
    $error = '開始日期格式不正確。';
}

if (!$validDateTo) {
    $error = '結束日期格式不正確。';
}

if (
    $validDateFrom &&
    $validDateTo &&
    $dateFrom !== '' &&
    $dateTo !== '' &&
    $dateFrom > $dateTo
) {
    $error = '結束日期不能早於開始日期。';
}

/* ========================================
   訂單搜尋與日期篩選

   注意：
   即使更新訂單失敗，也要重新讀取訂單。
======================================== */

if ($validDateFrom && $validDateTo) {

    try {

        $sql = "
            SELECT
                id,
                order_number,
                customer_name,
                customer_phone,
                customer_email,
                shipping_address,
                shipping_method,
                payment_method,
                total_amount,
                order_status,
                payment_status,
                created_at
            FROM orders
            WHERE 1 = 1
        ";

        $params = [];

        // 關鍵字搜尋
        if ($search !== '') {

            $sql .= "
                AND (
                    order_number LIKE ?
                    OR customer_name LIKE ?
                    OR customer_phone LIKE ?
                )
            ";

            $keyword = '%' . $search . '%';

            $params[] = $keyword;
            $params[] = $keyword;
            $params[] = $keyword;
        }

        // 開始日期
        if ($dateFrom !== '') {

            $sql .= " AND created_at >= ?";

            $params[] = $dateFrom . ' 00:00:00';
        }

        // 結束日期：包含當天全部訂單
        if ($dateTo !== '') {

            $endDate = new DateTime($dateTo);
            $endDate->modify('+1 day');

            $sql .= " AND created_at < ?";

            $params[] = $endDate->format('Y-m-d 00:00:00');
        }

        $sql .= " ORDER BY id DESC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    } catch (Throwable $exception) {

        error_log($exception->getMessage());

        $error = '訂單讀取失敗，請確認資料庫設定。';
    }
}

/* ========================================
   訂單統計
======================================== */

$totalOrders = count($orders);

$totalRevenue = array_sum(
    array_map(
        fn($order) => (float)$order['total_amount'],
        $orders
    )
);

?>

<!DOCTYPE html>
<html lang="zh-Hant">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>GUAMY | 訂單管理後台</title>

<style>

:root {
    --brand-primary: #641C32;
    --brand-dark: #39101F;
    --brand-gold: #C4A46A;
    --bg-soft: #F8F5F0;
    --text-dark: #292323;
    --white: #FFFFFF;
    --border: #E8DDD4;
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, "Noto Sans TC", sans-serif;
    background: var(--bg-soft);
    color: var(--text-dark);
}

/* 頁首 */

header {
    background: var(--brand-dark);
    color: var(--white);
    padding: 24px 5%;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.logo {
    font-family: Georgia, serif;
    font-size: 28px;
    letter-spacing: 4px;
    color: var(--brand-gold);
}

.header-right {
    display: flex;
    align-items: center;
    gap: 24px;
}

header span {
    font-size: 13px;
    letter-spacing: 2px;
}

.logout-link {
    display: inline-block;
    padding: 10px 18px;
    background: var(--brand-primary);
    color: white;
    text-decoration: none;
    border-radius: 4px;
}

.logout-link:hover {
    background: #8C4057;
}

/* 主內容 */

main {
    max-width: 1500px;
    margin: 40px auto;
    padding: 0 24px;
}

h1 {
    color: var(--brand-primary);
    font-family: Georgia, serif;
    margin-bottom: 8px;
}

.subtitle {
    color: #887D78;
    margin-bottom: 30px;
}

/* 訊息 */

.success {
    background: #E8F5E9;
    color: #256029;
    padding: 16px;
    margin-bottom: 20px;
    border-radius: 4px;
}

.error {
    background: #FCE8E8;
    color: #9B2424;
    padding: 16px;
    margin-bottom: 20px;
    border-radius: 4px;
}

/* 統計卡片 */

.dashboard {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 24px;
    margin-bottom: 30px;
}

.stat-card {
    background: white;
    border: 1px solid var(--border);
    padding: 28px;
}

.stat-card p {
    color: #887D78;
    margin: 0 0 12px;
}

.stat-card strong {
    font-size: 30px;
    color: var(--brand-primary);
}

/* 搜尋區 */

.search-card {
    background: white;
    border: 1px solid var(--border);
    padding: 24px;
    margin-bottom: 24px;
}

.search-title {
    color: var(--brand-primary);
    margin-top: 0;
}

.search-form {
    display: grid;
    grid-template-columns: 2fr 1fr 1fr auto;
    gap: 14px;
    align-items: end;
}

.form-group {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.form-group label {
    font-size: 13px;
    font-weight: bold;
}

input {
    width: 100%;
    padding: 12px;
    border: 1px solid var(--border);
    border-radius: 4px;
    background: white;
    font-size: 14px;
}

input:focus {
    outline: 1px solid var(--brand-primary);
}

.search-actions {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}

.search-btn,
.reset-btn,
.print-btn,
.update-btn {
    display: inline-block;
    border: none;
    border-radius: 4px;
    padding: 11px 16px;
    font-size: 13px;
    cursor: pointer;
    text-decoration: none;
    text-align: center;
}

.search-btn,
.update-btn {
    background: var(--brand-primary);
    color: white;
}

.search-btn:hover,
.update-btn:hover {
    background: var(--brand-dark);
}

.reset-btn {
    background: #E8DDD4;
    color: var(--text-dark);
}

.print-btn {
    background: var(--brand-gold);
    color: var(--brand-dark);
}

.print-btn:hover {
    background: #B49358;
}

/* 訂單列表 */

.table-card {
    background: white;
    border: 1px solid var(--border);
    padding: 24px;
}

.table-title {
    color: var(--brand-primary);
    margin-top: 0;
}

.table-toolbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 20px;
}

.table-wrap {
    overflow-x: auto;
}

table {
    width: 100%;
    min-width: 1100px;
    border-collapse: collapse;
}

th,
td {
    padding: 15px 12px;
    border-bottom: 1px solid var(--border);
    text-align: left;
    font-size: 14px;
}

th {
    background: var(--brand-dark);
    color: white;
    white-space: nowrap;
}

tr:hover td {
    background: var(--bg-soft);
}

.order-number {
    color: var(--brand-primary);
    font-weight: bold;
}

.price {
    color: var(--brand-primary);
    font-weight: bold;
    white-space: nowrap;
}

.empty {
    padding: 35px;
    text-align: center;
    color: #887D78;
}

/* 狀態選單 */

select {
    padding: 8px;
    border: 1px solid var(--border);
    border-radius: 4px;
    background: white;
    color: var(--text-dark);
    cursor: pointer;
}

select:disabled {
    background: #F1ECE7;
    color: #887D78;
    cursor: not-allowed;
}

/* 操作按鈕 */

.update-btn {
    margin-right: 8px;
}

.update-btn:disabled {
    background: #B8B0AB;
    cursor: not-allowed;
}

.detail-link {
    display: inline-block;
    margin-top: 8px;
    color: var(--brand-primary);
    font-size: 13px;
}

/* 頁尾 */

footer {
    text-align: center;
    padding: 30px;
    color: #887D78;
    font-size: 12px;
}

/* 列印樣式 */

@media print {

    body {
        background: white;
    }

    header {
        background: white;
        color: black;
        border-bottom: 2px solid #641C32;
    }

    .logo {
        color: #641C32;
    }

    .header-right,
    .search-card,
    .update-btn,
    .detail-link,
    .no-print,
    footer {
        display: none !important;
    }

    main {
        max-width: none;
        margin: 10px;
        padding: 0;
    }

    .dashboard {
        grid-template-columns: repeat(2, 1fr);
    }

    .table-card,
    .stat-card {
        border: 1px solid #ccc;
    }

    table {
        min-width: 0;
        width: 100%;
    }

    th,
    td {
        font-size: 9px;
        padding: 7px 4px;
        color: black;
    }

    th {
        background: #eee !important;
        color: black !important;
    }

    tr {
        page-break-inside: avoid;
    }
}

/* 手機版 */

@media (max-width: 768px) {

    main {
        margin: 25px auto;
        padding: 0 14px;
    }

    header {
        padding: 20px;
    }

    .header-right {
        gap: 10px;
    }

    header span {
        display: none;
    }

    .dashboard {
        grid-template-columns: 1fr;
    }

    .search-form {
        grid-template-columns: 1fr;
    }

    .table-toolbar {
        align-items: flex-start;
        flex-direction: column;
    }
}

</style>

</head>

<body>

<header>

    <div class="logo">GUAMY.</div>

    <div class="header-right">

        <span>ADMIN MANAGEMENT</span>

        <a href="logout.php" class="logout-link">
            管理員登出
        </a>

    </div>

</header>

<main>

    <h1>訂單管理</h1>

    <?php if ($success !== ''): ?>

        <div class="success">
            <?= e($success) ?>
        </div>

    <?php endif; ?>

    <?php if ($error !== ''): ?>

        <div class="error">
            <?= e($error) ?>
        </div>

    <?php endif; ?>

    <p class="subtitle">
        GUAMY 精品女裝｜訂單資料管理系統
    </p>

    <!-- 統計資料 -->

    <section class="dashboard">

        <div class="stat-card">

            <p>目前查詢訂單數量</p>

            <strong>
                <?= number_format($totalOrders) ?>
            </strong>

        </div>

        <div class="stat-card">

            <p>目前查詢訂單總金額</p>

            <strong>
                NT$ <?= number_format($totalRevenue) ?>
            </strong>

        </div>

    </section>

    <!-- 搜尋與日期篩選 -->

    <section class="search-card no-print">

        <h2 class="search-title">
            訂單搜尋與篩選
        </h2>

        <form
            method="GET"
            action="orders.php"
            class="search-form"
        >

            <div class="form-group">

                <label>訂單編號／顧客姓名／電話</label>

                <input
                    type="text"
                    name="search"
                    placeholder="請輸入訂單編號、姓名或電話"
                    value="<?= e($search) ?>"
                >

            </div>

            <div class="form-group">

                <label>開始日期</label>

                <input
                    type="date"
                    name="date_from"
                    value="<?= e($dateFrom) ?>"
                >

            </div>

            <div class="form-group">

                <label>結束日期</label>

                <input
                    type="date"
                    name="date_to"
                    value="<?= e($dateTo) ?>"
                >

            </div>

            <div class="search-actions">

                <button
                    type="submit"
                    class="search-btn"
                >
                    搜尋訂單
                </button>

                <a
                    href="orders.php"
                    class="reset-btn"
                >
                    清除條件
                </a>

            </div>

        </form>

    </section>

    <!-- 訂單列表 -->

    <section class="table-card">

        <div class="table-toolbar">

            <h2 class="table-title">
                訂單列表
            </h2>

            <button
                type="button"
                class="print-btn no-print"
                onclick="window.print()"
            >
                列印目前訂單
            </button>

        </div>

        <div class="table-wrap">

            <table>

                <thead>

                    <tr>
                        <th>訂單編號</th>
                        <th>顧客姓名</th>
                        <th>電話</th>
                        <th>Email</th>
                        <th>收件地址</th>
                        <th>配送方式</th>
                        <th>訂單金額</th>
                        <th>訂單狀態</th>
                        <th>付款狀態</th>
                        <th>付款方式</th>
                        <th>建立時間</th>
                        <th class="no-print">操作</th>
                    </tr>

                </thead>

                <tbody>

                <?php if (empty($orders)): ?>

                    <tr>
                        <td colspan="12" class="empty">
                            目前沒有符合條件的訂單資料
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($orders as $order): ?>

                        <?php
                        $orderId = (int)$order['id'];

                        $isCancelled =
                            $order['order_status'] === 'cancelled';

                        $isRefunded = in_array(
                            $order['payment_status'],
                            ['partially_refunded', 'refunded'],
                            true
                        );
                        ?>

                        <tr>

                            <!-- 訂單編號 -->

                            <td class="order-number">
                                <?= e($order['order_number']) ?>
                            </td>

                            <!-- 顧客姓名 -->

                            <td>
                                <?= e($order['customer_name']) ?>
                            </td>

                            <!-- 電話 -->

                            <td>
                                <?= e($order['customer_phone']) ?>
                            </td>

                            <!-- Email -->

                            <td>
                                <?= e($order['customer_email']) ?>
                            </td>

                            <!-- 收件地址 -->

                            <td>
                                <?= e($order['shipping_address']) ?>
                            </td>

                            <!-- 配送方式 -->

                            <td>

                                <?php
                                echo $order['shipping_method'] === 'home'
                                    ? '宅配'
                                    : (
                                        $order['shipping_method'] === 'store'
                                            ? '門市自取'
                                            : e($order['shipping_method'])
                                    );
                                ?>

                            </td>

                            <!-- 訂單金額 -->

                            <td class="price">

                                NT$ <?= number_format(
                                    (float)$order['total_amount']
                                ) ?>

                            </td>

                            

                            <!-- 訂單狀態 -->

<td class="no-print">

    <?php if ($order['order_status'] === 'pending'): ?>

        <select
            name="order_status"
            form="update-order-<?= $orderId ?>"
        >
            <option value="pending" selected>
                待處理
            </option>

            <option value="processing">
                處理中
            </option>

            <option value="cancelled">
                已取消
            </option>
        </select>

    <?php else: ?>

        <?php
        $orderStatusLabels = [
            'processing' => '處理中',
            'shipped' => '已出貨',
            'completed' => '已完成',
            'cancelled' => '已取消'
        ];
        ?>

        <span>
            <?= e(
                $orderStatusLabels[$order['order_status']]
                ?? $order['order_status']
            ) ?>
        </span>

        <input
            type="hidden"
            name="order_status"
            value="<?= e($order['order_status']) ?>"
            form="update-order-<?= $orderId ?>"
        >

    <?php endif; ?>

</td>

                            <!-- 付款狀態 -->

                            <td class="no-print">

                                <?php if ($isRefunded): ?>

                                    <!-- 退款狀態由退款管理維護，列表僅顯示 -->

                                    <select disabled>
                                        <option selected>
                                            <?= $order['payment_status'] === 'partially_refunded' ? '部分退款' : '已退款' ?>
                                        </option>
                                    </select>

                                    <input
                                        type="hidden"
                                        name="payment_status"
                                        value="<?= e($order['payment_status']) ?>"
                                        form="update-order-<?= $orderId ?>"
                                    >

                                <?php else: ?>

                                    <select
                                        name="payment_status"
                                        form="update-order-<?= $orderId ?>"
                                    >

                                        <option
                                            value="unpaid"
                                            <?= $order['payment_status'] === 'unpaid' ? 'selected' : '' ?>
                                        >
                                            未付款
                                        </option>

                                        <option
                                            value="paid"
                                            <?= $order['payment_status'] === 'paid' ? 'selected' : '' ?>
                                        >
                                            已付款
                                        </option>

                                    </select>

                                <?php endif; ?>

                            </td>

                            <!-- 付款方式 -->

                            <td>

                                <?php
                                $paymentMethod = $order['payment_method'] ?? '';

                                echo $paymentMethod === 'cod'
                                    ? '貨到付款'
                                    : (
                                        $paymentMethod !== ''
                                            ? e($paymentMethod)
                                            : '尚未設定'
                                    );
                                ?>

                            </td>

                            <!-- 建立時間 -->

                            <td>
                                <?= e($order['created_at']) ?>
                            </td>

                            <!-- 操作 -->

                            <td class="no-print">

                                <form
                                    id="update-order-<?= $orderId ?>"
                                    method="POST"
                                    action="orders.php"
                                >

                                    <input
                                        type="hidden"
                                        name="admin_update_order"
                                        value="1"
                                    >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= e($_SESSION['csrf_token']) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="order_id"
                                        value="<?= $orderId ?>"
                                    >

                                    <!-- 保留搜尋條件 -->

                                    <input
                                        type="hidden"
                                        name="search"
                                        value="<?= e($search) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="date_from"
                                        value="<?= e($dateFrom) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="date_to"
                                        value="<?= e($dateTo) ?>"
                                    >

                                    <button
                                        type="submit"
                                        class="update-btn"
                                        <?= $isCancelled ? 'disabled' : '' ?>
                                    >
                                        更新狀態
                                    </button>

                                </form>

                                <a
                                    href="order-detail.php?id=<?= $orderId ?>"
                                    class="detail-link"
                                >
                                    查看明細
                                </a>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

</main>

<footer>
    © 2026 GUAMY. ADMIN MANAGEMENT SYSTEM.
</footer>

</body>
</html>
