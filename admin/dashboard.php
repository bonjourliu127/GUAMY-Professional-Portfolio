
<?php


// 1. 管理員登入驗證
require_once __DIR__ . '/auth_check.php';

// 2. 連接 GUAMY 資料庫
require_once __DIR__ . '/../backend/config/database.php';
require_once __DIR__ . '/../backend/lib/operations.php';

// 3. 安全輸出
function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$error = '';
$stats = [];
$recentOrders = [];
$shippedOrders = [];

try {

    // 訂單總數
    $stats['total_orders'] = (int)$pdo
        ->query("SELECT COUNT(*) FROM orders")
        ->fetchColumn();

    // 淨收款只計入已付款訂單，並扣除已完成退款；未收的貨到付款不列入營收。
    $stats['paid_revenue'] = (float)$pdo
        ->query("
            SELECT COALESCE(SUM(
                CASE
                    WHEN o.payment_status IN ('paid', 'partially_refunded', 'refunded')
                    THEN o.total_amount - COALESCE(r.refunded_total, 0)
                    ELSE 0
                END
            ), 0)
            FROM orders o
            LEFT JOIN (
                SELECT order_id, SUM(refund_amount) AS refunded_total
                FROM refund_records
                GROUP BY order_id
            ) r ON r.order_id = o.id
            WHERE o.order_status <> 'cancelled'
        ")
        ->fetchColumn();

    // 訂單金額統計不包含已取消訂單，與淨收款分開呈現。
    $stats['total_revenue'] = (float)$pdo
        ->query("SELECT COALESCE(SUM(total_amount), 0) FROM orders WHERE order_status <> 'cancelled'")
        ->fetchColumn();

    // 待處理訂單
    $stats['pending_orders'] = (int)$pdo
        ->query("
            SELECT COUNT(*)
            FROM orders
            WHERE order_status = 'pending'
        ")
        ->fetchColumn();

    // 商品總數
    $stats['total_products'] = (int)$pdo
        ->query("SELECT COUNT(*) FROM products WHERE status <> 'deleted'")
        ->fetchColumn();

    // 低庫存商品（庫存小於等於 5）
    $stats['low_stock'] = (int)$pdo
        ->query("
            SELECT
                (SELECT COUNT(*) FROM products p
                 WHERE p.status = 'active' AND p.stock <= 5
                   AND NOT EXISTS (SELECT 1 FROM product_variants v WHERE v.product_id = p.id AND v.status = 'active'))
                +
                (SELECT COUNT(*) FROM product_variants v
                 INNER JOIN products p ON p.id = v.product_id
                 WHERE v.status = 'active' AND p.status = 'active' AND v.stock <= 5)
        ")
        ->fetchColumn();

    // 最近 5 筆訂單
    $sql = "
        SELECT
            order_number,
            customer_name,
            total_amount,
            order_status,
            payment_status,
            created_at
        FROM orders
        ORDER BY created_at DESC
        LIMIT 20
    ";

    $recentOrders = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    // 已出貨訂單
 
$shippedSql = "
    SELECT
        id,
        order_number,
        customer_name,
        total_amount,
        order_status,
        payment_status,
        created_at
    FROM orders
    WHERE order_status = 'shipped'
    ORDER BY created_at DESC
    LIMIT 20
";


$shippedOrders = $pdo->query($shippedSql)->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $exception) {
    error_log($exception->getMessage());
    $error = '資料讀取失敗，請確認資料庫欄位設定。';
}

// 狀態中文顯示
$statusLabels = [
    'pending' => '待處理',
    'processing' => '處理中',
    'shipped' => '已出貨',
    'completed' => '已完成',
    'cancelled' => '已取消',
    'paid' => '已付款',
    'unpaid' => '未付款',
    'refunded' => '已退款'
];

function statusText($status, $labels) {
    return $labels[$status] ?? $status;
}
?>

<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>GUAMY | 管理儀表板</title>

<style>
:root {
    --wine: #641C32;
    --wine-dark: #39101F;
    --wine-light: #8C4057;
    --gold: #C4A46A;
    --cream: #F8F5F0;
    --white: #FFFFFF;
    --text: #292329;
    --muted: #8B817D;
    --border: #E9DED5;
}

* {
    box-sizing: border-box;
    margin: 0;
    padding: 0;
}

body {
    font-family: -apple-system, BlinkMacSystemFont,
        "Noto Sans TC", sans-serif;
    background: var(--cream);
    color: var(--text);
}

/* 頂部導覽 */
.header {
    background: var(--wine-dark);
    color: white;
    padding: 22px 5%;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.logo {
    color: var(--gold);
    font-family: Georgia, serif;
    font-size: 30px;
    letter-spacing: 4px;
}

.header-right {
    display: flex;
    align-items: center;
    gap: 25px;
}

.header-right a {
    color: white;
    text-decoration: none;
    font-size: 14px;
}

/* 主內容 */
.container {
    max-width: 1450px;
    margin: auto;
    padding: 45px 30px;
}

.page-title {
    color: var(--wine);
    font-family: Georgia, "Noto Serif TC", serif;
    font-size: 34px;
    margin-bottom: 10px;
}

.subtitle {
    color: var(--muted);
    margin-bottom: 35px;
}

/* 統計卡片 */
.stats-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 22px;
    margin-bottom: 35px;
}

.stat-card {
    background: var(--white);
    border: 1px solid var(--border);
    padding: 28px;
    min-height: 145px;
}

.stat-label {
    color: var(--muted);
    font-size: 15px;
    margin-bottom: 17px;
}

.stat-value {
    color: var(--wine);
    font-size: 30px;
    font-weight: 700;
}

.stat-note {
    margin-top: 10px;
    font-size: 12px;
    color: var(--muted);
}

/* 區塊 */
.panel {
    background: var(--white);
    border: 1px solid var(--border);
    padding: 28px;
    margin-bottom: 30px;
}

.panel-title {
    color: var(--wine);
    font-size: 23px;
    margin-bottom: 25px;
}

/* 快速功能 */
.quick-links {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 18px;
}

.quick-link {
    display: block;
    padding: 22px;
    border: 1px solid var(--border);
    color: var(--wine);
    text-decoration: none;
    transition: .2s;
}

.quick-link:hover {
    background: var(--cream);
    border-color: var(--gold);
}

.quick-link strong {
    display: block;
    margin-bottom: 8px;
    font-size: 17px;
}

.quick-link span {
    color: var(--muted);
    font-size: 13px;
}

/* 訂單表格 */
.table-wrap {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 750px;
}

th {
    background: var(--wine-dark);
    color: white;
    padding: 15px;
    text-align: left;
    font-size: 14px;
}

td {
    padding: 17px 15px;
    border-bottom: 1px solid var(--border);
    font-size: 14px;
}

.order-number {
    color: var(--wine);
    font-weight: 700;
}

.price {
    color: var(--wine);
    font-weight: 700;
}

.footer {
    text-align: center;
    color: var(--muted);
    font-size: 12px;
    padding: 30px;
}

.error {
    background: #FCE8E6;
    color: #A12622;
    padding: 18px;
    margin-bottom: 25px;
}

/* 手機版 */
@media (max-width: 768px) {
    .stats-grid {
        grid-template-columns: repeat(2, 1fr);
    }

    .quick-links {
        grid-template-columns: 1fr;
    }

    .container {
        padding: 30px 16px;
    }

    .header {
        padding: 18px;
    }

    .header-right {
        gap: 10px;
    }

    .page-title {
        font-size: 28px;
    }
}

@media (max-width: 480px) {
    .stats-grid {
        grid-template-columns: 1fr;
    }

    .logo {
        font-size: 23px;
    }
}
</style>
</head>

<body>

<header class="header">
    <div class="logo">GUAMY.</div>

    <div class="header-right">
        <span>ADMIN DASHBOARD</span>
        <a href="variants.php">規格 SKU</a>
        <a href="inventory.php">庫存管理</a>
        <a href="activity.php">操作紀錄</a>
        <?php if (($_SESSION['admin_role'] ?? '') === 'owner'): ?><a href="users.php">管理員帳號</a><?php endif; ?>
        <a href="logout.php">管理員登出</a>
    </div>
</header>

<main class="container">

    <h1 class="page-title">管理儀表板</h1>

    <p class="subtitle">
        GUAMY 精品女裝｜營運數據總覽
    </p>

    <?php if ($error): ?>
        <div class="error">
            <?= e($error) ?>
        </div>
    <?php endif; ?>

    <?php if (!$error): ?>

    <!-- 統計卡片 -->
    <section class="stats-grid">

        <div class="stat-card">
            <p class="stat-label">有效訂單金額</p>
            <div class="stat-value">
                NT$ <?= number_format($stats['total_revenue']) ?>
            </div>
            <p class="stat-note">排除已取消訂單；包含尚未收款訂單</p>
        </div>

        <div class="stat-card">
            <p class="stat-label">淨收款</p>
            <div class="stat-value">
                NT$ <?= number_format($stats['paid_revenue']) ?>
            </div>
            <p class="stat-note">已付款訂單扣除已完成退款</p>
        </div>

        <div class="stat-card">
            <p class="stat-label">總訂單數量</p>
            <div class="stat-value">
                <?= number_format($stats['total_orders']) ?>
            </div>
            <p class="stat-note">目前全部訂單</p>
        </div>

        <div class="stat-card">
            <p class="stat-label">待處理訂單</p>
            <div class="stat-value">
                <?= number_format($stats['pending_orders']) ?>
            </div>
            <p class="stat-note">需要後續處理的訂單</p>
        </div>

        <div class="stat-card">
            <p class="stat-label">商品總數</p>
            <div class="stat-value">
                <?= number_format($stats['total_products']) ?>
            </div>
            <p class="stat-note">全部商品資料</p>
        </div>

        <div class="stat-card">
            <p class="stat-label">低庫存商品</p>
            <div class="stat-value">
                <?= number_format($stats['low_stock']) ?>
            </div>
            <p class="stat-note">有效商品且庫存不超過 5 件</p>
        </div>

    </section>

    <!-- 快速功能 -->
    <section class="panel">

        <h2 class="panel-title">快速管理</h2>

        <div class="quick-links">

            <a class="quick-link" href="orders.php">
                <strong>訂單管理 →</strong>
                <span>查看訂單及更新訂單狀態</span>
            </a>

            <a class="quick-link" href="products.php">
                <strong>商品管理 →</strong>
                <span>管理商品價格、庫存及上下架</span>
            </a>

            <a class="quick-link" href="logout.php">
                <strong>安全登出 →</strong>
                <span>結束管理員登入工作階段</span>
            </a>

        </div>

    </section>

    <!-- 最近訂單 -->
    <section class="panel">

        <h2 class="panel-title">近期訂單</h2>

        <div class="table-wrap">

            <table>
                <thead>
                    <tr>
                        <th>訂單編號</th>
                        <th>顧客姓名</th>
                        <th>訂單金額</th>
                        <th>訂單狀態</th>
                        <th>付款狀態</th>
                        <th>建立時間</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (empty($recentOrders)): ?>

                    <tr>
                        <td colspan="6">目前沒有訂單資料</td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($recentOrders as $order): ?>

                    <tr>
                        <td class="order-number">
                            <?= e($order['order_number']) ?>
                        </td>

                        <td>
                            <?= e($order['customer_name']) ?>
                        </td>

                        <td class="price">
                            NT$ <?= number_format((float)$order['total_amount']) ?>
                        </td>

                        <td>
                            <?= e(statusText($order['order_status'], $statusLabels)) ?>
                        </td>

                        <td>
                            <?= e(statusText($order['payment_status'], $statusLabels)) ?>
                        </td>

                        <td>
                            <?= e($order['created_at']) ?>
                        </td>
                    </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>
            </table>

        </div>

    </section>
<!-- 已出貨訂單 -->
<section class="panel">

    <h2 class="panel-title">已出貨訂單</h2>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>訂單編號</th>
                    <th>顧客姓名</th>
                    <th>訂單金額</th>
                    <th>訂單狀態</th>
                    <th>付款狀態</th>
                    <th>建立時間</th>
                </tr>
            </thead>

            <tbody>
                <?php if (empty($shippedOrders)): ?>

                    <tr>
                        <td colspan="6">目前沒有已出貨訂單</td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($shippedOrders as $order): ?>

    <tr>
        <td class="order-number">
    <a href="order-detail.php?id=<?= (int)$order['id'] ?>"
       style="color: #641C32; font-weight: 700; text-decoration: none;">
        <?= e($order['order_number']) ?>
    </a>
</td>

                            <td>
                                <?= e($order['customer_name']) ?>
                            </td>

                            <td class="price">
                                NT$ <?= number_format((float)$order['total_amount']) ?>
                            </td>

                            <td>
                                <?= e(statusText($order['order_status'], $statusLabels)) ?>
                            </td>

                            <td>
                                <?= e(statusText($order['payment_status'], $statusLabels)) ?>
                            </td>

                            <td>
                                <?= e($order['created_at']) ?>
                            </td>
                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>
            </tbody>
        </table>
    </div>

</section>
    <?php endif; ?>

</main>

<footer class="footer">
    © 2026 GUAMY. ADMIN MANAGEMENT SYSTEM.
</footer>

</body>
</html>
