
<?php
require_once __DIR__ . '/../backend/lib/session.php';
startGuamySession();

// 1. 登入驗證
if (empty($_SESSION['customer_id'])) {
    header('Location: login.php');
    exit;
}

// 2. 資料庫連線
require_once __DIR__ . '/../backend/config/database.php';

// 3. 安全輸出
function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// 4. 取得會員及訂單 ID
$customerId = (int)$_SESSION['customer_id'];
$orderId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$orderId || $orderId < 1) {
    http_response_code(404);
    exit('找不到指定訂單。');
}

$order = null;
$items = [];
$shipment = null;
$refunds = [];
$error = null;

// 5. 狀態翻譯
function statusText($status): string {
    $map = [
        'pending' => '待處理',
        'processing' => '處理中',
        'shipped' => '已出貨',
        'delivered' => '已送達',
        'completed' => '已完成',
        'cancelled' => '已取消',
        'unpaid' => '尚未付款',
        'paid' => '已付款',
        'refunded' => '已退款',
        'rejected' => '已拒絕'
    ];

    return $map[strtolower((string)$status)] ?? (string)$status;
}

// 付款方式翻譯
function paymentMethodText($method): string {
    $map = ['cod' => '貨到付款'];
    $value = trim((string)$method);
    return $value === '' ? '未指定' : ($map[strtolower($value)] ?? $value);
}

// 6. 退款方式翻譯
function refundMethodText($method): string {
    $map = [
        'bank_transfer' => '銀行轉帳',
        'credit_card' => '信用卡退款',
        'original_payment' => '原付款方式退回',
        'cash' => '現金退款',
        'other' => '其他方式'
    ];

    return $map[strtolower((string)$method)] ?? (string)$method;
}

