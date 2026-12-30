
<?php

require_once __DIR__ . '/../backend/lib/session.php';
startGuamySession();

// 1. 會員登入驗證
if (empty($_SESSION['customer_id'])) {
    header('Location: login.php');
    exit;
}

// 2. 載入資料庫
require_once __DIR__ . '/../backend/config/database.php';

// 3. HTML 安全輸出
function e($value): string {
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

// 訂單列表顯示的中文名稱
function orderListLabel($value, array $labels): string {
    $value = trim((string)$value);
    return $value === '' ? '未指定' : ($labels[strtolower($value)] ?? $value);
}

$orderStatusLabels = [
    'pending' => '待處理',
    'processing' => '處理中',
    'shipped' => '已出貨',
    'completed' => '已完成',
    'cancelled' => '已取消',
];
$paymentStatusLabels = [
    'unpaid' => '尚未付款',
    'paid' => '已付款',
    'partially_refunded' => '部分退款',
    'refunded' => '已退款',
];
$paymentMethodLabels = ['cod' => '貨到付款'];
$shippingMethodLabels = ['home' => '宅配', 'store' => '門市自取'];

$orders = [];
$orderItems = [];
$error = null;

$customerId = (int)$_SESSION['customer_id'];

// 4. 查詢目前會員的訂單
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
            total_amount,
            shipping_fee,
            order_status,
            payment_status,
            payment_method,
            created_at
        FROM orders
        WHERE customer_id = :customer_id
        ORDER BY created_at DESC, id DESC
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':customer_id' => $customerId
    ]);

    $orders = $stmt->fetchAll();

    // 5. 查詢每張訂單的商品明細
    if (!empty($orders)) {

        $itemSql = "
            SELECT
                id,
                order_id,
                product_id,
                product_name,
                selected_size,
                selected_color,
                unit_price,
                quantity,
                subtotal
            FROM order_items
            WHERE order_id = :order_id
            ORDER BY id ASC
        ";

        $itemStmt = $pdo->prepare($itemSql);

        foreach ($orders as $order) {

            $itemStmt->execute([
                ':order_id' => (int)$order['id']
            ]);

            $orderItems[(int)$order['id']] =
                $itemStmt->fetchAll();
        }
    }

} catch (PDOException $e) {

    error_log($e->getMessage());

    $error = '訂單資料讀取失敗，請稍後再試。';
}

?>

<!DOCTYPE html>
<html lang="zh-Hant">

<head>

<meta charset="UTF-8">

<meta name="viewport"
content="width=device-width, initial-scale=1.0">

<title>我的訂單 | GUAMY</title>

<style>

:root {
    --brand-primary: #641C32;
    --brand-dark: #39101F;
    --brand-light: #8C4057;
    --brand-gold: #C4A46A;
    --bg-soft: #F8F5F0;
    --text-dark: #292326;
    --text-muted: #8A7D78;
    --border: #E8DDD4;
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
    min-height: 100vh;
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
    max-width: 1100px;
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
    font-size: 36px;
    margin-bottom: 12px;
}

.subtitle {
    color: var(--text-muted);
    font-size: 14px;
    margin-bottom: 35px;
}

/* NAVIGATION */

.back-link {
    display: inline-block;
    color: var(--brand-primary);
    font-size: 13px;
    margin-bottom: 25px;
}

.back-link:hover {
    text-decoration: underline;
}

/* ORDER CARD */

.order-card {
    background: #fff;
    border: 1px solid var(--border);
    margin-bottom: 25px;
    box-shadow: 0 8px 25px rgba(57,16,31,0.03);
}

.order-header {
    padding: 23px 28px;
    border-bottom: 1px solid var(--border);

    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
}

.order-number {
    color: var(--brand-primary);
    font-weight: bold;
    font-size: 16px;
}

.order-date {
    font-size: 12px;
    color: var(--text-muted);
    margin-top: 8px;
}

.status {
    display: inline-block;
    padding: 7px 13px;
    background: #F8F0E5;
    color: var(--brand-primary);
    font-size: 12px;
    border: 1px solid var(--border);
}

/* ITEMS */

.items {
    padding: 25px 28px;
}

.item {
    display: flex;
    justify-content: space-between;
    gap: 20px;
    padding: 15px 0;
    border-bottom: 1px solid var(--border);
}

.item:last-child {
    border-bottom: none;
}

.item-name {
    color: var(--text-dark);
    font-size: 14px;
    font-weight: 600;
    margin-bottom: 8px;
}

.item-detail {
    color: var(--text-muted);
    font-size: 12px;
    line-height: 1.9;
}

.item-price {
    color: var(--brand-primary);
    font-size: 14px;
    font-weight: bold;
    white-space: nowrap;
}

/* SUMMARY */

.order-summary {
    background: #FFFEFC;
    border-top: 1px solid var(--border);
    padding: 22px 28px;
}

.summary-row {
    display: flex;
    justify-content: space-between;
    margin-bottom: 12px;
    font-size: 13px;
}

.summary-row span:first-child {
    color: var(--text-muted);
}

