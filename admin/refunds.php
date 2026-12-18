

<?php

require_once __DIR__ . '/auth_check.php';

require_once __DIR__ . '/../backend/config/database.php';
require_once __DIR__ . '/../backend/lib/operations.php';

if (session_status() !== PHP_SESSION_ACTIVE) {

    session_start();

}

function e($value): string

{

    return htmlspecialchars(

        (string)($value ?? ''),

        ENT_QUOTES,

        'UTF-8'

    );

}

function money(float $value): string

{

    return number_format($value, 2);

}

$error = '';

$success = '';

if (empty($_SESSION['csrf_token'])) {

    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

}

$csrfToken = $_SESSION['csrf_token'];

$adminId = (string)($_SESSION['admin_id'] ?? 'unknown');

$statusNames = [

    'pending' => '待處理',

    'processing' => '處理中',

    'completed' => '已完成',

    'rejected' => '已拒絕'

];

$methodNames = [

    'bank_transfer' => '銀行轉帳',

    'original_payment' => '原付款方式',

    'cash' => '現金退款',

    'other' => '其他'

];

$allowedMethods = array_keys($methodNames);

/*

|--------------------------------------------------------------------------

| POST 操作

|--------------------------------------------------------------------------

*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (

        !isset($_POST['csrf_token']) ||

        !hash_equals($csrfToken, (string)$_POST['csrf_token'])

    ) {

        http_response_code(403);

        exit('安全驗證失敗，請重新整理頁面。');

    }

    $action = (string)($_POST['action'] ?? '');

    try {

        /*

        |--------------------------------------------------------------------------

        | 1. 建立退款申請

        |--------------------------------------------------------------------------

        */

        if ($action === 'create') {

            $orderId = (int)($_POST['order_id'] ?? 0);

            $amountRaw = trim(

                (string)($_POST['refund_amount'] ?? '')

            );

            $amount = is_numeric($amountRaw)

                ? (float)$amountRaw

                : 0;

            $reason = trim(

                (string)($_POST['refund_reason'] ?? '')

            );

            $method = trim(

                (string)($_POST['refund_method'] ?? '')

            );

            if (

                $orderId <= 0 ||

                $amountRaw === '' ||

                !is_numeric($amountRaw) ||

                !is_finite($amount) ||

                $amount <= 0 ||

                $reason === '' ||

                mb_strlen($reason) > 255 ||

                !in_array($method, $allowedMethods, true)

            ) {

                throw new Exception('退款申請資料不正確。');

            }

            $pdo->beginTransaction();

            // 鎖定訂單

            $orderStmt = $pdo->prepare("

                SELECT

                    id,

                    order_number,

                    total_amount,

                    payment_status

                FROM orders

                WHERE id = ?

                FOR UPDATE

            ");

            $orderStmt->execute([$orderId]);

            $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

            if (!$order) {

                throw new Exception('找不到指定訂單。');

            }

            if (!in_array(

                $order['payment_status'],

                ['paid', 'partially_refunded'],

                true

            )) {

                throw new Exception(

                    '只有已付款或部分退款的訂單可以申請退款。'

                );

            }

            // 已完成退款金額

            $completedStmt = $pdo->prepare("

                SELECT COALESCE(SUM(refund_amount), 0)

                FROM refund_records

                WHERE order_id = ?

            ");

            $completedStmt->execute([$orderId]);

            $completedAmount = (float)$completedStmt->fetchColumn();

            // 待處理及處理中的申請金額

            $reservedStmt = $pdo->prepare("

                SELECT COALESCE(SUM(refund_amount), 0)

                FROM refunds

                WHERE order_id = ?

                AND refund_status IN ('pending', 'processing')

            ");

            $reservedStmt->execute([$orderId]);

            $reservedAmount = (float)$reservedStmt->fetchColumn();

            $remaining = round(

                (float)$order['total_amount']

                - $completedAmount

                - $reservedAmount,

                2

            );

            if ($remaining <= 0 || $amount > $remaining) {

                throw new Exception(

                    '退款金額超過可退款餘額，目前最多可退款 NT$ '

                    . money(max(0, $remaining))

                );

            }

            $refundNumber = 'RF'

                . date('YmdHis')

                . strtoupper(bin2hex(random_bytes(3)));

            // 建立退款申請

            $insertStmt = $pdo->prepare("

                INSERT INTO refunds (

                    order_id,

                    refund_number,

                    refund_amount,

                    refund_reason,

                    refund_method,

                    refund_status

                ) VALUES (?, ?, ?, ?, ?, 'pending')

            ");

            $insertStmt->execute([

                $orderId,

                $refundNumber,

                $amount,

                $reason,

                $method

            ]);

            $pdo->commit();

            $success = '退款申請建立成功！退款編號：'

                . $refundNumber;

        }

        /*

        |--------------------------------------------------------------------------

        | 2. 更新退款狀態

        |--------------------------------------------------------------------------

        */

        elseif (in_array($action, ['update', 'inventory_return'], true)) {

            $refundId = (int)($_POST['refund_id'] ?? 0);

            // inventory_return 是退款完成後的第二階段操作，不會再次建立退款紀錄。
            $isInventoryReturnAction = ($action === 'inventory_return');
            $newStatus = $isInventoryReturnAction
                ? 'completed'
                : (string)($_POST['refund_status'] ?? '');

            $notes = trim(
                (string)($_POST['admin_notes'] ?? '')
            );

            $inventoryReturned = $isInventoryReturnAction;

            // 伺服器端再次驗證商品退回驗收確認，不依賴 JavaScript confirm。
            if (
                $isInventoryReturnAction &&
                (string)($_POST['confirm_inventory_return'] ?? '') !== '1'
            ) {
                throw new Exception('請先勾選確認：整筆訂單商品已全部退回且驗收合格。');
            }

            if (

                $refundId <= 0 ||

                !in_array(

                    $newStatus,

                    ['processing', 'completed', 'rejected'],

                    true

                )

            ) {

                throw new Exception('退款更新資料不正確。');

            }

            if (mb_strlen($notes) > 5000) {

                throw new Exception('管理員備註不可超過 5000 字。');

            }

            $pdo->beginTransaction();

            // 先取得退款申請所屬訂單

            $findStmt = $pdo->prepare("

                SELECT order_id

                FROM refunds

                WHERE id = ?

            ");

            $findStmt->execute([$refundId]);

            $orderId = (int)$findStmt->fetchColumn();

            if ($orderId <= 0) {

                throw new Exception('找不到退款申請。');

            }

            // 先鎖定訂單

            $orderStmt = $pdo->prepare("

                SELECT

                    id,

                    total_amount,

                    payment_status,

                    payment_method,

                    order_status,

                    stock_restored_at

                FROM orders

                WHERE id = ?

                FOR UPDATE

            ");

            $orderStmt->execute([$orderId]);

            $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

            if (!$order) {

                throw new Exception('找不到原始訂單。');

            }

            // 鎖定退款申請

            $refundStmt = $pdo->prepare("

                SELECT *

                FROM refunds

                WHERE id = ?

                AND order_id = ?

                FOR UPDATE

            ");

            $refundStmt->execute([

                $refundId,

                $orderId

            ]);

            $refund = $refundStmt->fetch(PDO::FETCH_ASSOC);

            if (!$refund) {

                throw new Exception('找不到退款資料。');

            }

            $currentStatus = $refund['refund_status'];

            if ($isInventoryReturnAction) {
                if ($currentStatus !== 'completed') {
                    throw new Exception('必須先完成退款，才能進行商品退回驗收。');
                }
                if ((int)($refund['inventory_returned'] ?? 0) === 1) {
                    throw new Exception('此筆退款已完成商品退回驗收，不可重複操作。');
                }
            } else {
                $allowedTransitions = [
                    'pending' => ['processing', 'rejected'],
                    'processing' => ['completed', 'rejected'],
                    'completed' => [],
                    'rejected' => []
                ];

                if (!in_array(
                    $newStatus,
                    $allowedTransitions[$currentStatus] ?? [],
                    true
                )) {
                    throw new Exception(
                        '不允許此退款狀態轉換，已結案的退款不能再次修改。'
                    );
                }
            }

            $previousPaymentStatus =

                (string)$order['payment_status'];

            $newPaymentStatus = $previousPaymentStatus;

            /*

            |--------------------------------------------------------------------------

            | 3. 退款完成：新增正式退款紀錄

            |--------------------------------------------------------------------------

            */

            if ($newStatus === 'completed' && $currentStatus !== 'completed') {

                if (!in_array(

                    $order['payment_status'],

                    ['paid', 'partially_refunded'],

                    true

                )) {

                    throw new Exception(

                        '原訂單目前不是可退款狀態。'

                    );

                }

                // 查詢已完成退款總額

                $sumStmt = $pdo->prepare("

                    SELECT COALESCE(SUM(refund_amount), 0)

                    FROM refund_records

                    WHERE order_id = ?

                ");

                $sumStmt->execute([$orderId]);

                $oldRefunded = (float)$sumStmt->fetchColumn();

                $refundAmount = (float)$refund['refund_amount'];

                $totalRefunded = round(

                    $oldRefunded + $refundAmount,

                    2

                );

                $orderTotal = (float)$order['total_amount'];

                if ($totalRefunded > $orderTotal) {

                    throw new Exception(

                        '退款總額不可超過原始訂單金額。'

                    );

                }

                /*

                 * 核心修正：

                 * refund_id 必須寫入目前退款申請的 id。

                 */

                $recordStmt = $pdo->prepare("

                    INSERT INTO refund_records (

                        refund_id,

                        order_id,

                        refund_amount,

                        refund_reason,

                        refunded_by,

                        refunded_at

                    ) VALUES (?, ?, ?, ?, ?, NOW())

                ");

                $recordStmt->execute([

                    $refundId,

                    $orderId,

                    $refundAmount,

                    $refund['refund_reason'],

                    'Admin #' . $adminId

                ]);

                // 更新付款狀態

                if ($totalRefunded >= $orderTotal) {

                    $newPaymentStatus = 'refunded';

                } else {

                    $newPaymentStatus = 'partially_refunded';

                }

                $paymentUpdate = $pdo->prepare("

                    UPDATE orders

                    SET payment_status = ?

                    WHERE id = ?

                ");

                $paymentUpdate->execute([

                    $newPaymentStatus,

                    $orderId

                ]);


            }


            // 第二階段：退款已完成後，才允許另外確認商品退回及庫存回補。
            if ($inventoryReturned) {
                $sumAllStmt = $pdo->prepare("
                    SELECT COALESCE(SUM(refund_amount), 0)
                    FROM refund_records
                    WHERE order_id = ?
                ");
                $sumAllStmt->execute([$orderId]);
                $totalRefundedForReturn = (float)$sumAllStmt->fetchColumn();
                $orderTotalForReturn = (float)$order['total_amount'];

                if ($totalRefundedForReturn + 0.00001 < $orderTotalForReturn) {
                    throw new Exception('目前尚未達到整筆訂單全額退款，不能回補整筆訂單庫存。');
                }
                if ($order['payment_status'] !== 'refunded') {
                    throw new Exception('訂單付款狀態尚未標記為全額退款，請先確認退款紀錄。');
                }
                if (!empty($order['stock_restored_at'])) {
                    throw new Exception('此訂單庫存已回補，系統已阻止重複增加庫存。');
                }

                $itemsStmt = $pdo->prepare("
                    SELECT oi.product_id, oi.variant_id, oi.quantity
                    FROM order_items oi
                    INNER JOIN products p ON p.id = oi.product_id
                    WHERE oi.order_id = ?
                    ORDER BY oi.product_id, oi.variant_id
                    FOR UPDATE
                ");
                $itemsStmt->execute([$orderId]);
                $orderItems = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

                if (!$orderItems) {
                    throw new Exception('找不到此訂單的商品明細，無法安全回補庫存。');
                }

                $restoreQuantities = [];
                foreach ($orderItems as $item) {
                    $productId = (int)$item['product_id'];
                    $variantId = isset($item['variant_id']) ? (int)$item['variant_id'] : 0;
                    $quantity = (int)$item['quantity'];
                    if ($productId <= 0 || $quantity <= 0) {
                        throw new Exception('訂單商品明細數量不正確，已取消庫存回補。');
                    }
                    $key = $productId . ':' . $variantId;
                    $restoreQuantities[$key] = [
                        'product_id' => $productId,
                        'variant_id' => $variantId,
                        'quantity' => ($restoreQuantities[$key]['quantity'] ?? 0) + $quantity,
                    ];
                }

                foreach ($restoreQuantities as $restore) {
                    $productId = $restore['product_id'];
                    $variantId = $restore['variant_id'];
                    $quantity = $restore['quantity'];
                    $stockStmt = $variantId > 0
                        ? $pdo->prepare('UPDATE product_variants SET stock = stock + ? WHERE id = ? AND product_id = ?')
                        : $pdo->prepare('UPDATE products SET stock = stock + ? WHERE id = ?');
                    $stockStmt->execute(
                        $variantId > 0 ? [$quantity, $variantId, $productId] : [$quantity, $productId]
                    );
                    if ($stockStmt->rowCount() !== 1) {
                        throw new Exception('商品 ID ' . $productId . ' 庫存更新失敗。');
                    }
                    recordInventoryMovement(
                        $pdo,
                        (int)$productId,
                        (int)$quantity,
                        'customer_return',
                        'order',
                        $orderId,
                        'Admin #' . $adminId,
                        $variantId > 0 ? $variantId : null
                    );
                }

                $restoreOrderStmt = $pdo->prepare("
                    UPDATE orders
                    SET stock_restored_at = NOW()
                    WHERE id = ?
                      AND stock_restored_at IS NULL
                ");
                $restoreOrderStmt->execute([$orderId]);
                if ($restoreOrderStmt->rowCount() !== 1) {
                    throw new Exception('訂單庫存回補標記更新失敗，交易已取消。');
                }

                // 整張訂單庫存回補成功後，同步標記該訂單所有已完成退款的商品驗收狀態。
                // 此更新與庫存回補位於同一個 Transaction，任何步驟失敗都會一起 Rollback。
                $updateAllRefundsStmt = $pdo->prepare("
                    UPDATE refunds
                    SET inventory_returned = 1
                    WHERE order_id = ?
                      AND refund_status = 'completed'
                ");
                $updateAllRefundsStmt->execute([$orderId]);
            }

            /*

            |--------------------------------------------------------------------------

            | 4. 更新退款申請狀態

            |--------------------------------------------------------------------------

            */

            $updateStmt = $pdo->prepare("

                UPDATE refunds

                SET

                    refund_status = ?,

                    admin_notes = ?,

                    processed_by = ?,

                    completed_at = CASE

                        WHEN ? = 'completed' THEN NOW()

                        ELSE completed_at

                    END,

                    inventory_returned = CASE
                        WHEN ? = 1 THEN 1
                        ELSE inventory_returned
                    END

                WHERE id = ?

            ");

            $updateStmt->execute([

                $newStatus,

                $notes !== '' ? $notes : null,

                'Admin #' . $adminId,

                $newStatus,

                $inventoryReturned ? 1 : 0,

                $refundId

            ]);

            recordAdminActivity($pdo, 'refund.' . $newStatus, 'refund', $refundId, [
                'order_id' => $orderId,
                'refund_amount' => (float)$refund['refund_amount'],
                'inventory_returned' => $inventoryReturned,
            ]);

            /*

            |--------------------------------------------------------------------------

            | 5. 付款狀態異動紀錄

            |--------------------------------------------------------------------------

            */

            if ($previousPaymentStatus !== $newPaymentStatus) {

                $logPaymentMethod = trim(

                    (string)($order['payment_method'] ?? '')

                );

                if ($logPaymentMethod === '') {

                    $logPaymentMethod = trim(

                        (string)($refund['refund_method'] ?? '')

                    );

                }

                if ($logPaymentMethod === '') {

                    $logPaymentMethod = 'other';

                }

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

                    $previousPaymentStatus,

                    $newPaymentStatus,

                    $logPaymentMethod,

                    $order['order_status'],

                    $totalRefunded,

                    'Admin #' . $adminId

                ]);

            }

            $pdo->commit();

            $success = $isInventoryReturnAction
                ? '商品退回驗收完成，訂單庫存已回補。'
                : '退款狀態已更新為：' . ($statusNames[$newStatus] ?? $newStatus);

        }

        else {

            throw new Exception('未知的操作指令。');

        }

    } catch (Throwable $exception) {

        if ($pdo->inTransaction()) {

            $pdo->rollBack();

        }

        error_log(

            '[GUAMY REFUNDS] '

            . $exception->getMessage()

        );

        $error = $exception->getMessage();

    }

}

/*

|--------------------------------------------------------------------------

| 6. 查詢可退款訂單

|--------------------------------------------------------------------------

*/

$ordersStmt = $pdo->query("

    SELECT

        o.id,

        o.order_number,

        o.customer_name,

        o.total_amount,

        o.payment_status,

        COALESCE((

            SELECT SUM(rr.refund_amount)

            FROM refund_records rr

            WHERE rr.order_id = o.id

        ), 0) AS completed_refunds,

        COALESCE((

            SELECT SUM(r.refund_amount)

            FROM refunds r

            WHERE r.order_id = o.id

            AND r.refund_status IN ('pending', 'processing')

        ), 0) AS reserved_refunds

    FROM orders o

    WHERE o.payment_status IN (

        'paid',

        'partially_refunded'

    )

    ORDER BY o.id DESC

");

$paidOrders = $ordersStmt->fetchAll(PDO::FETCH_ASSOC);

/*

|--------------------------------------------------------------------------

| 7. 查詢退款申請列表

|--------------------------------------------------------------------------

*/

$refundStmt = $pdo->query("

    SELECT

        r.*,

        o.order_number,

        o.customer_name,

        o.total_amount,

        o.stock_restored_at

    FROM refunds r

    INNER JOIN orders o

        ON r.order_id = o.id

    ORDER BY r.id DESC

");

$refunds = $refundStmt->fetchAll(PDO::FETCH_ASSOC);

/*

|--------------------------------------------------------------------------

| 8. 退款統計

|--------------------------------------------------------------------------

*/

$totalRefunds = count($refunds);

$completedAmount = 0.0;

foreach ($refunds as $item) {

    if ($item['refund_status'] === 'completed') {

        $completedAmount += (float)$item['refund_amount'];

    }

}

?>

<!DOCTYPE html>

<html lang="zh-Hant">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>GUAMY | 退款管理</title>

<style>
:root {
    --brand-primary: #641C32;
    --brand-dark: #35101E;
    --brand-gold: #C4A46A;
    --bg-soft: #F7F3EF;
    --text-dark: #30272A;
    --text-muted: #82777A;
    --border: #E8DDD5;
    --surface: #FFFFFF;
    --shadow: 0 14px 38px rgba(53,16,30,.07);
}
* { box-sizing: border-box; }
html { scroll-behavior: smooth; }
body {
    margin: 0;
    min-height: 100vh;
    background:
        radial-gradient(ellipse at 90% 0%, rgba(196,164,106,.13), transparent 34rem),
        linear-gradient(180deg, #FAF7F3 0%, var(--bg-soft) 100%);
    color: var(--text-dark);
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", "Noto Sans TC", Arial, sans-serif;
    line-height: 1.6;
}
header {
    min-height: 82px;
    padding: 18px clamp(20px, 5vw, 76px);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 20px;
    color: #fff;
    background: linear-gradient(112deg, #2E0D19 0%, #4B172B 56%, #6A2A40 100%);
    border-bottom: 1px solid rgba(196,164,106,.28);
    box-shadow: 0 7px 24px rgba(53,16,30,.12);
}
.logo {
    color: var(--brand-gold);
    font: 700 29px Georgia, serif;
    letter-spacing: .2em;
    white-space: nowrap;
}
.header-right {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    flex-wrap: wrap;
    gap: 10px 18px;
}
.header-right span {
    color: rgba(255,255,255,.68);
    font-size: 11px;
    letter-spacing: .16em;
}
.header-right a {
    padding: 8px 14px;
    border: 1px solid rgba(255,255,255,.23);
    border-radius: 999px;
    color: #fff;
    text-decoration: none;
    font-size: 13px;
    transition: .2s ease;
}
.header-right a:hover {
    color: #fff;
    background: rgba(255,255,255,.12);
    border-color: rgba(255,255,255,.45);
}
main {
    width: min(calc(100% - 56px), 1640px);
    margin: 38px auto 58px;
}
h1, h2 { color: var(--brand-primary); }
h1 {
    margin: 0 0 5px;
    font-size: clamp(28px, 3vw, 37px);
    letter-spacing: .035em;
}
h2 {
    display: flex;
    align-items: center;
    gap: 12px;
    margin: 0 0 24px;
    padding-bottom: 15px;
    border-bottom: 1px solid #F0E8E2;
    font-size: 21px;
    letter-spacing: .025em;
}
h2::before {
    content: "";
    width: 4px;
    height: 22px;
    flex: 0 0 4px;
    border-radius: 5px;
    background: var(--brand-gold);
}
.subtitle { margin: 0 0 28px; color: var(--text-muted); font-size: 14px; }
.success, .error {
    margin-bottom: 20px;
    padding: 15px 18px;
    border-radius: 12px;
    font-size: 14px;
    box-shadow: 0 6px 18px rgba(0,0,0,.025);
}
.success { color: #256029; background: #E8F5E9; border: 1px solid #CDE8D0; }
.error { color: #9B2424; background: #FCE8E8; border: 1px solid #F3CACA; }
.dashboard {
    display: grid;
    grid-template-columns: repeat(2, minmax(0,1fr));
    gap: 22px;
    margin-bottom: 28px;
}
.stat-card, .panel {
    border: 1px solid rgba(224,211,201,.9);
    border-radius: 18px;
    background: rgba(255,255,255,.97);
    box-shadow: var(--shadow);
}
.stat-card {
    position: relative;
    min-height: 132px;
    margin-bottom: 0;
    padding: 25px 29px;
    overflow: hidden;
}
.stat-card::after {
    content: "";
    position: absolute;
    right: -28px;
    bottom: -55px;
    width: 145px;
    height: 145px;
    border: 1px solid rgba(196,164,106,.2);
    border-radius: 50%;
    box-shadow: 0 0 0 18px rgba(196,164,106,.045), 0 0 0 38px rgba(196,164,106,.025);
    pointer-events: none;
}
.stat-card p { margin: 0 0 8px; color: var(--text-muted); font-size: 13px; letter-spacing: .04em; }
.stat-card strong {
    display: inline-block;
    color: var(--brand-primary);
    font-size: clamp(25px, 3vw, 32px);
    font-weight: 800;
    font-variant-numeric: tabular-nums;
}
.panel { margin-bottom: 27px; padding: clamp(21px, 2.5vw, 33px); }
.form-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0,1fr));
    column-gap: 24px;
    row-gap: 21px;
}
.form-group { display: flex; flex-direction: column; gap: 8px; min-width: 0; }
.form-group.full { grid-column: 1 / -1; }
label { color: #513541; font-size: 13px; font-weight: 750; }
.field-hint { color: var(--text-muted); font-size: 12px; line-height: 1.6; }
input, select, textarea {
    width: 100%;
    min-height: 49px;
    padding: 12px 14px;
    border: 1px solid #E4D9D1;
    border-radius: 10px;
    background: #FFFEFD;
    color: var(--text-dark);
    font: inherit;
    font-size: 14px;
    transition: border-color .18s ease, box-shadow .18s ease;
}
input:hover, select:hover, textarea:hover { border-color: #CDB9A8; }
input:focus, select:focus, textarea:focus {
    outline: none;
    border-color: var(--brand-gold);
    box-shadow: 0 0 0 4px rgba(196,164,106,.14);
}
textarea { min-height: 100px; resize: vertical; line-height: 1.65; }
.amount-input-wrap {
    display: flex;
    width: 100%;
    min-height: 50px;
    overflow: hidden;
    border: 1px solid #E4D9D1;
    border-radius: 10px;
    background: #FFFEFD;
}
.amount-input-wrap:focus-within {
    border-color: var(--brand-gold);
    box-shadow: 0 0 0 4px rgba(196,164,106,.14);
}
.currency-prefix {
    display: flex;
    flex: 0 0 66px;
    align-items: center;
    justify-content: center;
    padding: 0 12px;
    border-right: 1px solid #E9DED6;
    background: #F4EDE6;
    color: var(--brand-primary);
    font-weight: 800;
}
.amount-input-wrap input {
    width: 100%;
    min-width: 0;
    min-height: 48px;
    border: 0;
    border-radius: 0;
    box-shadow: none;
}
.amount-input-wrap input:focus { box-shadow: none; }
button {
    min-height: 46px;
    padding: 12px 18px;
    border: 0;
    border-radius: 10px;
    cursor: pointer;
    font: inherit;
    font-size: 13px;
    font-weight: 750;
    transition: transform .18s ease, box-shadow .18s ease, filter .18s ease;
}
button:hover { filter: brightness(1.05); transform: translateY(-1px); }
button:active { transform: translateY(0); }
.primary-btn {
    color: #fff;
    background: linear-gradient(110deg, #641C32, #7A2944);
    box-shadow: 0 7px 18px rgba(100,28,50,.14);
}
.primary-btn:hover { box-shadow: 0 9px 22px rgba(100,28,50,.2); }
.form-submit { width: 100%; min-height: 54px; letter-spacing: .06em; }
.balance-info {
    padding: 22px;
    border: 1px solid var(--border);
    border-left: 5px solid var(--brand-gold);
    border-radius: 13px;
    background: linear-gradient(130deg, #FFFCF8, #F4ECE5);
}
.balance-info > strong { display: block; color: var(--brand-dark); font-size: 15px; }
.balance-grid { display: grid; grid-template-columns: repeat(3,minmax(0,1fr)); gap: 12px; margin: 15px 0; }
.balance-item {
    padding: 15px 16px;
    border: 1px solid #EDE4DD;
    border-radius: 11px;
    background: #fff;
    box-shadow: 0 3px 12px rgba(53,16,30,.025);
}
.balance-item span { display: block; color: var(--text-muted); font-size: 12px; }
.balance-item strong { display: block; margin-top: 4px; color: var(--brand-primary); font-size: 17px; }
.remaining-card {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    padding: 17px 19px;
    border-radius: 11px;
    color: #fff;
    background: linear-gradient(115deg, #35101E, #5B1D35);
}
.remaining { color: var(--brand-gold); font-size: 23px; font-weight: 800; font-variant-numeric: tabular-nums; }
.table-wrap {
    width: 100%;
    overflow-x: auto;
    border: 1px solid #E7DCD4;
    border-radius: 15px;
    background: #fff;
    box-shadow: 0 7px 22px rgba(53,16,30,.035);
    scrollbar-color: #BDA58E #F3ECE6;
    scrollbar-width: thin;
}
.table-wrap::-webkit-scrollbar { height: 11px; }
.table-wrap::-webkit-scrollbar-track { border-radius: 99px; background: #F3ECE6; }
.table-wrap::-webkit-scrollbar-thumb { border: 2px solid #F3ECE6; border-radius: 99px; background: #BDA58E; }
table {
    width: 100%;
    min-width: 1690px;
    table-layout: fixed;
    border-collapse: separate;
    border-spacing: 0;
    background: #fff;
}
thead th {
    position: sticky;
    top: 0;
    z-index: 2;
    padding: 17px 14px;
    color: #FFFDFC;
    background: linear-gradient(105deg, #35101E, #4A172B);
    font-size: 12px;
    font-weight: 750;
    letter-spacing: .035em;
    text-align: left;
    white-space: nowrap;
}
tbody td {
    padding: 16px 14px;
    border-bottom: 1px solid var(--border);
    color: #453A3C;
    font-size: 13px;
    line-height: 1.6;
    text-align: left;
    vertical-align: middle;
    overflow-wrap: break-word;
}
tbody tr:last-child td { border-bottom: 0; }
tbody tr:nth-child(even) { background: #FEFCFA; }
tbody tr:hover { background: #F8F1EB; }
/* 欄寬依欄位內容配置，顧客姓名與管理操作不再被擠壓。 */
thead th:nth-child(1), tbody td:nth-child(1) { width: 210px; }
thead th:nth-child(2), tbody td:nth-child(2) { width: 220px; }
thead th:nth-child(3), tbody td:nth-child(3) { width: 155px; }
thead th:nth-child(4), tbody td:nth-child(4) { width: 150px; }
thead th:nth-child(5), tbody td:nth-child(5) { width: 145px; }
thead th:nth-child(6), tbody td:nth-child(6) { width: 245px; }
thead th:nth-child(7), tbody td:nth-child(7) { width: 115px; }
thead th:nth-child(8), tbody td:nth-child(8) { width: 145px; }
thead th:nth-child(9), tbody td:nth-child(9) { width: 305px; }
tbody td:nth-child(1), tbody td:nth-child(2) {
    color: #62575A;
    font-size: 12px;
    line-height: 1.55;
    overflow-wrap: anywhere;
}
tbody td:nth-child(3) {
    color: #513541;
    font-weight: 750;
    white-space: nowrap;
    overflow-wrap: normal;
    letter-spacing: .025em;
}
tbody td:nth-child(4) { white-space: nowrap; }
tbody td:nth-child(6) { color: #65595C; line-height: 1.7; }
tbody td:nth-child(9) { padding: 13px 14px; }
td.amount { color: var(--brand-primary); font-weight: 800; font-variant-numeric: tabular-nums; white-space: nowrap; }
.status {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    padding: 7px 11px;
    border: 1px solid transparent;
    border-radius: 999px;
    background: #F0E8DF;
    color: var(--brand-dark);
    font-size: 11px;
    font-weight: 750;
    line-height: 1.4;
    white-space: nowrap;
}
.status.completed { color: #27613A; background: #E8F4EA; border-color: #D2E8D7; }
.status.rejected { color: #9B3030; background: #FCEAEA; border-color: #F4D2D2; }
.status.processing { color: #805B13; background: #FFF4DE; border-color: #F0E0B8; }
.date-cell { white-space: nowrap; }
.date-cell time { display: flex; flex-direction: column; align-items: flex-start; gap: 3px; font-variant-numeric: tabular-nums; }
.date-day { color: #403438; font-size: 12px; font-weight: 750; }
.date-clock { color: var(--text-muted); font-size: 12px; }
.action-form {
    display: flex;
    flex-direction: column;
    gap: 9px;
    width: 100%;
    min-width: 0;
}
.action-form select { min-height: 43px; padding: 9px 11px; }
.action-form textarea { min-height: 70px; padding: 10px 12px; font-size: 12px; }
.action-form button { width: 100%; min-height: 44px; font-size: 12px; }
.return-confirm {
    display: flex;
    align-items: flex-start;
    gap: 9px;
    padding: 11px;
    border: 1px solid #E8DCCF;
    border-radius: 10px;
    background: #FBF7F2;
    color: #5A3943;
    font-size: 12px;
    line-height: 1.55;
    cursor: pointer;
}
.return-confirm input {
    width: 16px;
    min-width: 16px;
    min-height: 16px;
    height: 16px;
    flex: 0 0 16px;
    margin: 2px 0 0;
}
.empty { padding: 42px 20px; color: var(--text-muted); text-align: center; }
footer {
    padding: 28px 18px;
    border-top: 1px solid rgba(224,211,201,.75);
    background: rgba(255,255,255,.35);
    color: #918487;
    font-size: 11px;
    letter-spacing: .12em;
    text-align: center;
}
@media (max-width: 900px) {
    main { width: calc(100% - 32px); margin-top: 28px; }
    .panel { padding: 21px 17px; }
}
@media (max-width: 768px) {
    header { align-items: flex-start; flex-direction: column; padding: 18px 20px; }
    .header-right { justify-content: flex-start; gap: 9px; }
    .header-right span { width: 100%; }
    main { width: calc(100% - 28px); margin: 24px auto 36px; }
    .dashboard, .form-grid, .balance-grid { grid-template-columns: 1fr; }
    .form-group.full { grid-column: auto; }
    .stat-card { min-height: 112px; padding: 22px; }
    .panel { padding: 19px 15px; border-radius: 14px; }
    .remaining-card { align-items: flex-start; flex-direction: column; }
    .table-wrap { border-radius: 11px; }
    /* 手機仍保留完整資料欄位，透過表格底部捲軸左右查看。 */
    table { min-width: 1690px; }
}
@media (max-width: 420px) {
    .logo { font-size: 24px; }
    .header-right a { padding: 8px 11px; font-size: 12px; }
    .currency-prefix { flex-basis: 58px; }
    .stat-card strong { font-size: 26px; }
}


/* =========================================================
   GUAMY — Form hierarchy & financial fields refinement
   Visual-only overrides: refund processing logic is unchanged.
   ========================================================= */

/* 建立退款申請區：拉開層級、欄位間距與整體呼吸感 */
.panel:has(#order-select) {
    padding: clamp(24px, 3vw, 38px);
}
.panel:has(#order-select) h2 {
    margin-bottom: 28px;
    font-size: 23px;
}
.panel:has(#order-select) .form-grid {
    column-gap: 28px;
    row-gap: 25px;
}

/* 已付款訂單：提高高度、字級與視覺辨識度 */
#order-select {
    min-height: 68px;
    height: 68px;
    padding: 0 20px;
    border: 1.5px solid #CDB99F;
    border-radius: 13px;
    background: linear-gradient(180deg, #FFFEFC 0%, #FBF7F2 100%);
    color: #3B1727;
    font-size: 16px;
    font-weight: 750;
    letter-spacing: .015em;
    box-shadow: 0 5px 16px rgba(53,16,30,.055);
}
#order-select:hover {
    border-color: #A98255;
    background: #fff;
}
#order-select:focus {
    border-color: var(--brand-gold);
    box-shadow: 0 0 0 5px rgba(196,164,106,.18), 0 7px 20px rgba(53,16,30,.07);
}
.panel:has(#order-select) .form-group.full:first-child label {
    display: flex;
    align-items: center;
    gap: 9px;
    color: #3D1728;
    font-size: 15px;
    font-weight: 800;
}
.panel:has(#order-select) .form-group.full:first-child label::before {
    content: "01";
    display: inline-grid;
    place-items: center;
    width: 27px;
    height: 27px;
    border-radius: 8px;
    background: #F2E8DF;
    color: var(--brand-primary);
    font-size: 11px;
    font-weight: 800;
}

/* 金額與退款方式：統一 62px 高度、邊框、圓角與字級 */
.panel:has(#order-select) .form-grid > .form-group:not(.full) {
    align-self: start;
    gap: 10px;
}
.panel:has(#order-select) .form-grid > .form-group:not(.full) > label {
    display: flex;
    align-items: center;
    min-height: 24px;
    color: #513541;
    font-size: 14px;
    font-weight: 800;
}
.amount-input-wrap,
.panel:has(#order-select) select[name="refund_method"] {
    width: 100%;
    height: 62px;
    min-height: 62px;
    border: 1.5px solid #E1D3C8;
    border-radius: 12px;
    background: #FFFEFC;
    box-shadow: 0 3px 12px rgba(53,16,30,.035);
}
.amount-input-wrap {
    align-items: stretch;
    overflow: hidden;
}
.amount-input-wrap:focus-within,
.panel:has(#order-select) select[name="refund_method"]:focus {
    border-color: var(--brand-gold);
    box-shadow: 0 0 0 4px rgba(196,164,106,.16);
}
.currency-prefix {
    flex: 0 0 82px;
    min-height: 60px;
    border-right: 1px solid #E9DED6;
    background: linear-gradient(180deg, #F7F0E9, #F1E7DE);
    color: var(--brand-primary);
    font-size: 16px;
    font-weight: 850;
}
.amount-input-wrap input {
    height: 60px;
    min-height: 60px;
    padding: 0 18px;
    border: 0;
    border-radius: 0;
    background: transparent;
    color: #3D1728;
    font-size: 17px;
    font-weight: 750;
    font-variant-numeric: tabular-nums;
    box-shadow: none;
}
.amount-input-wrap input:focus {
    border: 0;
    box-shadow: none;
}
.panel:has(#order-select) select[name="refund_method"] {
    display: block;
    padding: 0 18px;
    color: #3D1728;
    font-size: 15px;
    font-weight: 700;
    cursor: pointer;
}
.panel:has(#order-select) select[name="refund_method"]:hover {
    border-color: #CDB9A8;
    background-color: #fff;
}
.panel:has(#order-select) .field-hint {
    margin-top: 1px;
    font-size: 12px;
}

/* 可退款餘額資訊更清楚 */
.panel:has(#order-select) .balance-info {
    padding: 24px;
    border-radius: 15px;
}
.panel:has(#order-select) .balance-item {
    min-height: 82px;
    display: flex;
    flex-direction: column;
    justify-content: center;
}
.panel:has(#order-select) .remaining-card {
    min-height: 76px;
    padding: 18px 22px;
}
.panel:has(#order-select) .remaining {
    font-size: 27px;
}

/* 退款原因與送出按鈕 */
.panel:has(#order-select) textarea[name="refund_reason"] {
    min-height: 132px;
    padding: 16px 18px;
    border-radius: 12px;
    font-size: 14px;
}
.panel:has(#order-select) .form-submit {
    min-height: 60px;
    border-radius: 12px;
    font-size: 15px;
    letter-spacing: .09em;
    box-shadow: 0 9px 22px rgba(100,28,50,.17);
}

/* 小螢幕：仍保持一致高度，避免欄位過窄 */
@media (max-width: 768px) {
    .panel:has(#order-select) {
        padding: 21px 17px;
    }
    .panel:has(#order-select) .form-grid {
        row-gap: 20px;
    }
    #order-select {
        height: 64px;
        min-height: 64px;
        padding: 0 14px;
        font-size: 14px;
    }
    .amount-input-wrap,
    .panel:has(#order-select) select[name="refund_method"] {
        height: 58px;
        min-height: 58px;
    }
    .currency-prefix {
        flex-basis: 72px;
        min-height: 56px;
    }
    .amount-input-wrap input {
        height: 56px;
        min-height: 56px;
        font-size: 16px;
    }
}
@media (max-width: 420px) {
    .panel:has(#order-select) {
        padding: 18px 13px;
    }
    #order-select {
        font-size: 13px;
    }
    .currency-prefix {
        flex-basis: 64px;
        font-size: 14px;
    }
}

</style>

</head>

<body>

<header>

    <div class="logo">GUAMY.</div>

    <div class="header-right">

        <span>REFUND MANAGEMENT</span>

        <a href="orders.php">返回訂單管理</a>

        <a href="logout.php">管理員登出</a>

    </div>

</header>

<main>

    <h1>退款管理</h1>

    <p class="subtitle">

        GUAMY 精品女裝｜退款申請與帳務管理系統

    </p>

    <?php if ($success !== ''): ?>

        <div class="success"><?= e($success) ?></div>

    <?php endif; ?>

    <?php if ($error !== ''): ?>

        <div class="error"><?= e($error) ?></div>

    <?php endif; ?>

    <section class="dashboard">

        <div class="stat-card">

            <p>退款申請總筆數</p>

            <strong><?= number_format($totalRefunds) ?></strong>

        </div>

        <div class="stat-card">

            <p>已完成退款金額</p>

            <strong>

                NT$ <?= money($completedAmount) ?>

            </strong>

        </div>

    </section>

    <!-- 建立退款申請 -->

    <section class="panel">

        <h2>建立退款申請</h2>

        <form method="POST">

            <input

                type="hidden"

                name="csrf_token"

                value="<?= e($csrfToken) ?>"

            >

            <input

                type="hidden"

                name="action"

                value="create"

            >

            <div class="form-grid">

                <div class="form-group full">

                    <label>選擇已付款訂單</label>

                    <select name="order_id" id="order-select" required>

                        <option value="">請選擇訂單</option>

                        <?php foreach ($paidOrders as $order): ?>

                            <?php

                            $remaining = max(

                                0,

                                round(

                                    (float)$order['total_amount']

                                    - (float)$order['completed_refunds']

                                    - (float)$order['reserved_refunds'],

                                    2

                                )

                            );

                            ?>

                            <option

                                value="<?= (int)$order['id'] ?>"

                                data-total="<?= e($order['total_amount']) ?>"

                                data-completed="<?= e($order['completed_refunds']) ?>"

                                data-reserved="<?= e($order['reserved_refunds']) ?>"

                                data-remaining="<?= e($remaining) ?>"

                                <?= $remaining <= 0 ? 'disabled' : '' ?>

                            >

                                <?= e($order['order_number']) ?>

                                ｜<?= e($order['customer_name']) ?>

                                ｜NT$ <?= number_format((float)$order['total_amount']) ?>

                                ｜可退 NT$ <?= money($remaining) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

                <div class="form-group">

                    <label>退款金額（NT$）</label>

                    <div class="amount-input-wrap">

                        <span class="currency-prefix">NT$</span>

                        <input

                            type="number"

                            id="refund-amount"

                            name="refund_amount"

                            min="0.01"

                            step="0.01"

                            required

                            placeholder="請輸入退款金額"

                        >

                    </div>

                    <small class="field-hint">

                        不可超過目前剩餘可退款金額。

                    </small>

                </div>

                <div class="form-group">

                    <label>退款方式</label>

                    <select name="refund_method" required>

                        <option value="">請選擇退款方式</option>

                        <option value="bank_transfer">銀行轉帳</option>

                        <option value="original_payment">原付款方式</option>

                        <option value="cash">現金退款</option>

                        <option value="other">其他方式</option>

                    </select>

                </div>

                <div class="form-group full">

                    <div id="refund-balance" class="balance-info">

                        請先選擇訂單，查看可退款金額。

                    </div>

                </div>

                <div class="form-group full">

                    <label>退款原因</label>

                    <textarea

                        name="refund_reason"

                        maxlength="255"

                        required

                        placeholder="請填寫退款原因"

                    ></textarea>

                </div>

                <div class="form-group full">

                    <button

                        class="primary-btn form-submit"

                        type="submit"

                    >

                        建立退款申請

                    </button>

                </div>

            </div>

        </form>

    </section>

    <!-- 退款申請列表 -->

    <section class="panel">

        <h2>退款申請列表</h2>

        <div class="table-wrap">

            <table>

                <thead>

                    <tr>

                        <th>退款編號</th>

                        <th>原始訂單</th>

                        <th>顧客</th>

                        <th>退款金額</th>

                        <th>退款方式</th>

                        <th>退款原因</th>

                        <th>退款狀態</th>

                        <th>申請時間</th>

                        <th>管理操作</th>

                    </tr>

                </thead>

                <tbody>

                <?php if (empty($refunds)): ?>

                    <tr>

                        <td colspan="9" class="empty">

                            目前尚無退款申請

                        </td>

                    </tr>

                <?php else: ?>

                    <?php foreach ($refunds as $refund): ?>

                        <tr>

                            <td>

                                <?= e($refund['refund_number']) ?>

                            </td>

                            <td>

                                <?= e($refund['order_number']) ?>

                            </td>

                            <td>

                                <?= e($refund['customer_name']) ?>

                            </td>

                            <td class="amount">

                                NT$ <?= money((float)$refund['refund_amount']) ?>

                            </td>

                            <td>

                                <?= e(

                                    $methodNames[$refund['refund_method']]

                                    ?? $refund['refund_method']

                                ) ?>

                            </td>

                            <td>

                                <?= e($refund['refund_reason']) ?>

                            </td>

                            <td>

                                <span class="status <?= e($refund['refund_status']) ?>">

                                    <?= e(

                                        $statusNames[$refund['refund_status']]

                                        ?? $refund['refund_status']

                                    ) ?>

                                </span>

                            </td>

                            <td class="date-cell">

                                <?php

                                    $requestedAt = new DateTimeImmutable(

                                        (string)($refund['requested_at'] ?? 'now')

                                    );

                                ?>

                                <time datetime="<?= e($requestedAt->format('c')) ?>">

                                    <span class="date-day"><?= e($requestedAt->format('Y-m-d')) ?></span>

                                    <span class="date-clock"><?= e($requestedAt->format('H:i:s')) ?></span>

                                </time>

                            </td>

                            <td>

                                <?php if (in_array(
                                    $refund['refund_status'],
                                    ['pending', 'processing'],
                                    true
                                )): ?>

                                    <form

                                        method="POST"

                                        class="action-form"

                                    >

                                        <input

                                            type="hidden"

                                            name="csrf_token"

                                            value="<?= e($csrfToken) ?>"

                                        >

                                        <input

                                            type="hidden"

                                            name="action"

                                            value="update"

                                        >

                                        <input

                                            type="hidden"

                                            name="refund_id"

                                            value="<?= (int)$refund['id'] ?>"

                                        >

                                        <select

                                            name="refund_status"

                                            required

                                        >

                                            <?php if (

                                                $refund['refund_status'] === 'pending'

                                            ): ?>

                                                <option value="processing">

                                                    處理中

                                                </option>

                                                <option value="rejected">

                                                    拒絕退款

                                                </option>

                                            <?php else: ?>

                                                <option value="completed">

                                                    確認實際退款完成

                                                </option>

                                                <option value="rejected">

                                                    拒絕退款

                                                </option>

                                            <?php endif; ?>

                                        </select>

                                        <textarea

                                            name="admin_notes"

                                            maxlength="5000"

                                            placeholder="管理員備註（選填）"

                                        ></textarea>

                                        <button

                                            type="submit"

                                            class="primary-btn"

                                        >

                                            更新退款狀態

                                        </button>

                                    </form>

                                <?php elseif (
                                    $refund['refund_status'] === 'completed'
                                    && empty($refund['stock_restored_at'])
                                    && (int)($refund['inventory_returned'] ?? 0) === 0
                                ): ?>
                                    <div class="action-form">
                                        <span class="status completed">退款已完成</span>
                                        <form method="POST" class="action-form"
                                            onsubmit="return confirm('請確認整筆訂單商品已全部退回且驗收合格。確認後系統將回補整筆訂單庫存，且不可重複執行。');">
                                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                            <input type="hidden" name="action" value="inventory_return">
                                            <input type="hidden" name="refund_id" value="<?= (int)$refund['id'] ?>">
                                            <label class="return-confirm">
                                                <input type="checkbox" name="confirm_inventory_return" value="1" required>
                                                <span>我已確認此筆訂單的所有商品均已實際退回，且逐項驗收合格；同意系統一次回補整筆訂單庫存。</span>
                                            </label>
                                            <textarea name="admin_notes" maxlength="5000"
                                                placeholder="商品驗收備註（選填）"></textarea>
                                            <button type="submit" class="primary-btn">
                                                確認商品退回並回補庫存
                                            </button>
                                        </form>
                                        <small class="field-hint">僅在整筆訂單已全額退款，且所有商品均已退回驗收合格時操作。</small>
                                    </div>
                                <?php elseif ($refund['refund_status'] === 'completed'): ?>
                                    <span class="status completed">
                                        <?= !empty($refund['stock_restored_at'])
                                            || (int)($refund['inventory_returned'] ?? 0) === 1
                                            ? '退款完成・商品已驗收／庫存已回補'
                                            : '退款已完成' ?>
                                    </span>
                                <?php else: ?>
                                    <span class="status rejected">
                                        <?= e($statusNames[$refund['refund_status']] ?? $refund['refund_status']) ?>
                                    </span>
                                <?php endif; ?>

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

    © 2026 GUAMY. REFUND MANAGEMENT SYSTEM.

</footer>

<script>

document.addEventListener('DOMContentLoaded', function () {

    const orderSelect = document.getElementById('order-select');

    const amountInput = document.getElementById('refund-amount');

    const balanceBox = document.getElementById('refund-balance');

    if (!orderSelect || !amountInput || !balanceBox) {

        return;

    }

    function money(value) {

        return 'NT$ ' + Number(value).toLocaleString(

            'zh-TW',

            {

                minimumFractionDigits: 2,

                maximumFractionDigits: 2

            }

        );

    }

    function updateBalance() {

        const option = orderSelect.selectedOptions[0];

        if (!option || !option.value) {

            balanceBox.textContent =

                '請先選擇訂單，查看可退款金額。';

            amountInput.removeAttribute('max');

            amountInput.value = '';

            return;

        }

        const total = Number(option.dataset.total);

        const completed = Number(option.dataset.completed);

        const reserved = Number(option.dataset.reserved);

        const remaining = Math.max(

            0,

            total - completed - reserved

        );

        amountInput.max = remaining.toFixed(2);

        if (Number(amountInput.value) > remaining) {

            amountInput.value = '';

        }

        balanceBox.innerHTML = '';

        const heading = document.createElement('strong');

        heading.textContent = 'GUAMY｜退款金額試算';

        const grid = document.createElement('div');

        grid.className = 'balance-grid';

        const values = [

            ['原始訂單金額', total],

            ['已完成退款', completed],

            ['待處理／處理中', reserved]

        ];

        values.forEach(function (item) {

            const box = document.createElement('div');

            box.className = 'balance-item';

            const label = document.createElement('span');

            label.textContent = item[0];

            const value = document.createElement('strong');

            value.textContent = money(item[1]);

            box.append(label, value);

            grid.appendChild(box);

        });

        const remainingBox = document.createElement('div');

        remainingBox.className = 'remaining-card';

        const remainingLabel = document.createElement('span');

        remainingLabel.textContent = '目前剩餘可退款金額';

        const remainingValue = document.createElement('strong');

        remainingValue.className = 'remaining';

        remainingValue.textContent = money(remaining);

        remainingBox.append(remainingLabel, remainingValue);

        balanceBox.append(heading, grid, remainingBox);

        if (remaining <= 0) {

            const warning = document.createElement('p');

            warning.textContent = '此訂單已無可退款餘額。';

            balanceBox.appendChild(warning);

        }

    }

    orderSelect.addEventListener('change', updateBalance);

    amountInput.addEventListener('input', function () {

        const max = Number(amountInput.max);

        const value = Number(amountInput.value);

        const oldWarning = balanceBox.querySelector('.warning');

        if (oldWarning) {

            oldWarning.remove();

        }

        if (

            amountInput.value !== '' &&

            (value <= 0 || value > max)

        ) {

            const warning = document.createElement('p');

            warning.className = 'warning';

            warning.textContent = value > max

                ? '退款金額超過可退款餘額。'

                : '退款金額必須大於 0。';

            balanceBox.appendChild(warning);

        }

    });

    const createForm = orderSelect.closest('form');

    if (createForm) {

        createForm.addEventListener('submit', function (event) {

            const selected = orderSelect.selectedOptions[0];

            const amount = Number(amountInput.value);

            const maxAmount = Number(amountInput.max);

            if (!selected || !selected.value) {

                event.preventDefault();

                alert('請先選擇要退款的訂單。');

                return;

            }

            if (

                !Number.isFinite(amount) ||

                amount <= 0 ||

                amount > maxAmount

            ) {

                event.preventDefault();

                alert('退款金額超過可退款餘額，請重新輸入。');

            }

        });

    }

});

</script>

</body>

</html>
