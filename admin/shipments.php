
<?php
date_default_timezone_set('Asia/Taipei');

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../backend/config/database.php';
require_once __DIR__ . '/../backend/lib/operations.php';

/* ========================================
   GUAMY 物流管理系統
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

// 管理員帳號
$adminName = $_SESSION['admin_username']
    ?? $_SESSION['username']
    ?? 'admin';

$adminName = mb_substr(
    (string)$adminName,
    0,
    100,
    'UTF-8'
);

$error = '';
$success = '';
$shipments = [];

/* ========================================
   CSRF Token
======================================== */

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/* ========================================
   物流狀態
======================================== */

$allowedShipmentStatus = [
    'pending',
    'shipped',
    'in_transit',
    'delivered',
    'exception',
    'returned'
];

$shipmentStatusLabels = [
    'pending' => '待出貨',
    'shipped' => '已出貨',
    'in_transit' => '配送中',
    'delivered' => '已送達',
    'exception' => '配送異常',
    'returned' => '退回'
];

/* ========================================
   物流狀態轉換規則
======================================== */

$allowedTransitions = [
    'pending' => [
        'pending',
        'shipped'
    ],

    'shipped' => [
        'shipped',
        'in_transit',
        'exception'
    ],

    'in_transit' => [
        'in_transit',
        'delivered',
        'exception'
    ],

    'exception' => [
        'exception',
        'in_transit',
        'returned'
    ],

    'delivered' => [
        'delivered'
    ],

    'returned' => [
        'returned'
    ]
];