.total-row {
    border-top: 1px solid var(--border);
    padding-top: 17px;
    margin-top: 15px;
    font-size: 16px;
    font-weight: bold;
    color: var(--brand-primary);
}

/* EMPTY */

.empty {
    background: #fff;
    border: 1px solid var(--border);
    padding: 65px 20px;
    text-align: center;
}

.empty h2 {
    font-family: Georgia, serif;
    color: var(--brand-primary);
    font-size: 25px;
    margin-bottom: 15px;
}

.empty p {
    color: var(--text-muted);
    font-size: 13px;
    margin-bottom: 25px;
}

.shop-btn {
    display: inline-block;
    padding: 14px 35px;
    background: var(--brand-primary);
    color: white;
    font-size: 12px;
    letter-spacing: 2px;
}

.shop-btn:hover {
    background: var(--brand-dark);
}

/* ERROR */

.error {
    padding: 20px;
    background: #FFF1F0;
    border: 1px solid #E9B9B5;
    color: #A12D2D;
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

    h1 {
        font-size: 29px;
    }

    .order-header {
        padding: 20px;
    }

    .items {
        padding: 20px;
    }

    .order-summary {
        padding: 20px;
    }

    .item {
        gap: 10px;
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

    <h1>我的訂單</h1>

    <p class="subtitle">
        查看您的 GUAMY 購物紀錄及訂單明細。
    </p>

    <a href="member.php" class="back-link">
        ← 返回會員中心
    </a>

    <?php if ($error): ?>

        <div class="error">
            <?= e($error) ?>
        </div>

    <?php elseif (empty($orders)): ?>

        <!-- 沒有訂單 -->

        <section class="empty">

            <h2>尚無購物訂單</h2>

            <p>
                您目前還沒有已連結至此會員帳號的訂單。
                開始探索 GUAMY 精選女裝吧！
            </p>

            <a href="../index.html" class="shop-btn">
                EXPLORE GUAMY
            </a>

        </section>

    <?php else: ?>

        <!-- 訂單列表 -->

        <?php foreach ($orders as $order): ?>

            <section class="order-card">

                <!-- 訂單標題 -->

                <div class="order-header">

                    <div>

                        <div class="order-number">
    訂單編號：

    <a
        href="order-detail.php?id=<?= (int)$order['id'] ?>"
        style="color:#641C32;text-decoration:underline;"
    >
        <?= e($order['order_number']) ?>
    </a>
</div>

                        <div class="order-date">
                            訂購日期：
                            <?= e($order['created_at']) ?>
                        </div>

                    </div>

                    <div class="status">
                        <?= e(orderListLabel($order['order_status'], $orderStatusLabels)) ?>
                    </div>

                </div>

                <!-- 商品明細 -->

                <div class="items">

                    <?php
                    $items = $orderItems[(int)$order['id']] ?? [];
                    ?>

                    <?php if (empty($items)): ?>

                        <p class="item-detail">
                            此訂單目前沒有商品明細。
                        </p>

                    <?php else: ?>

                        <?php foreach ($items as $item): ?>

                            <div class="item">

                                <div>

                                    <div class="item-name">
                                        <?= e($item['product_name']) ?>
                                    </div>

                                    <div class="item-detail">

                                        尺寸：
                                        <?= e($item['selected_size'] ?: '未指定') ?>

                                        <br>

                                        顏色：
                                        <?= e($item['selected_color'] ?: '未指定') ?>

                                        <br>

                                        單價：
                                        NT$<?= number_format((float)$item['unit_price']) ?>

                                        × 數量：
                                        <?= (int)$item['quantity'] ?>

                                    </div>

                                </div>

                                <div class="item-price">

                                    NT$<?= number_format((float)$item['subtotal']) ?>

                                </div>

                            </div>

                        <?php endforeach; ?>

                    <?php endif; ?>

                </div>

                <!-- 訂單金額 -->

                <div class="order-summary">

                    <div class="summary-row">

                        <span>付款狀態</span>

                        <span>
                            <?= e(orderListLabel($order['payment_status'], $paymentStatusLabels)) ?>
                        </span>

                    </div>

                    <div class="summary-row">

                        <span>付款方式</span>

                        <span>
                            <?= e(orderListLabel($order['payment_method'], $paymentMethodLabels)) ?>
                        </span>

                    </div>

                    <div class="summary-row">

                        <span>配送方式</span>

                        <span>
                            <?= e(orderListLabel($order['shipping_method'], $shippingMethodLabels)) ?>
                        </span>

                    </div>

                    <div class="summary-row">

                        <span>運費</span>

                        <span>
                            NT$<?= number_format((float)$order['shipping_fee']) ?>
                        </span>

                    </div>

                    <div class="summary-row total-row">

                        <span>訂單總金額</span>

                        <span>
                            NT$<?= number_format((float)$order['total_amount']) ?>
                        </span>

                    </div>

                </div>

            </section>

        <?php endforeach; ?>

    <?php endif; ?>

</main>

<footer class="footer">

    © 2026 GUAMY. ALL RIGHTS RESERVED.

</footer>

</body>
</html>
