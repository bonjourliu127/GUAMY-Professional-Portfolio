
<?php
require_once __DIR__ . '/backend/config/database.php';

// 安全輸出
function e($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

// 訂單狀態中文
$orderLabels = [
    'pending' => '待處理',
    'processing' => '處理中',
    'shipped' => '已出貨',
    'completed' => '已完成',
    'cancelled' => '已取消'
];

// 付款狀態中文
$paymentLabels = [
    'unpaid' => '未付款',
    'paid' => '已付款',
    'refunded' => '已退款'
];

// 物流狀態中文
$shipmentLabels = [
    'pending' => '待出貨',
    'shipped' => '已出貨',
    'in_transit' => '配送中',
    'delivered' => '已送達',
    'exception' => '配送異常',
    'returned' => '退回',
    'cancelled' => '已取消'
];

$order = null;
$items = [];
$shipment = null;
$shipmentLogs = [];
$error = '';
$searched = false;

// 顧客送出查詢
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $searched = true;

    $orderNumber = trim($_POST['order_number'] ?? '');
    $phone = trim($_POST['phone'] ?? '');

    if ($orderNumber === '' || $phone === '') {

        $error = '請輸入訂單編號及手機號碼。';

    } else {

        try {

            // 1. 驗證訂單編號及手機號碼
            $stmt = $pdo->prepare("
                SELECT *
                FROM orders
                WHERE order_number = ?
                  AND customer_phone = ?
                LIMIT 1
            ");

            $stmt->execute([
                $orderNumber,
                $phone
            ]);

            $order = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$order) {

                $error = '查無訂單，請確認訂單編號及手機號碼是否正確。';

            } else {

                $orderId = (int)$order['id'];

                // 2. 取得訂單商品明細
                $itemStmt = $pdo->prepare("
                    SELECT
                        product_name,
                        selected_size,
                        selected_color,
                        unit_price,
                        quantity,
                        subtotal
                    FROM order_items
                    WHERE order_id = ?
                    ORDER BY id ASC
                ");

                $itemStmt->execute([$orderId]);

                $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

                // 3. 取得物流資料
                $shipmentStmt = $pdo->prepare("
                    SELECT
                        carrier_name,
                        tracking_number,
                        tracking_url,
                        shipped_by,
                        shipment_status,
                        shipped_at,
                        delivered_at
                    FROM shipments
                    WHERE order_id = ?
                    ORDER BY id DESC
                    LIMIT 1
                ");

                $shipmentStmt->execute([$orderId]);

                $shipment = $shipmentStmt->fetch(PDO::FETCH_ASSOC);

                // 4. 取得物流歷程
                if ($shipment) {

                    $logStmt = $pdo->prepare("
                        SELECT
                            shipment_status,
                            status_note,
                            changed_by,
                            created_at
                        FROM shipment_logs
                        WHERE order_id = ?
                        ORDER BY created_at ASC, id ASC
                    ");

                    $logStmt->execute([$orderId]);

                    $shipmentLogs = $logStmt->fetchAll(PDO::FETCH_ASSOC);
                }

            }

        } catch (PDOException $exception) {

            error_log($exception->getMessage());

            $error = '目前無法查詢訂單，請稍後再試。';
        }
    }
}

// 狀態顯示
$orderStatusText = $order
    ? ($orderLabels[$order['order_status']] ?? $order['order_status'])
    : '';

$paymentStatusText = $order
    ? ($paymentLabels[$order['payment_status']] ?? $order['payment_status'])
    : '';

$shipmentStatusText = $shipment
    ? ($shipmentLabels[$shipment['shipment_status']] ?? $shipment['shipment_status'])
    : '尚未建立物流資料';

// 目前物流狀態提示與樣式
$shipmentStatusCode = $shipment['shipment_status'] ?? '';
$shipmentStatusClass = 'status-normal';
$shipmentStatusMessage = '訂單物流資料已建立，請留意後續配送進度。';

switch ($shipmentStatusCode) {
    case 'delivered':
        $shipmentStatusClass = 'status-success';
        $shipmentStatusMessage = '商品已送達，感謝您的訂購。';
        break;
    case 'exception':
        $shipmentStatusClass = 'status-warning';
        $shipmentStatusMessage = '配送過程發生異常，物流人員正在處理，請留意後續更新。';
        break;
    case 'returned':
        $shipmentStatusClass = 'status-danger';
        $shipmentStatusMessage = '此筆商品目前為退回狀態，如需協助請聯絡 GUAMY 客服。';
        break;
    case 'cancelled':
        $shipmentStatusClass = 'status-danger';
        $shipmentStatusMessage = '此筆物流已取消。';
        break;
    case 'pending':
        $shipmentStatusClass = 'status-normal';
        $shipmentStatusMessage = '訂單已建立物流資料，等待出貨。';
        break;
    case 'shipped':
        $shipmentStatusClass = 'status-normal';
        $shipmentStatusMessage = '商品已出貨，物流資訊將持續更新。';
        break;
    case 'in_transit':
        $shipmentStatusClass = 'status-normal';
        $shipmentStatusMessage = '商品配送中，請留意收件資訊。';
        break;
}

// 物流查詢網址安全檢查
$trackingUrl = '';

if (!empty($shipment['tracking_url'])) {

    $candidateUrl = $shipment['tracking_url'];

    $scheme = strtolower(
        parse_url($candidateUrl, PHP_URL_SCHEME) ?? ''
    );

    if (
        filter_var($candidateUrl, FILTER_VALIDATE_URL) &&
        in_array($scheme, ['http', 'https'], true)
    ) {
        $trackingUrl = $candidateUrl;
    }
}

// 配送方式中文
$shippingMethod = '';

if ($order) {

    $shippingMethod = $order['shipping_method'] ?? '';

    $shippingLabels = [
        'home' => '宅配',
        'store' => '超商取貨',
        'pickup' => '門市自取'
    ];

    $shippingMethod = $shippingLabels[$shippingMethod]
        ?? $shippingMethod;
}
?>
<!DOCTYPE html>
<html lang="zh-Hant">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>訂單查詢｜GUAMY 精品女裝</title>

    <style>
        :root {
            --brand-primary: #641C32;
            --brand-dark: #39101F;
            --brand-light: #8C4057;
            --brand-gold: #C4A46A;
            --bg-soft: #F8F5F0;
            --text-dark: #292329;
            --text-muted: #91847E;
            --border-color: #E9DED5;
            --white: #FFFFFF;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family:
                -apple-system,
                BlinkMacSystemFont,
                "Noto Sans TC",
                sans-serif;
            background: var(--bg-soft);
            color: var(--text-dark);
            line-height: 1.7;
        }

        a {
            color: var(--brand-primary);
        }

        .header {
            background: var(--brand-dark);
            color: white;
            padding: 20px 6%;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .logo {
            color: var(--brand-gold);
            font-family: Georgia, serif;
            font-size: 29px;
            letter-spacing: 4px;
            font-weight: bold;
            text-decoration: none;
        }

        .header a:last-child {
            color: white;
            text-decoration: none;
            font-size: 14px;
        }

        .container {
            width: min(1000px, 92%);
            margin: 55px auto;
        }

        .page-title {
            text-align: center;
            margin-bottom: 35px;
        }

        .page-title h1 {
            color: var(--brand-primary);
            font-family: Georgia, "Noto Serif TC", serif;
            font-size: 34px;
            margin-bottom: 8px;
        }

        .page-title p {
            color: var(--text-muted);
            margin: 0;
        }

        .panel {
            background: var(--white);
            border: 1px solid var(--border-color);
            padding: 32px;
            margin-bottom: 25px;
        }

        .panel h2 {
            color: var(--brand-primary);
            font-size: 21px;
            margin: 0 0 22px;
            padding-bottom: 14px;
            border-bottom: 1px solid var(--border-color);
        }

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
        }

        .form-group label {
            display: block;
            font-size: 14px;
            font-weight: bold;
            margin-bottom: 8px;
        }

        .form-group input {
            width: 100%;
            padding: 14px;
            border: 1px solid var(--border-color);
            border-radius: 4px;
            font-size: 15px;
            outline: none;
        }

        .form-group input:focus {
            border-color: var(--brand-primary);
        }

        .search-button {
            display: block;
            width: 100%;
            margin-top: 22px;
            padding: 15px;
            background: var(--brand-primary);
            color: white;
            border: none;
            border-radius: 4px;
            font-size: 16px;
            cursor: pointer;
        }

        .search-button:hover {
            background: var(--brand-dark);
        }

        .error {
            padding: 15px;
            background: #FFF0F0;
            border: 1px solid #E8BABA;
            color: #A32C36;
            margin-bottom: 20px;
        }

        .info-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 24px;
        }

        .info-item p {
            color: var(--text-muted);
            font-size: 14px;
            margin: 0 0 5px;
        }

        .info-item strong {
            color: var(--brand-primary);
            word-break: break-word;
        }

        .status {
            display: inline-block;
            padding: 5px 13px;
            background: #F5E9ED;
            color: var(--brand-primary);
            border-radius: 30px;
            font-size: 13px;
            font-weight: bold;
        }

        /* 目前物流狀態摘要 */
        .current-shipment {
            border: 1px solid var(--border-color);
            border-left: 5px solid var(--brand-primary);
            background: #FFFCFA;
            padding: 20px 22px;
            margin-bottom: 26px;
        }

        .current-shipment.status-success {
            border-left-color: #287A49;
            background: #F1F8F2;
        }

        .current-shipment.status-warning {
            border-left-color: #B7791F;
            background: #FFF8E8;
        }

        .current-shipment.status-danger {
            border-left-color: #B83232;
            background: #FFF1F1;
        }

        .current-shipment-label {
            color: var(--text-muted);
            font-size: 13px;
            font-weight: bold;
            margin-bottom: 5px;
        }

        .current-shipment-main {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }

        .current-shipment-main strong {
            color: var(--brand-primary);
            font-size: 23px;
        }

        .current-shipment.status-success .current-shipment-main strong {
            color: #287A49;
        }

        .current-shipment.status-warning .current-shipment-main strong {
            color: #946200;
        }

        .current-shipment.status-danger .current-shipment-main strong {
            color: #A52828;
        }

        .current-shipment-message {
            color: var(--text-muted);
            font-size: 14px;
            margin: 8px 0 0;
        }

        .timeline-item.is-latest {
            background: #FBF5F6;
            border: 1px solid #E8D4DA;
            border-radius: 5px;
            padding: 13px 15px 15px;
            margin: 0 0 18px -15px;
        }

        .timeline-item.is-latest::before {
            left: -22px;
            background: var(--brand-gold);
            outline-color: var(--brand-gold);
        }

        .latest-tag {
            display: inline-block;
            margin-left: 8px;
            padding: 2px 9px;
            border-radius: 20px;
            background: var(--brand-primary);
            color: white;
            font-size: 11px;
            font-weight: bold;
            vertical-align: middle;
        }

        .timeline-item.is-special strong {
            color: #A52828;
        }

        .table-wrap {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 600px;
        }

        th {
            background: var(--brand-dark);
            color: white;
            padding: 14px;
            text-align: left;
            font-size: 14px;
        }

        td {
            padding: 14px;
            border-bottom: 1px solid var(--border-color);
            font-size: 14px;
        }

        .price {
            color: var(--brand-primary);
            font-weight: bold;
        }

        .timeline {
            margin: 15px 0 10px 12px;
            padding-left: 28px;
            border-left: 2px solid var(--border-color);
        }

        .timeline-item {
            position: relative;
            padding-bottom: 25px;
        }

        .timeline-item::before {
            content: "";
            position: absolute;
            left: -37px;
            top: 5px;
            width: 14px;
            height: 14px;
            border-radius: 50%;
            background: var(--brand-primary);
            border: 3px solid white;
            outline: 1px solid var(--brand-primary);
        }

        .timeline-item strong {
            color: var(--brand-primary);
        }

        .timeline-item p {
            color: var(--text-muted);
            margin: 3px 0;
            font-size: 13px;
        }

        .tracking-link {
            display: inline-block;
            margin-top: 12px;
            font-weight: bold;
        }

        .total-area {
            max-width: 420px;
            margin-left: auto;
            margin-top: 20px;
        }

        .total-row {
            display: flex;
            justify-content: space-between;
            padding: 9px 0;
            border-bottom: 1px solid var(--border-color);
        }

        .total-final {
            color: var(--brand-primary);
            font-size: 22px;
            font-weight: bold;
            border-bottom: 2px solid var(--brand-gold);
        }

        .footer {
            background: var(--brand-dark);
            color: #D8C9C3;
            text-align: center;
            padding: 28px 15px;
            font-size: 13px;
        }

        @media (max-width: 650px) {

            .header {
                padding: 16px 5%;
            }

            .logo {
                font-size: 23px;
            }

            .container {
                margin: 30px auto;
            }

            .page-title h1 {
                font-size: 27px;
            }

            .panel {
                padding: 20px;
            }

            .form-grid,
            .info-grid {
                grid-template-columns: 1fr;
                gap: 16px;
            }
        }
    </style>
</head>

<body>

<header class="header">

    <a href="index.html" class="logo">GUAMY.</a>

    <a href="index.html">返回商城首頁</a>

</header>

<main class="container">

    <div class="page-title">

        <h1>ORDER TRACKING</h1>

        <p>訂單查詢｜掌握您的訂單與物流進度</p>

    </div>

    <!-- 訂單查詢表單 -->
    <section class="panel">

        <h2>查詢您的訂單</h2>

        <?php if ($error): ?>

            <div class="error">
                <?= e($error) ?>
            </div>

        <?php endif; ?>

        <form method="POST" action="order-track.php">

            <div class="form-grid">

                <div class="form-group">

                    <label for="order_number">
                        訂單編號
                    </label>

                    <input
                        type="text"
                        id="order_number"
                        name="order_number"
                        placeholder="例如：GU202612010001"
                        value="<?= e($_POST['order_number'] ?? '') ?>"
                        required
                    >

                </div>

                <div class="form-group">

                    <label for="phone">
                        下單手機號碼
                    </label>

                    <input
                        type="tel"
                        id="phone"
                        name="phone"
                        placeholder="請輸入下單時使用的手機號碼"
                        autocomplete="tel"
                        required
                    >

                </div>

            </div>

            <button type="submit" class="search-button">
                查詢訂單
            </button>

        </form>

    </section>

    <?php if ($order): ?>

        <!-- 訂單資訊 -->
        <section class="panel">

            <h2>訂單資訊</h2>

            <div class="info-grid">

                <div class="info-item">
                    <p>訂單編號</p>
                    <strong><?= e($order['order_number']) ?></strong>
                </div>

                <div class="info-item">
                    <p>建立時間</p>
                    <strong><?= e($order['created_at']) ?></strong>
                </div>

                <div class="info-item">
                    <p>顧客姓名</p>
                    <strong><?= e($order['customer_name']) ?></strong>
                </div>

                <div class="info-item">
                    <p>訂單狀態</p>
                    <span class="status"><?= e($orderStatusText) ?></span>
                </div>

                <div class="info-item">
                    <p>付款狀態</p>
                    <span class="status"><?= e($paymentStatusText) ?></span>
                </div>

                <div class="info-item">
                    <p>配送方式</p>
                    <strong><?= e($shippingMethod ?: '未設定') ?></strong>
                </div>

                <div class="info-item">
                    <p>收件地址</p>
                    <strong><?= e($order['shipping_address']) ?></strong>
                </div>

            </div>

        </section>

        <!-- 商品明細 -->
        <section class="panel">

            <h2>商品明細</h2>

            <?php if (!empty($items)): ?>

                <div class="table-wrap">

                    <table>

                        <thead>
                            <tr>
                                <th>商品名稱</th>
                                <th>尺寸</th>
                                <th>顏色</th>
                                <th>單價</th>
                                <th>數量</th>
                                <th>小計</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php foreach ($items as $item): ?>

                                <tr>

                                    <td><?= e($item['product_name']) ?></td>

                                    <td><?= e($item['selected_size'] ?: '無') ?></td>

                                    <td><?= e($item['selected_color'] ?: '無') ?></td>

                                    <td class="price">
                                        NT$ <?= number_format((float)$item['unit_price']) ?>
                                    </td>

                                    <td><?= (int)$item['quantity'] ?></td>

                                    <td class="price">
                                        NT$ <?= number_format((float)$item['subtotal']) ?>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            <?php else: ?>

                <p>目前沒有商品明細。</p>

            <?php endif; ?>

            <div class="total-area">

                <div class="total-row">
                    <span>運費</span>
                    <strong>
                        NT$ <?= number_format((float)$order['shipping_fee']) ?>
                    </strong>
                </div>

                <div class="total-row total-final">
                    <span>訂單總金額</span>
                    <strong>
                        NT$ <?= number_format((float)$order['total_amount']) ?>
                    </strong>
                </div>

            </div>

        </section>

        <!-- 物流資訊 -->
        <section class="panel">

            <h2>物流資訊</h2>

            <?php if ($shipment): ?>

                <div class="current-shipment <?= e($shipmentStatusClass) ?>">
                    <div class="current-shipment-label">目前最新物流狀態</div>
                    <div class="current-shipment-main">
                        <strong><?= e($shipmentStatusText) ?></strong>
                        <span class="status"><?= e($shipmentStatusText) ?></span>
                    </div>
                    <p class="current-shipment-message">
                        <?= e($shipmentStatusMessage) ?>
                    </p>
                </div>

                <div class="info-grid">

                    <div class="info-item">
                        <p>物流公司</p>
                        <strong><?= e($shipment['carrier_name']) ?></strong>
                    </div>

                    <div class="info-item">
                        <p>物流狀態</p>
                        <span class="status">
                            <?= e($shipmentStatusText) ?>
                        </span>
                    </div>

                    <div class="info-item">
                        <p>物流追蹤單號</p>
                        <strong>
                            <?= e($shipment['tracking_number'] ?: '尚未設定') ?>
                        </strong>
                    </div>

                    <div class="info-item">
                        <p>出貨人員</p>
                        <strong><?= e($shipment['shipped_by']) ?></strong>
                    </div>

                    <div class="info-item">
                        <p>出貨時間</p>
                        <strong>
                            <?= e($shipment['shipped_at'] ?: '尚未出貨') ?>
                        </strong>
                    </div>

                    <div class="info-item">
                        <p>送達時間</p>
                        <strong>
                            <?= e($shipment['delivered_at'] ?: '尚未送達') ?>
                        </strong>
                    </div>

                </div>

                <?php if ($trackingUrl): ?>

                    <a
                        href="<?= e($trackingUrl) ?>"
                        class="tracking-link"
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        前往物流查詢 →
                    </a>

                <?php endif; ?>

                <h2 style="margin-top:35px;">
                    物流狀態歷程
                </h2>

                <?php if (!empty($shipmentLogs)): ?>

                    <div class="timeline">

                        <?php foreach ($shipmentLogs as $logIndex => $log): ?>

                            <?php
                            $historyStatus = $log['shipment_status'] ?? '';

                            $historyText = $shipmentLabels[$historyStatus]
                                ?? $historyStatus;

                            $isLatestLog = ($logIndex === count($shipmentLogs) - 1);
                            $isSpecialLog = in_array(
                                $historyStatus,
                                ['exception', 'returned', 'cancelled'],
                                true
                            );
                            ?>

                            <div class="timeline-item<?= $isLatestLog ? ' is-latest' : '' ?><?= $isSpecialLog ? ' is-special' : '' ?>">

                                <strong><?= e($historyText) ?></strong>
                                <?php if ($isLatestLog): ?>
                                    <span class="latest-tag">最新狀態</span>
                                <?php endif; ?>

                                <p>
                                    <?= e($log['status_note'] ?: '物流狀態更新') ?>
                                </p>

                                <p>
                                    操作人員：<?= e($log['changed_by']) ?>
                                </p>

                                <p>
                                    更新時間：<?= e($log['created_at']) ?>
                                </p>

                            </div>

                        <?php endforeach; ?>

                    </div>

                <?php else: ?>

                    <p>目前尚無物流更新紀錄。</p>

                <?php endif; ?>

            <?php else: ?>

                <p>訂單目前尚未建立物流資料，請稍後再查詢。</p>

            <?php endif; ?>

        </section>

    <?php endif; ?>

</main>

<footer class="footer">

    © 2026 GUAMY. ALL RIGHTS RESERVED.

    <br>

    精品女裝｜優雅品味｜專屬您的時尚

</footer>

</body>
</html>