try {

    // 7. 查詢訂單
    // 必須同時符合訂單 ID 及目前登入會員 ID
    $stmt = $pdo->prepare("
        SELECT *
        FROM orders
        WHERE id = :order_id
          AND customer_id = :customer_id
        LIMIT 1
    ");

    $stmt->execute([
        ':order_id' => $orderId,
        ':customer_id' => $customerId
    ]);

    $order = $stmt->fetch();

    // 不存在或不是自己的訂單
    if (!$order) {
        http_response_code(404);
        exit('找不到訂單，或您沒有權限查看此訂單。');
    }

    // 8. 查詢商品明細
    $itemStmt = $pdo->prepare("
        SELECT
            product_name,
            selected_size,
            selected_color,
            unit_price,
            quantity,
            subtotal
        FROM order_items
        WHERE order_id = :order_id
        ORDER BY id ASC
    ");

    $itemStmt->execute([
        ':order_id' => $orderId
    ]);

    $items = $itemStmt->fetchAll();

    // 9. 查詢物流資料
    $shipStmt = $pdo->prepare("
        SELECT
            recipient_name,
            recipient_phone,
            shipping_address,
            shipping_method,
            tracking_number,
            shipment_status,
            shipped_at,
            delivered_at,
            carrier_name,
            shipped_by,
            tracking_url
        FROM shipments
        WHERE order_id = :order_id
        LIMIT 1
    ");

    $shipStmt->execute([
        ':order_id' => $orderId
    ]);

    $shipment = $shipStmt->fetch();

    // 10. 查詢退款紀錄
    // 只查詢目前這筆訂單的退款資料
    $refundStmt = $pdo->prepare("
        SELECT
            id,
            refund_number,
            refund_amount,
            refund_reason,
            refund_method,
            refund_status,
            requested_at,
            completed_at
        FROM refunds
        WHERE order_id = :order_id
        ORDER BY requested_at DESC, id DESC
    ");

    $refundStmt->execute([
        ':order_id' => $orderId
    ]);

    $refunds = $refundStmt->fetchAll();

} catch (PDOException $e) {

    error_log($e->getMessage());

    $error = '訂單資料讀取失敗，請稍後再試。';
}

// 11. 物流狀態
$shipmentStatus = strtolower(
    (string)($shipment['shipment_status'] ?? 'pending')
);

$timeline = [
    'pending' => [
        'label' => '等待出貨',
        'step' => 1
    ],
    'processing' => [
        'label' => '處理中',
        'step' => 1
    ],
    'shipped' => [
        'label' => '商品已出貨',
        'step' => 2
    ],
    'in_transit' => [
        'label' => '配送中',
        'step' => 2
    ],
    'delivered' => [
        'label' => '商品已送達',
        'step' => 3
    ],
    'completed' => [
        'label' => '訂單已完成',
        'step' => 3
    ]
];

$currentStep = $timeline[$shipmentStatus]['step'] ?? 1;
$currentStatusLabel = $timeline[$shipmentStatus]['label']
    ?? statusText($shipmentStatus);

// 12. 安全檢查物流網址
$trackingUrl = '';

if (!empty($shipment['tracking_url'])) {
    $candidate = trim($shipment['tracking_url']);

    if (
        filter_var($candidate, FILTER_VALIDATE_URL) &&
        in_array(
            strtolower((string)parse_url($candidate, PHP_URL_SCHEME)),
            ['http', 'https'],
            true
        )
    ) {
        $trackingUrl = $candidate;
    }
}

// 13. 退款統計
$totalRefundAmount = 0;

foreach ($refunds as $refund) {
    if (strtolower((string)$refund['refund_status']) === 'completed') {
        $totalRefundAmount += (float)$refund['refund_amount'];
    }
}

?>

<!DOCTYPE html>
<html lang="zh-Hant">

<head>

<meta charset="UTF-8">

<meta name="viewport"
content="width=device-width, initial-scale=1.0">

<title>訂單詳細資料 | GUAMY</title>

<style>

:root {
    --brand-primary: #641C32;
    --brand-dark: #39101F;
    --brand-gold: #C4A46A;
    --bg-soft: #F8F5F0;
    --text-dark: #292326;
    --text-muted: #8A7D78;
    --border: #E8DDD4;
    --success: #54846A;
    --warning: #B88736;
    --danger: #B83B32;
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family:
        -apple-system,
        BlinkMacSystemFont,
        "Noto Sans TC",
        sans-serif;

    background: var(--bg-soft);
    color: var(--text-dark);
}

a {
    text-decoration: none;
    color: inherit;
}

/* HEADER */

.header {
    height: 85px;
    background: #fff;
    border-bottom: 1px solid var(--border);

    display: flex;
    justify-content: space-between;
    align-items: center;

    padding: 0 8%;
}

.logo {
    font-family: Georgia, serif;
    font-size: 30px;
    font-weight: bold;
    letter-spacing: 4px;
    color: var(--brand-primary);
}

.logo span {
    color: var(--brand-gold);
}

.header-link {
    color: var(--brand-primary);
    font-size: 12px;
    letter-spacing: 1px;
}

/* MAIN */

.main {
    max-width: 1050px;
    margin: auto;
    padding: 65px 25px;
}

.eyebrow {
    color: var(--brand-gold);
    font-size: 11px;
    letter-spacing: 5px;
    margin-bottom: 12px;
}

h1 {
    font-family: Georgia, serif;
    color: var(--brand-primary);
    font-size: 35px;
    margin-bottom: 12px;
}

.subtitle {
    color: var(--text-muted);
    font-size: 14px;
    margin-bottom: 30px;
}

.back-link {
    display: inline-block;
    color: var(--brand-primary);
    font-size: 13px;
    margin-bottom: 25px;
}

/* CARD */

.card {
    background: #fff;
    border: 1px solid var(--border);
    margin-bottom: 22px;
    padding: 30px;
}

.card-title {
    color: var(--brand-primary);
    font-family: Georgia, serif;
    font-size: 21px;
    margin-bottom: 25px;
}

/* ORDER HEADER */

.order-header {
    background: var(--brand-primary);
    color: white;
    padding: 30px;
    margin-bottom: 22px;
}

.order-header p {
    color: var(--brand-gold);
    font-size: 11px;
    letter-spacing: 3px;
    margin-bottom: 12px;
}

.order-header h2 {
    font-size: 20px;
    overflow-wrap: anywhere;
}

.order-header span {
    display: block;
    margin-top: 12px;
    font-size: 13px;
    color: #E9DDE0;
}

/* INFO */

.info-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 22px;
}

.info-item label {
    display: block;
    color: var(--text-muted);
    font-size: 11px;
    margin-bottom: 8px;
}

.info-item p {
    font-size: 14px;
    overflow-wrap: anywhere;
}

/* PRODUCTS */

.product {
    display: flex;
    justify-content: space-between;
    gap: 20px;
    padding: 20px 0;
    border-bottom: 1px solid var(--border);
}

.product:last-child {
    border-bottom: none;
}

.product h3 {
    color: var(--brand-primary);
    font-size: 15px;
    margin-bottom: 10px;
}

.product p {
    color: var(--text-muted);
    font-size: 12px;
    line-height: 2;
}

.price {
    color: var(--brand-primary);
    font-weight: bold;
    white-space: nowrap;
}

/* TRACKING */

.tracking-number {
    background: var(--bg-soft);
    padding: 16px;
    margin-bottom: 25px;
    font-size: 14px;
    overflow-wrap: anywhere;
}

.tracking-number strong {
    color: var(--brand-primary);
}

.timeline {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 10px;
    position: relative;
    margin: 35px 0 25px;
}

.timeline-item {
    text-align: center;
    position: relative;
    z-index: 1;
}

.timeline-circle {
    width: 35px;
    height: 35px;
    border-radius: 50%;
    background: #EAE3DD;
    color: var(--text-muted);

    display: flex;
    justify-content: center;
    align-items: center;

    margin: 0 auto 12px;
    font-weight: bold;
}

.timeline-item.active .timeline-circle {
    background: var(--brand-primary);
    color: white;
}

.timeline-item p {
    font-size: 12px;
    color: var(--text-muted);
}

.timeline-item.active p {
    color: var(--brand-primary);
    font-weight: bold;
}

.tracking-details {
    border-top: 1px solid var(--border);
    padding-top: 22px;
}

.tracking-details p {
    font-size: 13px;
    line-height: 2.3;
    color: var(--text-muted);
}

.tracking-details strong {
    color: var(--text-dark);
}

/* BUTTON */

.track-btn {
    display: inline-block;
    margin-top: 20px;
    background: var(--brand-primary);
    color: white;
    padding: 14px 28px;
    font-size: 12px;
    letter-spacing: 1px;
}

.track-btn:hover {
    background: var(--brand-dark);
}

/* SUMMARY */

.summary-row {
    display: flex;
    justify-content: space-between;
    gap: 15px;
    padding: 12px 0;
    font-size: 13px;
    border-bottom: 1px solid var(--border);
}

.summary-row span:first-child {
    color: var(--text-muted);
}

.total {
    font-size: 20px;
    color: var(--brand-primary);
    font-weight: bold;
    border: none;
    padding-top: 22px;
}

/* REFUND */

.refund-card {
    background: linear-gradient(135deg, #fff 0%, #F8F1E9 100%);
    border: 1px solid var(--border);
    border-left: 5px solid var(--brand-gold);
    padding: 25px;
    margin-bottom: 20px;
}

.refund-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 20px;
}

.refund-number {
    color: var(--brand-primary);
    font-weight: bold;
    font-size: 14px;
    overflow-wrap: anywhere;
}

.refund-badge {
    display: inline-block;
    padding: 7px 14px;
    border-radius: 30px;
    font-size: 12px;
    font-weight: bold;
}

.refund-pending {
    background: #F3E9DD;
    color: #89653D;
}

.refund-processing {
    background: #FFF1D4;
    color: #A16C18;
}

.refund-completed {
    background: #E5F2E8;
    color: #39734B;
}

.refund-rejected {
    background: #FCE8E6;
    color: #A12D2D;
}

.refund-amount {
    background: var(--brand-dark);
    color: var(--brand-gold);
    padding: 20px;
    margin: 18px 0;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
}

.refund-amount span:first-child {
    color: #E9DDE0;
    font-size: 13px;
}

.refund-amount strong {
    font-size: 24px;
}

.refund-details {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 16px;
}

.refund-detail label {
    display: block;
    color: var(--text-muted);
    font-size: 11px;
    margin-bottom: 7px;
}

.refund-detail p {
    font-size: 13px;
    line-height: 1.8;
    overflow-wrap: anywhere;
}

.refund-total {
    background: #fff;
    border: 1px solid var(--border);
    padding: 20px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 20px;
}

.refund-total span {
    color: var(--text-muted);
    font-size: 13px;
}

.refund-total strong {
    color: var(--brand-primary);
    font-size: 22px;
}

.refund-empty {
    background: var(--bg-soft);
    border: 1px dashed var(--border);
    padding: 25px;
    text-align: center;
    color: var(--text-muted);
    font-size: 13px;
    line-height: 2;
}

/* ERROR */

.error {
    background: #FFF1F0;
    border: 1px solid #E9B9B5;
    color: #A12D2D;
    padding: 20px;
}

/* FOOTER */

.footer {
    text-align: center;
    padding: 30px;
    color: var(--text-muted);
    font-size: 11px;
    letter-spacing: 1px;
}

/* RWD */

@media (max-width: 768px) {

    .header {
        padding: 0 20px;
    }

    .main {
        padding: 40px 15px;
    }

    .info-grid,
    .refund-details {
        grid-template-columns: 1fr;
    }

    .card {
        padding: 22px;
    }

    .order-header {
        padding: 24px;
    }

    h1 {
        font-size: 29px;
    }

    .timeline-item p {
        font-size: 10px;
    }

    .product {
        flex-direction: column;
    }

    .refund-amount,
    .refund-total {
        align-items: flex-start;
        flex-direction: column;
    }

    .refund-amount strong {
        font-size: 21px;
    }
}

</style>

</head>

<body>

<header class="header">

    <a href="../index.html" class="logo">
        GUAMY<span>.</span>
    </a>

    <a href="../index.html" class="header-link">
        RETURN TO SHOP
    </a>

</header>

<main class="main">

    <div class="eyebrow">
        GUAMY EXCLUSIVE MEMBERSHIP
    </div>

    <h1>訂單詳細資料</h1>

    <p class="subtitle">
        查看您的訂單資訊、商品明細、配送進度與退款紀錄。
    </p>

    <a href="my-orders.php" class="back-link">
        ← 返回我的訂單
    </a>

    <?php if ($error): ?>

        <div class="error">
            <?= e($error) ?>
        </div>

    <?php else: ?>

        <!-- 訂單編號 -->

        <section class="order-header">

            <p>GUAMY ORDER DETAIL</p>

            <h2>
                <?= e($order['order_number']) ?>
            </h2>

            <span>
                訂單日期：
                <?= e($order['created_at']) ?>
            </span>

        </section>

        <!-- 收件資料 -->

        <section class="card">

            <h2 class="card-title">
                收件及訂單資訊
            </h2>

            <div class="info-grid">

                <div class="info-item">
                    <label>收件人</label>
                    <p>
                        <?= e($shipment['recipient_name']
                            ?? $order['customer_name']) ?>
                    </p>
                </div>

                <div class="info-item">
                    <label>聯絡電話</label>
                    <p>
                        <?= e($shipment['recipient_phone']
                            ?? $order['customer_phone']) ?>
                    </p>
                </div>

                <div class="info-item">
                    <label>配送地址</label>
                    <p>
                        <?= e($shipment['shipping_address']
                            ?? $order['shipping_address']) ?>
                    </p>
                </div>

                <div class="info-item">
                    <label>訂單狀態</label>
                    <p>
                        <?= e(statusText($order['order_status'])) ?>
                    </p>
                </div>

            </div>

        </section>

        <!-- 商品明細 -->

        <section class="card">

            <h2 class="card-title">
                商品明細
            </h2>

            <?php if (empty($items)): ?>

                <p>目前沒有商品明細。</p>

            <?php else: ?>

                <?php foreach ($items as $item): ?>

                    <div class="product">

                        <div>

                            <h3>
                                <?= e($item['product_name']) ?>
                            </h3>

                            <p>
                                尺寸：
                                <?= e($item['selected_size'] ?: '未指定') ?>
                            </p>

                            <p>
                                顏色：
                                <?= e($item['selected_color'] ?: '未指定') ?>
                            </p>

                            <p>
                                單價：
                                NT$<?= number_format((float)$item['unit_price']) ?>
                                × <?= (int)$item['quantity'] ?>
                            </p>

                        </div>

                        <div class="price">
                            NT$<?= number_format((float)$item['subtotal']) ?>
                        </div>

                    </div>

                <?php endforeach; ?>

            <?php endif; ?>

        </section>

        <!-- 物流追蹤 -->

        <section class="card">

            <h2 class="card-title">
                物流配送進度
            </h2>

            <?php if ($shipment): ?>

                <div class="tracking-number">

                    物流編號：

                    <strong>
                        <?= e($shipment['tracking_number'] ?: '尚未提供') ?>
                    </strong>

                </div>

                <div class="timeline">

                    <?php
                    $steps = [
                        1 => '等待出貨',
                        2 => '商品已出貨',
                        3 => '商品已送達'
                    ];
                    ?>

                    <?php foreach ($steps as $step => $label): ?>

                        <div class="timeline-item
                            <?= $currentStep >= $step ? 'active' : '' ?>">

                            <div class="timeline-circle">
                                <?= $step ?>
                            </div>

                            <p><?= e($label) ?></p>

                        </div>

                    <?php endforeach; ?>

                </div>

                <div class="tracking-details">

                    <p>
                        目前狀態：
                        <strong>
                            <?= e($currentStatusLabel) ?>
                        </strong>
                    </p>

                    <p>
                        物流公司：
                        <strong>
                            <?= e($shipment['carrier_name'] ?: '尚未指定') ?>
                        </strong>
                    </p>

                    <p>
                        出貨人員：
                        <strong>
                            <?= e($shipment['shipped_by'] ?: '尚未指定') ?>
                        </strong>
                    </p>

                    <p>
                        出貨時間：
                        <strong>
                            <?= e($shipment['shipped_at'] ?: '尚未出貨') ?>
                        </strong>
                    </p>

                    <p>
                        送達時間：
                        <strong>
                            <?= e($shipment['delivered_at'] ?: '尚未送達') ?>
                        </strong>
                    </p>

                </div>

                <?php if ($trackingUrl): ?>

                    <a
                        href="<?= e($trackingUrl) ?>"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="track-btn"
                    >
                        前往物流追蹤 →
                    </a>

                <?php endif; ?>

            <?php else: ?>

                <p>
                    目前物流資料尚未建立，請等待商家安排出貨。
                </p>

            <?php endif; ?>

        </section>

        <!-- 訂單金額 -->

        <section class="card">

            <h2 class="card-title">
                訂單金額
            </h2>

            <div class="summary-row">

                <span>商品及訂單金額</span>

                <span>
                    NT$<?= number_format((float)$order['total_amount']) ?>
                </span>

            </div>

            <div class="summary-row">

                <span>運費</span>

                <span>
                    NT$<?= number_format((float)$order['shipping_fee']) ?>
                </span>

            </div>

            <div class="summary-row">

                <span>付款方式</span>

                <span>
                    <?= e(paymentMethodText($order['payment_method'])) ?>
                </span>

            </div>

            <div class="summary-row">

                <span>付款狀態</span>

                <span>
                    <?= e(statusText($order['payment_status'])) ?>
                </span>

            </div>

            <div class="summary-row total">

                <span>訂單總金額</span>

                <span>
                    NT$<?= number_format((float)$order['total_amount']) ?>
                </span>

            </div>

        </section>

        <!-- 會員退款紀錄 -->

        <section class="card">

            <h2 class="card-title">
                退款申請與處理紀錄
            </h2>

            <?php if (!empty($refunds)): ?>

                <div class="refund-total">

                    <span>本筆訂單已完成退款總額</span>

                    <strong>
                        NT$<?= number_format($totalRefundAmount, 2) ?>
                    </strong>

                </div>

                <?php foreach ($refunds as $refund): ?>

                    <?php
                    $refundStatus = strtolower(
                        (string)$refund['refund_status']
                    );

                    $badgeClass = 'refund-pending';

                    if ($refundStatus === 'processing') {
                        $badgeClass = 'refund-processing';
                    } elseif ($refundStatus === 'completed') {
                        $badgeClass = 'refund-completed';
                    } elseif ($refundStatus === 'rejected') {
                        $badgeClass = 'refund-rejected';
                    }
                    ?>

                    <div class="refund-card">

                        <div class="refund-top">

                            <div class="refund-number">
                                退款編號：
                                <?= e($refund['refund_number']) ?>
                            </div>

                            <span class="refund-badge <?= e($badgeClass) ?>">
                                <?= e(statusText($refundStatus)) ?>
                            </span>

                        </div>

                        <div class="refund-amount">

                            <span>本次退款金額</span>

                            <strong>
                                NT$<?= number_format(
                                    (float)$refund['refund_amount'],
                                    2
                                ) ?>
                            </strong>

                        </div>

                        <div class="refund-details">

                            <div class="refund-detail">
                                <label>退款方式</label>
                                <p>
                                    <?= e(
                                        refundMethodText($refund['refund_method'])
                                    ) ?>
                                </p>
                            </div>

                            <div class="refund-detail">
                                <label>申請時間</label>
                                <p>
                                    <?= e($refund['requested_at'] ?: '尚無資料') ?>
                                </p>
                            </div>

                            <div class="refund-detail">
                                <label>退款原因</label>
                                <p>
                                    <?= e($refund['refund_reason'] ?: '未提供') ?>
                                </p>
                            </div>

                            <div class="refund-detail">
                                <label>退款完成時間</label>
                                <p>
                                    <?= e($refund['completed_at'] ?: '尚未完成') ?>
                                </p>
                            </div>

                        </div>

                    </div>

                <?php endforeach; ?>

            <?php else: ?>

                <div class="refund-empty">

                    <p>目前沒有退款申請紀錄。</p>

                    <p>
                        若您有退款需求，請聯絡 GUAMY 客服協助處理。
                    </p>

                </div>

            <?php endif; ?>

        </section>

    <?php endif; ?>

</main>

<footer class="footer">

    © 2026 GUAMY. ALL RIGHTS RESERVED.

</footer>

</body>
</html>