/* ========================================
   儲存物流資料
======================================== */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['save_shipment'])
) {

    // CSRF 驗證
    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals(
            $_SESSION['csrf_token'],
            (string)$_POST['csrf_token']
        )
    ) {
        http_response_code(403);
        exit('安全驗證失敗，請重新整理頁面後再試。');
    }

    // 接收表單資料
    $orderId = (int)($_POST['order_id'] ?? 0);

    $recipientName = trim($_POST['recipient_name'] ?? '');
    $recipientPhone = trim($_POST['recipient_phone'] ?? '');
    $shippingAddress = trim($_POST['shipping_address'] ?? '');

    $carrierName = trim($_POST['carrier_name'] ?? '');
    $trackingNumber = trim($_POST['tracking_number'] ?? '');
    $trackingUrl = trim($_POST['tracking_url'] ?? '');

    // 出貨人員只能使用登入中的管理員帳號
    $shippedBy = $adminName;

    $shipmentStatus = strtolower(
        trim($_POST['shipment_status'] ?? 'pending')
    );

    $shipmentNote = trim($_POST['shipment_note'] ?? '');

    /* ========================================
       基本資料驗證
    ======================================== */

    if (
        $orderId <= 0 ||
        $recipientName === '' ||
        $recipientPhone === '' ||
        $shippingAddress === '' ||
        !in_array($shipmentStatus, $allowedShipmentStatus, true)
    ) {

        $error = '物流資料不完整或格式不正確。';

    } elseif (
        mb_strlen($recipientName, 'UTF-8') > 100 ||
        mb_strlen($recipientPhone, 'UTF-8') > 30 ||
        mb_strlen($shippingAddress, 'UTF-8') > 255 ||
        mb_strlen($carrierName, 'UTF-8') > 100 ||
        mb_strlen($trackingNumber, 'UTF-8') > 100 ||
        mb_strlen($shippedBy, 'UTF-8') > 100 ||
        mb_strlen($trackingUrl, 'UTF-8') > 255 ||
        mb_strlen($shipmentNote, 'UTF-8') > 500
    ) {

        $error = '欄位長度超過限制，請重新確認。';

    // 出貨、配送中、已送達必須有物流公司及單號
    } elseif (
        in_array(
            $shipmentStatus,
            ['shipped', 'in_transit', 'delivered'],
            true
        ) &&
        (
            $carrierName === '' ||
            $trackingNumber === ''
        )
    ) {

        $error = '出貨、配送中或已送達時，必須填寫物流公司及物流單號。';

    } elseif (
        $shipmentStatus === 'exception' &&
        $shipmentNote === ''
    ) {

        $error = '選擇「配送異常」時，請填寫異常原因。';

    } elseif (
        $trackingUrl !== '' &&
        (
            !filter_var($trackingUrl, FILTER_VALIDATE_URL) ||
            !in_array(
                strtolower((string)parse_url(
                    $trackingUrl,
                    PHP_URL_SCHEME
                )),
                ['http', 'https'],
                true
            )
        )
    ) {

        $error = '物流查詢網址格式不正確，請使用 HTTP 或 HTTPS 網址。';

    } else {

        try {

            $pdo->beginTransaction();

            /* ========================================
               1. 鎖定訂單
            ======================================== */

            $orderStmt = $pdo->prepare("
                SELECT
                    id,
                    order_number,
                    order_status,
                    customer_name,
                    customer_phone,
                    shipping_address,
                    shipping_method
                FROM orders
                WHERE id = ?
                FOR UPDATE
            ");

            $orderStmt->execute([$orderId]);

            $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

            if (!$order) {
                throw new DomainException('找不到指定訂單。');
            }

            // 已取消訂單不能建立物流資料
            if ($order['order_status'] === 'cancelled') {
                throw new DomainException(
                    '已取消的訂單不能建立或更新物流資料。'
                );
            }

            // 限制可建立物流資料的訂單狀態
            if (!in_array(
                $order['order_status'],
                ['pending', 'processing', 'shipped', 'completed'],
                true
            )) {
                throw new DomainException(
                    '目前訂單狀態不允許建立物流資料。'
                );
            }

            /* ========================================
               2. 鎖定既有物流資料
            ======================================== */

            $existingStmt = $pdo->prepare("
                SELECT
                    id,
                    shipment_status,
                    shipped_at,
                    delivered_at
                FROM shipments
                WHERE order_id = ?
                LIMIT 1
                FOR UPDATE
            ");

            $existingStmt->execute([$orderId]);

            $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);

            $oldShipmentStatus = $existing['shipment_status'] ?? null;

            if ($oldShipmentStatus !== null) {
                $oldShipmentStatus = strtolower(
                    trim((string)$oldShipmentStatus)
                );
            }

            /* ========================================
               3. 物流狀態轉換檢查
            ======================================== */

            if ($oldShipmentStatus === null) {

                // 新物流資料只能建立為待出貨或已出貨
                $allowedNewStatuses = [
                    'pending',
                    'shipped'
                ];

                $allowedStatuses = $allowedNewStatuses;

            } else {

                $allowedStatuses =
                    $allowedTransitions[$oldShipmentStatus] ?? [];
            }

            if (!in_array(
                $shipmentStatus,
                $allowedStatuses,
                true
            )) {
                throw new DomainException(
                    '物流狀態轉換不符合規則，請依照正常配送流程更新。'
                );
            }

            // 退回後不可再次出貨
            if (
                $oldShipmentStatus === 'returned' &&
                $shipmentStatus !== 'returned'
            ) {
                throw new DomainException(
                    '訂單已退回，不能重新出貨或恢復配送。'
                );
            }

            // 已送達後不可倒退
            if (
                $oldShipmentStatus === 'delivered' &&
                $shipmentStatus !== 'delivered'
            ) {
                throw new DomainException(
                    '訂單已送達，不允許修改回其他物流狀態。'
                );
            }

            /* ========================================
               4. 訂單與物流狀態一致性檢查
            ======================================== */

            $currentOrderStatus = $order['order_status'];

            // 新增待出貨物流資料
            if (
                $oldShipmentStatus === null &&
                $shipmentStatus === 'pending'
            ) {
                if (!in_array(
                    $currentOrderStatus,
                    ['pending', 'processing'],
                    true
                )) {
                    throw new DomainException(
                        '目前訂單狀態不允許建立待出貨物流資料。'
                    );
                }
            }

            // 出貨、配送中、異常、退回
            // 訂單必須先進入處理中或已出貨
            if (
                in_array(
                    $shipmentStatus,
                    ['shipped', 'in_transit', 'exception', 'returned'],
                    true
                ) &&
                !in_array(
                    $currentOrderStatus,
                    ['processing', 'shipped'],
                    true
                )
            ) {
                throw new DomainException(
                    '請先在訂單管理將訂單更新為「處理中」，才能進行出貨或配送。'
                );
            }

            // 送達時，訂單必須已經出貨
            if (
                $shipmentStatus === 'delivered' &&
                !in_array(
                    $currentOrderStatus,
                    ['shipped', 'completed'],
                    true
                )
            ) {
                throw new DomainException(
                    '訂單必須先完成出貨，才能登記物流送達。'
                );
            }

            // 已完成訂單不能再進入配送異常或退回流程
            if (
                $currentOrderStatus === 'completed' &&
                in_array(
                    $shipmentStatus,
                    ['exception', 'returned'],
                    true
                )
            ) {
                throw new DomainException(
                    '已完成訂單如需退貨或退款，請透過退貨退款流程處理。'
                );
            }

            /* ========================================
               5. 自動記錄出貨與送達時間
            ======================================== */

            $shippedAt = $existing['shipped_at'] ?? null;
            $deliveredAt = $existing['delivered_at'] ?? null;

            if (
                in_array(
                    $shipmentStatus,
                    ['shipped', 'in_transit', 'delivered'],
                    true
                ) &&
                $shippedAt === null
            ) {
                $shippedAt = date('Y-m-d H:i:s');
            }

            if (
                $shipmentStatus === 'delivered' &&
                $deliveredAt === null
            ) {
                $deliveredAt = date('Y-m-d H:i:s');
            }

            /* ========================================
               6. 建立或更新物流資料
            ======================================== */

            if ($existing) {

                $updateStmt = $pdo->prepare("
                    UPDATE shipments
                    SET
                        recipient_name = ?,
                        recipient_phone = ?,
                        shipping_address = ?,
                        shipping_method = ?,
                        carrier_name = ?,
                        tracking_number = ?,
                        tracking_url = ?,
                        shipped_by = ?,
                        shipment_status = ?,
                        shipped_at = ?,
                        delivered_at = ?
                    WHERE order_id = ?
                ");

                $updateStmt->execute([
                    $recipientName,
                    $recipientPhone,
                    $shippingAddress,
                    $order['shipping_method'],
                    $carrierName,
                    $trackingNumber,
                    $trackingUrl,
                    $shippedBy,
                    $shipmentStatus,
                    $shippedAt,
                    $deliveredAt,
                    $orderId
                ]);

                $shipmentId = (int)$existing['id'];

            } else {

                $insertStmt = $pdo->prepare("
                    INSERT INTO shipments (
                        order_id,
                        recipient_name,
                        recipient_phone,
                        shipping_address,
                        shipping_method,
                        carrier_name,
                        tracking_number,
                        tracking_url,
                        shipped_by,
                        shipment_status,
                        shipped_at,
                        delivered_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");

                $insertStmt->execute([
                    $orderId,
                    $recipientName,
                    $recipientPhone,
                    $shippingAddress,
                    $order['shipping_method'],
                    $carrierName,
                    $trackingNumber,
                    $trackingUrl,
                    $shippedBy,
                    $shipmentStatus,
                    $shippedAt,
                    $deliveredAt
                ]);

                $shipmentId = (int)$pdo->lastInsertId();
            }

            /* ========================================
               7. 自動同步訂單狀態
            ======================================== */

            if (
                in_array(
                    $shipmentStatus,
                    ['shipped', 'in_transit'],
                    true
                )
            ) {

                // 正式出貨或配送中，訂單更新為已出貨
                if ($currentOrderStatus === 'processing') {

                    $orderUpdate = $pdo->prepare("
                        UPDATE orders
                        SET order_status = 'shipped'
                        WHERE id = ?
                        AND order_status = 'processing'
                    ");

                    $orderUpdate->execute([$orderId]);
                }

            } elseif ($shipmentStatus === 'delivered') {

                // 物流送達，訂單更新為已完成
                if ($currentOrderStatus === 'shipped') {

                    $orderUpdate = $pdo->prepare("
                        UPDATE orders
                        SET order_status = 'completed'
                        WHERE id = ?
                        AND order_status = 'shipped'
                    ");

                    $orderUpdate->execute([$orderId]);
                }
            }

            // exception 與 returned 不直接修改訂單狀態
            // 避免破壞訂單與退款流程

            /* ========================================
               8. 新增物流狀態歷程
            ======================================== */

            if ($oldShipmentStatus !== $shipmentStatus) {

                $statusNote = (
                    $shipmentStatus === 'exception'
                )
                    ? $shipmentNote
                    : (
                        $shipmentStatus === 'returned'
                            ? '物流退回'
                            : '物流狀態更新'
                    );

                $logStmt = $pdo->prepare("
                    INSERT INTO shipment_logs (
                        shipment_id,
                        order_id,
                        shipment_status,
                        status_note,
                        changed_by
                    ) VALUES (?, ?, ?, ?, ?)
                ");

                $logStmt->execute([
                    $shipmentId,
                    $orderId,
                    $shipmentStatus,
                    $statusNote,
                    $adminName
                ]);

                recordAdminActivity($pdo, 'shipment.status_update', 'shipment', $shipmentId, [
                    'order_id' => $orderId,
                    'from_status' => $oldShipmentStatus,
                    'to_status' => $shipmentStatus,
                    'tracking_number' => $trackingNumber,
                ]);
            }

            /* ========================================
               9. 提交交易
            ======================================== */

            $pdo->commit();

            $success = '物流資料儲存成功！';

        } catch (Throwable $exception) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            // 詳細錯誤只寫入伺服器日誌
            error_log($exception->getMessage());

            // 業務規則錯誤可顯示明確訊息
            if ($exception instanceof DomainException) {
                $error = $exception->getMessage();
            } else {
                $error = '物流資料儲存失敗，請稍後再試或聯絡系統管理員。';
            }
        }
    }
}

/* ========================================
   搜尋物流資料
======================================== */

// 支援 GET / POST
$search = trim($_GET['search'] ?? $_POST['search'] ?? '');

try {

    $sql = "
        SELECT
            o.id AS order_id,
            o.order_number,
            o.customer_name,
            o.customer_phone,
            o.shipping_address AS order_address,
            o.shipping_method AS order_shipping_method,
            o.order_status,

            s.id AS shipment_id,
            s.recipient_name,
            s.recipient_phone,
            s.shipping_address,
            s.shipping_method,
            s.carrier_name,
            s.tracking_number,
            s.tracking_url,
            s.shipped_by,
            s.shipment_status,
            s.shipped_at,
            s.delivered_at

        FROM orders o

        LEFT JOIN shipments s
            ON s.order_id = o.id

        WHERE o.order_status != 'cancelled'
    ";

    $params = [];

    if ($search !== '') {

        $sql .= "
            AND (
                o.order_number LIKE ?
                OR o.customer_name LIKE ?
                OR o.customer_phone LIKE ?
                OR s.tracking_number LIKE ?
            )
        ";

        $keyword = '%' . $search . '%';

        $params = [
            $keyword,
            $keyword,
            $keyword,
            $keyword
        ];
    }

    $sql .= " ORDER BY o.id DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $shipments = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $exception) {

    error_log($exception->getMessage());

    $error = '物流資料讀取失敗，請確認資料表設定。';
}

/* ========================================
   統計資料
======================================== */

$totalOrders = count($shipments);

$totalShipped = 0;
$totalDelivered = 0;
$totalPending = 0;

foreach ($shipments as $shipment) {

    $status = $shipment['shipment_status'] ?? '';

    if (in_array(
        $status,
        ['shipped', 'in_transit'],
        true
    )) {
        $totalShipped++;
    }

    if ($status === 'delivered') {
        $totalDelivered++;
    }

    if ($status === '' || $status === 'pending') {
        $totalPending++;
    }
}

?>

<!DOCTYPE html>
<html lang="zh-Hant">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>GUAMY | 物流管理系統</title>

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
    color: white;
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
    gap: 20px;
}

.header-right span {
    font-size: 13px;
    letter-spacing: 2px;
}

.logout-link {
    background: var(--brand-primary);
    color: white;
    text-decoration: none;
    padding: 10px 18px;
    border-radius: 4px;
}

.logout-link:hover {
    background: #8C4057;
}

/* 主內容 */

main {
    max-width: 1600px;
    margin: 40px auto;
    padding: 0 24px;
}

h1,
h2 {
    color: var(--brand-primary);
}

.subtitle {
    color: #887D78;
    margin-bottom: 30px;
}

/* 卡片 */

.card {
    background: white;
    border: 1px solid var(--border);
    padding: 24px;
    margin-bottom: 24px;
}

/* 訊息 */

.message {
    padding: 16px;
    margin-bottom: 20px;
    border-radius: 4px;
}

.success {
    background: #E8F5E9;
    color: #256029;
}

.error {
    background: #FCE8E8;
    color: #9B2424;
}

/* 統計 */

.dashboard {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 20px;
    margin-bottom: 28px;
}

.stat-card {
    background: white;
    border: 1px solid var(--border);
    padding: 25px;
}

.stat-card p {
    color: #887D78;
    margin: 0 0 12px;
}

.stat-card strong {
    color: var(--brand-primary);
    font-size: 30px;
}

/* 搜尋 */

.search-form {
    display: flex;
    gap: 12px;
    align-items: end;
}

.form-group {
    display: flex;
    flex-direction: column;
    gap: 8px;
    flex: 1;
}

label {
    font-size: 13px;
    font-weight: bold;
}

input,
select,
textarea {
    width: 100%;
    padding: 10px 12px;
    border: 1px solid var(--border);
    border-radius: 4px;
    background: white;
    font-size: 14px;
    color: var(--text-dark);
}

input:focus,
select:focus,
textarea:focus {
    outline: 1px solid var(--brand-primary);
}

input[readonly] {
    background: #F3EFEB;
    color: #756A65;
}

textarea {
    resize: vertical;
}

/* 按鈕 */

button,
.btn {
    border: none;
    border-radius: 4px;
    padding: 11px 18px;
    cursor: pointer;
    text-decoration: none;
    font-size: 13px;
    text-align: center;
}

.primary-btn {
    background: var(--brand-primary);
    color: white;
}

.primary-btn:hover {
    background: var(--brand-dark);
}

.reset-btn {
    background: #E8DDD4;
    color: var(--text-dark);
}

/* 表格 */

.table-wrap {
    overflow-x: auto;
}

table {
    width: 100%;
    min-width: 1350px;
    border-collapse: collapse;
}

th,
td {
    padding: 14px 12px;
    border-bottom: 1px solid var(--border);
    text-align: left;
    vertical-align: top;
    font-size: 13px;
}

th {
    background: var(--brand-dark);
    color: white;
    white-space: nowrap;
}

tr:hover td {
    background: #FBF8F5;
}

.order-number {
    color: var(--brand-primary);
    font-weight: bold;
}

/* 物流表單 */

.shipment-form {
    min-width: 240px;
    display: flex;
    flex-direction: column;
    gap: 9px;
}

.status-label {
    color: var(--brand-primary);
    font-weight: bold;
}

.muted {
    color: #887D78;
    font-size: 12px;
    line-height: 1.6;
}

.empty {
    text-align: center;
    padding: 35px;
    color: #887D78;
}

/* 頁尾 */

footer {
    text-align: center;
    padding: 30px;
    color: #887D78;
    font-size: 12px;
}

/* 手機版 */

@media (max-width: 768px) {

    main {
        padding: 0 14px;
        margin: 25px auto;
    }

    header {
        padding: 20px;
    }

    .header-right {
        gap: 8px;
    }

    .header-right span {
        display: none;
    }

    .dashboard {
        grid-template-columns: 1fr;
    }

    .search-form {
        flex-direction: column;
        align-items: stretch;
    }

}

</style>

</head>

<body>

<header>

    <div class="logo">GUAMY.</div>

    <div class="header-right">

        <span>SHIPPING MANAGEMENT</span>

        <a href="logout.php" class="logout-link">
            管理員登出
        </a>

    </div>

</header>

<main>

    <h1>物流管理</h1>

    <p class="subtitle">
        GUAMY 精品女裝｜訂單出貨與物流追蹤管理系統
    </p>

    <?php if ($success !== ''): ?>

        <div class="message success">
            <?= e($success) ?>
        </div>

    <?php endif; ?>

    <?php if ($error !== ''): ?>

        <div class="message error">
            <?= e($error) ?>
        </div>

    <?php endif; ?>

    <!-- 統計資料 -->

    <section class="dashboard">

        <div class="stat-card">
            <p>訂單總數</p>
            <strong><?= number_format($totalOrders) ?></strong>
        </div>

        <div class="stat-card">
            <p>出貨／配送中</p>
            <strong><?= number_format($totalShipped) ?></strong>
        </div>

        <div class="stat-card">
            <p>已送達</p>
            <strong><?= number_format($totalDelivered) ?></strong>
        </div>

    </section>

    <!-- 搜尋 -->

    <section class="card">

        <h2>物流搜尋</h2>

        <form
            method="GET"
            action="shipments.php"
            class="search-form"
        >

            <div class="form-group">

                <label>
                    訂單編號／顧客姓名／電話／物流單號
                </label>

                <input
                    type="text"
                    name="search"
                    placeholder="請輸入搜尋關鍵字"
                    value="<?= e($search) ?>"
                >

            </div>

            <button type="submit" class="primary-btn">
                搜尋
            </button>

            <a
                href="shipments.php"
                class="btn reset-btn"
            >
                清除
            </a>

        </form>

    </section>

    <!-- 物流列表 -->

    <section class="card">

        <h2>物流訂單列表</h2>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>訂單編號</th>
                        <th>顧客姓名</th>
                        <th>原訂單配送地址</th>
                        <th>物流狀態</th>
                        <th>出貨時間</th>
                        <th>送達時間</th>
                        <th>物流資料設定</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (empty($shipments)): ?>

                    <tr>
                        <td colspan="7" class="empty">
                            目前沒有符合條件的訂單。
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($shipments as $shipment): ?>

                        <?php

                        $shipmentStatus =
                            $shipment['shipment_status'] ?? 'pending';

                        $recipientName =
                            $shipment['recipient_name']
                            ?: $shipment['customer_name'];

                        $recipientPhone =
                            $shipment['recipient_phone']
                            ?: $shipment['customer_phone'];

                        $shippingAddress =
                            $shipment['shipping_address']
                            ?: $shipment['order_address'];

                        $trackingNumber =
                            $shipment['tracking_number'] ?? '';

                        $isLocked = in_array(
                            $shipmentStatus,
                            ['delivered', 'returned'],
                            true
                        );

                        ?>

                        <tr>

                            <!-- 訂單編號 -->

                            <td class="order-number">

                                <?= e($shipment['order_number']) ?>

                                <div class="muted">
                                    ID：<?= (int)$shipment['order_id'] ?>
                                </div>

                            </td>

                            <!-- 顧客姓名 -->

                            <td>
                                <?= e($shipment['customer_name']) ?>
                            </td>

                            <!-- 原訂單配送地址 -->

                            <td>

                                <?= e($shipment['order_address']) ?>

                                <div class="muted">

                                    <?= e(
                                        $shipment['order_shipping_method'] === 'home'
                                            ? '宅配'
                                            : (
                                                $shipment['order_shipping_method'] === 'store'
                                                    ? '超商取貨'
                                                    : $shipment['order_shipping_method']
                                            )
                                    ) ?>

                                </div>

                            </td>

                            <!-- 物流狀態 -->

                            <td class="status-label">

                                <?= e(
                                    $shipmentStatusLabels[$shipmentStatus]
                                    ?? '未知狀態'
                                ) ?>

                                <div class="muted">
                                    訂單：
                                    <?= e($shipment['order_status']) ?>
                                </div>

                            </td>

                            <!-- 出貨時間 -->

                            <td>
                                <?= e($shipment['shipped_at'] ?? '尚未出貨') ?>
                            </td>

                            <!-- 送達時間 -->

                            <td>
                                <?= e($shipment['delivered_at'] ?? '尚未送達') ?>
                            </td>

                            <!-- 物流設定 -->

                            <td>

                                <form
                                    method="POST"
                                    action="shipments.php"
                                    class="shipment-form"
                                >

                                    <input
                                        type="hidden"
                                        name="save_shipment"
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
                                        value="<?= (int)$shipment['order_id'] ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="search"
                                        value="<?= e($search) ?>"
                                    >

                                    <label>收件人姓名</label>

                                    <input
                                        type="text"
                                        name="recipient_name"
                                        maxlength="100"
                                        required
                                        value="<?= e($recipientName) ?>"
                                    >

                                    <label>聯絡電話</label>

                                    <input
                                        type="text"
                                        name="recipient_phone"
                                        maxlength="30"
                                        required
                                        value="<?= e($recipientPhone) ?>"
                                    >

                                    <label>收件地址</label>

                                    <input
                                        type="text"
                                        name="shipping_address"
                                        maxlength="255"
                                        required
                                        value="<?= e($shippingAddress) ?>"
                                    >

                                    <label>物流公司</label>

                                    <input
                                        type="text"
                                        name="carrier_name"
                                        maxlength="100"
                                        placeholder="例如：黑貓宅急便、7-11"
                                        value="<?= e($shipment['carrier_name'] ?? '') ?>"
                                    >

                                    <label>出貨人員</label>

                                    <input
                                        type="text"
                                        value="<?= e($shipment['shipped_by'] ?: $adminName) ?>"
                                        readonly
                                    >

                                    <div class="muted">
                                        出貨人員由目前登入的管理員帳號自動記錄。
                                    </div>

                                    <label>物流追蹤單號</label>

                                    <input
                                        type="text"
                                        name="tracking_number"
                                        maxlength="100"
                                        placeholder="請輸入物流單號"
                                        value="<?= e($trackingNumber) ?>"
                                    >

                                    <label>物流查詢網址</label>

                                    <input
                                        type="url"
                                        name="tracking_url"
                                        maxlength="255"
                                        placeholder="https://..."
                                        value="<?= e($shipment['tracking_url'] ?? '') ?>"
                                    >

                                    <label>物流狀態</label>

                                    <select
                                        name="shipment_status"
                                        required
                                        <?= $isLocked ? 'disabled' : '' ?>
                                    >

                                        <?php foreach (
                                            $shipmentStatusLabels as $key => $label
                                        ): ?>

                                            <option
                                                value="<?= e($key) ?>"
                                                <?= $shipmentStatus === $key ? 'selected' : '' ?>
                                            >
                                                <?= e($label) ?>
                                            </option>

                                        <?php endforeach; ?>

                                    </select>

                                    <?php if ($isLocked): ?>

                                        <input
                                            type="hidden"
                                            name="shipment_status"
                                            value="<?= e($shipmentStatus) ?>"
                                        >

                                        <div class="muted">
                                            此物流狀態已終止，不能再修改配送流程。
                                        </div>

                                    <?php endif; ?>

                                    <label>物流備註／配送異常原因</label>

                                    <textarea
                                        name="shipment_note"
                                        rows="3"
                                        maxlength="500"
                                        placeholder="選擇「配送異常」時，請填寫原因。最多 500 字。"
                                    ></textarea>

                                    <div class="muted">
                                        選擇配送異常時必填，原因會記錄在物流歷程中。
                                    </div>

                                    <button
                                        type="submit"
                                        class="primary-btn"
                                    >
                                        <?= !empty($shipment['shipment_id'])
                                            ? '更新物流資料'
                                            : '建立物流資料' ?>
                                    </button>

                                </form>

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
    © 2026 GUAMY. SHIPPING MANAGEMENT SYSTEM.
</footer>

</body>
</html>
