

<?php

require_once __DIR__ . '/auth_check.php';

require_once __DIR__ . '/../backend/config/database.php';

// ========================================

// GUAMY 專業訂單明細與 A4 出貨單

// ========================================

// 安全輸出

function e($value) {

       return htmlspecialchars(

           (string)($value ?? ''),

           ENT_QUOTES,

           'UTF-8'

       );

}

// 金額格式

function money($value) {

       return 'NT$ ' . number_format((float)$value);

}

// 訂單狀態中文

function orderStatusText($status) {

       $statuses = [

           'pending' => '待處理',

           'processing' => '處理中',

           'shipped' => '已出貨',

           'completed' => '已完成',

           'cancelled' => '已取消'

       ];

       return $statuses[$status] ?? '未知狀態';

}

// 付款狀態中文

function paymentStatusText($status) {

       $statuses = [

           'unpaid' => '未付款',

           'paid' => '已付款',
           'partially_refunded' => '部分退款',
           'refunded' => '已退款'

       ];

       return $statuses[$status] ?? '未知狀態';

}

// 配送方式中文

function shippingMethodText($method) {

       $methods = [

           'home' => '宅配',

           'store' => '超商取貨'

       ];

       return $methods[$method] ?? $method;

}

// ========================================

// 取得訂單 ID

// ========================================

$orderId = filter_input(

       INPUT_GET,

       'id',

       FILTER_VALIDATE_INT

);

if (!$orderId || $orderId < 1) {

       exit('訂單編號錯誤，請返回訂單列表。');

}

$error = '';

$order = null;

$items = [];

$shipmentLogs = [];

$itemsSubtotal = 0;

$shippingFee = 0;

$totalAmount = 0;

$totalQuantity = 0;

$refundRecords = [];

$totalRefunded = 0.0;

$remainingRefund = 0.0;

$refundSuccess = '';

// CSRF Token：退款操作專用

if (empty($_SESSION['csrf_token'])) {

       $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

}

if (!empty($_SESSION['refund_success'])) {

       $refundSuccess = (string)$_SESSION['refund_success'];

       unset($_SESSION['refund_success']);

}

// ========================================

// 退款處理：支援部分退款及全額退款

// ========================================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_refund'])) {

       $postedToken = (string)($_POST['csrf_token'] ?? '');

       if (!hash_equals((string)$_SESSION['csrf_token'], $postedToken)) {

           http_response_code(403);

           exit('安全驗證失敗，請重新整理頁面後再試。');

       }

       $refundAmountRaw = trim((string)($_POST['refund_amount'] ?? ''));

       $refundReason = trim((string)($_POST['refund_reason'] ?? ''));
       $refundMethod = trim((string)($_POST['refund_method'] ?? ''));

       $allowedRefundMethods = [
           'bank_transfer',
           'original_payment',
           'cash'
       ];

       if ($refundAmountRaw === '' || !is_numeric($refundAmountRaw)) {

           $error = '請輸入有效的退款金額。';

       } elseif (!preg_match('/^\d+(\.\d{1,2})?$/', $refundAmountRaw)) {

           $error = '退款金額最多只能輸入小數點後兩位。';

       } elseif ((float)$refundAmountRaw <= 0) {

           $error = '退款金額必須大於 0。';

       } elseif ($refundReason === '') {

           $error = '請填寫退款原因。';

       } elseif (mb_strlen($refundReason, 'UTF-8') > 2000) {

           $error = '退款原因不可超過 2000 個字。';

       } else {

           try {

               $pdo->beginTransaction();

               // 鎖定訂單，避免同時退款造成超額退款

               $lockOrderStmt = $pdo->prepare(

                   'SELECT id, total_amount, payment_status FROM orders WHERE id = ? FOR UPDATE'

               );

               $lockOrderStmt->execute([$orderId]);

               $lockedOrder = $lockOrderStmt->fetch(PDO::FETCH_ASSOC);

               if (!$lockedOrder) {

                   throw new Exception('找不到指定訂單。');

               }

               if ($lockedOrder['payment_status'] !== 'paid') {

                   throw new Exception('只有已付款訂單可以辦理退款。');

               }

               $refundSumStmt = $pdo->prepare(

                   'SELECT COALESCE(SUM(refund_amount), 0) FROM refund_records WHERE order_id = ?'

               );

               $refundSumStmt->execute([$orderId]);

               $alreadyRefunded = (float)$refundSumStmt->fetchColumn();

               $orderTotal = (float)$lockedOrder['total_amount'];

               $newRefund = round((float)$refundAmountRaw, 2);

               $remaining = round($orderTotal - $alreadyRefunded, 2);

               if ($remaining <= 0) {

                   throw new Exception('此訂單已全額退款，不能再次退款。');

               }

               if ($newRefund > $remaining) {

                   throw new Exception('退款金額超過可退款餘額：' . money($remaining));

               }

               $refundedBy = (string)(
                   $_SESSION['admin_username']
                   ?? $_SESSION['username']
                   ?? $_SESSION['admin_name']
                   ?? 'admin'
               );

               // 1. 先建立退款申請，並標記為已完成
               $refundNumber = 'RF'
                   . date('YmdHis')
                   . strtoupper(bin2hex(random_bytes(3)));

               $createRefundStmt = $pdo->prepare("
                   INSERT INTO refunds (
                       order_id,
                       refund_number,
                       refund_amount,
                       refund_reason,
                       refund_method,
                       refund_status,
                       requested_at,
                       completed_at,
                       processed_by
                   ) VALUES (?, ?, ?, ?, ?, 'completed', NOW(), NOW(), ?)
               ");

               $createRefundStmt->execute([
                   $orderId,
                   $refundNumber,
                   $newRefund,
                   $refundReason,
                   $refundMethod,
                   mb_substr($refundedBy, 0, 100, 'UTF-8')
               ]);

               $refundId = (int)$pdo->lastInsertId();

               if ($refundId <= 0) {
                   throw new Exception('建立退款申請失敗，未取得退款編號。');
               }

               // 2. 建立正式退款紀錄，並寫入 refund_id
               $insertRefundStmt = $pdo->prepare("
                   INSERT INTO refund_records (
                       refund_id,
                       order_id,
                       refund_amount,
                       refund_reason,
                       refunded_by,
                       refunded_at
                   ) VALUES (?, ?, ?, ?, ?, NOW())
               ");

               $insertRefundStmt->execute([
                   $refundId,
                   $orderId,
                   $newRefund,
                   $refundReason,
                   mb_substr($refundedBy, 0, 100, 'UTF-8')
               ]);

               // 3. 更新訂單付款狀態
               $newTotalRefunded = round($alreadyRefunded + $newRefund, 2);
               $previousPaymentStatus = (string)$lockedOrder['payment_status'];
               $newPaymentStatus = ($newTotalRefunded >= $orderTotal)
                   ? 'refunded'
                   : 'partially_refunded';

               $updatePaymentStmt = $pdo->prepare("
                   UPDATE orders
                   SET payment_status = ?
                   WHERE id = ?
               ");
               $updatePaymentStmt->execute([$newPaymentStatus, $orderId]);

               // 4. 記錄付款狀態異動
               if ($previousPaymentStatus !== $newPaymentStatus) {
                   $logPaymentMethod = trim((string)($lockedOrder['payment_method'] ?? ''));
                   if ($logPaymentMethod === '') {
                       $logPaymentMethod = $refundMethod;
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
                       $lockedOrder['order_status'] ?? 'processing',
                       $newRefund,
                       mb_substr($refundedBy, 0, 100, 'UTF-8')
                   ]);
               }

               $pdo->commit();

               $_SESSION['refund_success'] = ($newPaymentStatus === 'refunded')

                   ? '全額退款完成，付款狀態已更新為「已退款」。'

                   : '部分退款已成功建立，訂單仍有可退款餘額。';

               header('Location: order-detail.php?id=' . $orderId);

               exit;

           } catch (Throwable $exception) {

               if ($pdo->inTransaction()) {

                   $pdo->rollBack();

               }

               error_log('GUAMY refund error: ' . $exception->getMessage());

               $error = $exception instanceof PDOException

                   ? '退款建立失敗，請確認退款資料表及資料庫設定。'

                   : $exception->getMessage();

           }

       }

}

try {

       // ========================================

       // 取得訂單資料

       // ========================================

       $orderStmt = $pdo->prepare("

           SELECT *

           FROM orders

           WHERE id = ?

           LIMIT 1

       ");

       $orderStmt->execute([$orderId]);

       $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

       if (!$order) {

           exit('找不到這筆訂單。');

       }

       // 取得退款紀錄及累計退款金額

       $refundStmt = $pdo->prepare("

           SELECT id, refund_amount, refund_reason, refunded_by, refunded_at, created_at

           FROM refund_records

           WHERE order_id = ?

           ORDER BY refunded_at DESC, id DESC

       ");

       $refundStmt->execute([$orderId]);

       $refundRecords = $refundStmt->fetchAll(PDO::FETCH_ASSOC);

       foreach ($refundRecords as $refundRecord) {

           $totalRefunded += (float)$refundRecord['refund_amount'];

       }

       $remainingRefund = max(0, round((float)$order['total_amount'] - $totalRefunded, 2));

       // 取得此訂單的物流資料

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

           LIMIT 1

       ");

       $shipmentStmt->execute([$orderId]);

       $shipment = $shipmentStmt->fetch(PDO::FETCH_ASSOC) ?: null;

       // ========================================

// 取得物流狀態歷程

// ========================================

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

       // ========================================

       // 取得訂單商品明細

       // ========================================

       $itemStmt = $pdo->prepare("

           SELECT

               product_id,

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

       // ========================================

       // 商品金額與數量統計

       // ========================================

       foreach ($items as $item) {

           $itemsSubtotal += (float)$item['subtotal'];

           $totalQuantity += (int)$item['quantity'];

       }

       // ========================================

       // 讀取資料庫實際運費及訂單總額

       // ========================================

       $shippingFee = isset($order['shipping_fee'])

           ? (float)$order['shipping_fee']

           : max(

               0,

               (float)$order['total_amount'] - $itemsSubtotal

           );

       $totalAmount = (float)$order['total_amount'];

} catch (Throwable $exception) {

       error_log($exception->getMessage());

       $error = '訂單明細讀取失敗，請檢查資料表欄位。';

}

?>

<!DOCTYPE html>

<html lang="zh-Hant">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>GUAMY | 訂單出貨單</title>

<style>

/* ========================================

      GUAMY 品牌色彩

\======================================== */

:root {

       \--brand-primary: #641C32;

       \--brand-dark: #39101F;

       \--brand-gold: #C4A46A;

       \--bg-soft: #F8F5F0;

       \--text-dark: #292323;

       \--white: #FFFFFF;

       \--border: #E8DDD4;

}

* {

       box-sizing: border-box;

}

body {

       margin: 0;

       background: var(--bg-soft);

       color: var(--text-dark);

       font-family: Arial, "Noto Sans TC", sans-serif;

}

/* ========================================

      頁首

\======================================== */

header {

       background: var(--brand-dark);

       color: var(--white);

       padding: 24px 5%;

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

}

.header-label {

       font-size: 12px;

       letter-spacing: 3px;

}

/* ========================================

      主內容

\======================================== */

main {

       max-width: 1100px;

       margin: 35px auto;

       padding: 0 24px;

}

h1,

h2 {

       color: var(--brand-primary);

}

h1 {

       font-family: Georgia, "Noto Serif TC", serif;

       font-size: 30px;

       margin-bottom: 8px;

}

.subtitle {

       color: #887D78;

       margin-bottom: 28px;

}

/* ========================================

      操作按鈕

\======================================== */

.action-bar {

       display: flex;

       justify-content: space-between;

       align-items: center;

       gap: 12px;

       margin-bottom: 25px;

}

.action-buttons {

       display: flex;

       gap: 10px;

}

.button {

       display: inline-block;

       padding: 12px 20px;

       border: none;

       border-radius: 3px;

       text-decoration: none;

       cursor: pointer;

       font-size: 14px;

}

.back-button {

       background: #E8DDD4;

       color: var(--text-dark);

}

.print-button {

       background: var(--brand-primary);

       color: white;

}

.print-button:hover {

       background: var(--brand-dark);

}

/* ========================================

      卡片

\======================================== */

.card {

       background: white;

       border: 1px solid var(--border);

       padding: 28px;

       margin-bottom: 22px;

}

.card h2 {

       margin-top: 0;

       margin-bottom: 25px;

       font-size: 21px;

       border-bottom: 1px solid var(--border);

       padding-bottom: 15px;

}

/* ========================================

      訂單資訊

\======================================== */

.info-grid {

       display: grid;

       grid-template-columns: repeat(2, 1fr);

       gap: 25px 35px;

}

.info-item p {

       color: #887D78;

       margin: 0 0 8px;

       font-size: 13px;

}

.info-item strong {

       display: block;

       color: var(--brand-primary);

       font-size: 15px;

       overflow-wrap: anywhere;

       line-height: 1.7;

}

/* ========================================

      商品表格

\======================================== */

.table-wrap {

       overflow-x: auto;

}

table {

       width: 100%;

       min-width: 700px;

       border-collapse: collapse;

}

th,

td {

       padding: 15px 12px;

       text-align: left;

       border-bottom: 1px solid var(--border);

       font-size: 14px;

}

th {

       background: var(--brand-dark);

       color: white;

       white-space: nowrap;

}

td {

       line-height: 1.6;

}

.price {

       color: var(--brand-primary);

       font-weight: bold;

       white-space: nowrap;

}

.empty {

       text-align: center;

       color: #887D78;

       padding: 30px;

}

/* ========================================

      金額區

\======================================== */

.amount-box {

       max-width: 380px;

       margin: 28px 0 0 auto;

}

.amount-row {

       display: flex;

       justify-content: space-between;

       gap: 15px;

       padding: 10px 0;

       border-bottom: 1px solid var(--border);

}

.amount-row span:first-child {

       color: #887D78;

}

.amount-row strong {

       color: var(--text-dark);

}

.amount-total {

       margin-top: 12px;

       padding-top: 15px;

       border-top: 2px solid var(--brand-gold);

       display: flex;

       justify-content: space-between;

       align-items: center;

       gap: 15px;

}

.amount-total span {

       color: var(--brand-primary);

       font-weight: bold;

}

.amount-total strong {

       color: var(--brand-primary);

       font-size: 23px;

}

/* ========================================

      物流歷程時間軸

\======================================== */

.timeline {

       position: relative;

       margin: 25px 0 10px;

       padding-left: 30px;

}

.timeline-item {

       position: relative;

       padding: 0 0 25px 20px;

       border-left: 2px solid var(--border);

}

.timeline-item:last-child {

       border-left-color: transparent;

}

.timeline-item::before {

       content: "";

       position: absolute;

       left: -8px;

       top: 2px;

       width: 12px;

       height: 12px;

       border-radius: 50%;

       background: var(--brand-primary);

       border: 2px solid white;

       box-shadow: 0 0 0 1px var(--brand-primary);

}

.timeline-item strong {

       display: block;

       color: var(--brand-primary);

       margin-bottom: 6px;

       font-size: 14px;

}

.timeline-item p {

       margin: 4px 0;

       font-size: 13px;

       color: #887D78;

}

.timeline-empty {

       color: #887D78;

       padding: 15px 0;

}

/* ========================================

      簽收欄位

\======================================== */

.signature-grid {

       display: grid;

       grid-template-columns: repeat(2, 1fr);

       gap: 30px;

       margin-top: 30px;

}

.signature-item {

       padding-top: 15px;

       border-top: 1px solid var(--border);

       color: #887D78;

       font-size: 13px;

       min-height: 55px;

}

/* ========================================

      頁尾

\======================================== */

.footer {

       text-align: center;

       padding: 25px;

       color: #887D78;

       font-size: 12px;

}

/* ========================================

      退款管理

\======================================== */

.refund-summary {

       display: grid;

       grid-template-columns: repeat(3, 1fr);

       gap: 14px;

       margin-bottom: 22px;

}

.refund-stat {

       background: #FBF8F4;

       border: 1px solid var(--border);

       padding: 16px;

}

.refund-stat span {

       display: block;

       color: #887D78;

       font-size: 13px;

       margin-bottom: 8px;

}

.refund-stat strong {

       color: var(--brand-primary);

       font-size: 20px;

}

.refund-form {

       display: grid;

       grid-template-columns: 1fr 2fr auto;

       gap: 14px;

       align-items: end;

       margin-top: 18px;

}

.refund-form label {

       display: block;

       color: #665B56;

       font-size: 13px;

       margin-bottom: 7px;

}

.refund-form input,

.refund-form select,
.refund-form textarea {

       width: 100%;

       border: 1px solid var(--border);

       border-radius: 3px;

       padding: 11px;

       font: inherit;

       background: white;

}

.refund-form select,
.refund-form textarea {

       min-height: 42px;

       resize: vertical;

}

.refund-submit {

       background: var(--brand-primary);

       color: white;

       border: 0;

       border-radius: 3px;

       padding: 12px 20px;

       cursor: pointer;

       white-space: nowrap;

}

.refund-submit:disabled {

       opacity: .45;

       cursor: not-allowed;

}

.refund-success {

       background: #E8F5E9;

       color: #246B35;

       border: 1px solid #C8E6C9;

       padding: 14px 16px;

       margin-bottom: 18px;

}

.refund-history td {

       vertical-align: top;

}

/* ========================================

      錯誤訊息

\======================================== */

.error {

       background: #FCE8E8;

       color: #9B2424;

       padding: 18px;

}

/* ========================================

      手機版

\======================================== */

@media (max-width: 768px) {

       header {

           padding: 20px;

       }

       main {

           padding: 0 14px;

           margin: 25px auto;

       }

       .info-grid {

           grid-template-columns: 1fr;

           gap: 18px;

       }

       .signature-grid,

       .refund-summary {

           grid-template-columns: 1fr;

       }

       .refund-form {

           grid-template-columns: 1fr;

       }

       .action-bar {

           align-items: flex-start;

           flex-direction: column;

       }

       .action-buttons {

           width: 100%;

       }

       .button {

           flex: 1;

           text-align: center;

       }

       .card {

           padding: 18px;

       }

}

/* ========================================

      A4 專業列印版面

\======================================== */

@page {

       size: A4 portrait;

       margin: 8mm;

}

@media print {

       body {

           background: white;

           color: #222;

           font-size: 10px;

       }

       header {

           background: white !important;

           color: #39101F !important;

           border-bottom: 2px solid #C4A46A;

           padding: 0 0 8px;

       }

       .logo {

           color: #641C32 !important;

           font-size: 23px;

       }

       .header-label {

           color: #39101F;

           font-size: 9px;

       }

       main {

           max-width: none;

           margin: 8px 0 0;

           padding: 0;

       }

       .no-print,

       .action-bar,

       .footer {

           display: none !important;

       }

       h1 {

           font-size: 20px;

           margin: 8px 0 4px;

       }

       .subtitle {

           margin-bottom: 10px;

       }

       .card {

           border: 1px solid #D8C9BD;

           padding: 10px 12px;

           margin-bottom: 9px;

           break-inside: avoid;

       }

       .card h2 {

           font-size: 13px;

           margin-bottom: 9px;

           padding-bottom: 7px;

       }

       .info-grid {

           gap: 8px 20px;

       }

       .info-item p {

           font-size: 9px;

           margin-bottom: 3px;

       }

       .info-item strong {

           font-size: 10px;

           line-height: 1.4;

       }

       table {

           min-width: 0;

           width: 100%;

       }

       th,

       td {

           padding: 7px 5px;

           font-size: 9px;

       }

       th {

           background: #39101F !important;

           color: white !important;

           -webkit-print-color-adjust: exact;

           print-color-adjust: exact;

       }

       .amount-box {

           max-width: 260px;

           margin-top: 12px;

       }

       .amount-row {

           padding: 5px 0;

       }

       .amount-total {

           margin-top: 6px;

           padding-top: 8px;

       }

       .amount-total strong {

           font-size: 17px;

       }

       .signature-grid {

           margin-top: 10px;

           gap: 18px;

       }

       .signature-item {

           min-height: 35px;

           padding-top: 8px;

           font-size: 9px;

       }

}

/* ========================================

      GUAMY 退款表單｜精品版面

\======================================== */

.refund-form {

       display: grid;

       grid-template-columns: minmax(170px, 0.8fr) minmax(190px, 0.9fr) minmax(280px, 1.5fr) auto;

       align-items: end;

       gap: 16px;

       width: 100%;

}

.refund-field {

       display: flex;

       flex-direction: column;

       min-width: 0;

       gap: 10px;

}

.refund-field label {

       display: block;

       min-height: 22px;

       margin: 0;

       color: #75665F;

       font-size: 14px;

       font-weight: 600;

}

.refund-form input[type="number"],

.refund-form select,
.refund-form textarea {

       box-sizing: border-box;

       width: 100%;

       height: 52px;

       min-height: 52px;

       padding: 13px 15px;

       border: 1px solid #E8DCD2;

       border-radius: 4px;

       background: #FFFFFF;

       color: #39101F;

       font-family: inherit;

       font-size: 15px;

       transition: border-color 0.25s, box-shadow 0.25s;

}

.refund-form select,
.refund-form textarea {

       resize: vertical;

       line-height: 24px;

}

.refund-form input:focus,

.refund-form select:focus,
.refund-form textarea:focus {

       outline: none;

       border-color: #8C4057;

       box-shadow: 0 0 0 3px rgba(140, 64, 87, 0.10);

}

.refund-submit {

       height: 52px;

       min-width: 110px;

       padding: 0 22px;

       border: none;

       border-radius: 4px;

       background: #641C32;

       color: #FFFFFF;

       font-size: 14px;

       font-weight: 600;

       cursor: pointer;

       transition: background 0.25s, transform 0.25s;

}

.refund-submit:hover {

       background: #8C4057;

       transform: translateY(-2px);

}

/* 手機版 */

@media (max-width: 768px) {

       .refund-form {

           grid-template-columns: 1fr;

           gap: 14px;

       }

       .refund-submit {

           width: 100%;

       }

}

</style>

</head>

<body>

<!-- ========================================

        品牌頁首

\======================================== -->

<header>

       <div class="logo">

           GUAMY.

       </div>

       <div class="header-label">

           ORDER & SHIPPING DOCUMENT

       </div>

</header>

<main>

<?php if ($error !== ''): ?>

       <div class="error">

           <?= e($error) ?>

       </div>

<?php else: ?>

       <?php if ($error !== ''): ?>

           <div class="error"><?= e($error) ?></div>

       <?php endif; ?>

       <!-- ========================================

            操作列

       \======================================== -->

       <div class="action-bar no-print">

           <a

               href="orders.php"

               class="button back-button"

           >

               ← 返回訂單列表

           </a>

           <div class="action-buttons">

               <button

                   type="button"

                   class="button print-button"

                   onclick="window.print()"

               >

                   <span>列印出貨單</span>

               </button>

           </div>

       </div>

       <!-- ========================================

            文件標題

       \======================================== -->

       <h1>訂單出貨單</h1>

       <p class="subtitle">

           GUAMY 精品女裝｜ORDER DETAILS & SHIPPING

       </p>

       <!-- ========================================

            訂單資訊

       \======================================== -->

       <section class="card">

           <h2>訂單資訊</h2>

           <div class="info-grid">

               <div class="info-item">

                   <p>訂單編號</p>

                   <strong>

                       <?= e($order['order_number']) ?>

                   </strong>

               </div>

               <div class="info-item">

                   <p>建立時間</p>

                   <strong>

                       <?= e($order['created_at']) ?>

                   </strong>

               </div>

               <div class="info-item">

                   <p>訂單狀態</p>

                   <strong>

                       <?= e(orderStatusText($order['order_status'])) ?>

                   </strong>

               </div>

               <div class="info-item">

                   <p>付款狀態</p>

                   <strong>

                       <?= e(paymentStatusText($order['payment_status'])) ?>

                   </strong>

               </div>

               <div class="info-item">

       <p>付款方式</p>

       <strong>

           <?php

           $paymentMethod = $order['payment_method'] ?? '';

           echo $paymentMethod === 'cod'

               ? '貨到付款（商品送達時付款）'

               : ($paymentMethod !== ''

                   ? htmlspecialchars($paymentMethod, ENT_QUOTES, 'UTF-8')

                   : '尚未設定');

           ?>

       </strong>

</div>

           </div>

       </section>

       <!-- ========================================

            顧客資料

       \======================================== -->

       <section class="card">

           <h2>收件人資料</h2>

           <div class="info-grid">

               <div class="info-item">

                   <p>顧客姓名</p>

                   <strong>

                       <?= e($order['customer_name']) ?>

                   </strong>

               </div>

               <div class="info-item">

                   <p>聯絡電話</p>

                   <strong>

                       <?= e($order['customer_phone']) ?>

                   </strong>

               </div>

               <div class="info-item">

                   <p>Email</p>

                   <strong>

                       <?= e($order['customer_email']) ?>

                   </strong>

               </div>

               <div class="info-item">

                   <p>配送方式</p>

                   <strong>

                       <?= e(shippingMethodText($order['shipping_method'])) ?>

                   </strong>

               </div>

               <div class="info-item">

                   <p>收件地址</p>

                   <strong>

                       <?= nl2br(e($order['shipping_address'])) ?>

                   </strong>

               </div>

               <div class="info-item">

                   <p>訂單備註</p>

                   <strong>

                       <?= nl2br(e($order['notes'] ?? '無')) ?>

                   </strong>

               </div>

           </div>

       </section>

       <!-- ========================================

            退款管理：部分退款／全額退款

       \======================================== -->

       <section class="card">

           <h2>退款管理</h2>

           <?php if ($refundSuccess !== ''): ?>

               <div class="refund-success"><?= e($refundSuccess) ?></div>

           <?php endif; ?>

           <div class="refund-summary">

               <div class="refund-stat">

                   <span>訂單總金額</span>

                   <strong><?= money($totalAmount ?: $order['total_amount']) ?></strong>

               </div>

               <div class="refund-stat">

                   <span>累計已退款</span>

                   <strong><?= money($totalRefunded) ?></strong>

               </div>

               <div class="refund-stat">

                   <span>剩餘可退款</span>

                   <strong><?= money($remainingRefund) ?></strong>

               </div>

           </div>

           <?php if (in_array(($order['payment_status'] ?? ''), ['paid', 'partially_refunded'], true) && $remainingRefund > 0): ?>

               <form method="POST" class="refund-form" onsubmit="return confirm('確定要建立這筆退款紀錄嗎？此操作會立即更新付款狀態。');">

                   <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">

<div class="refund-field refund-amount-field">

       <label for="refund_amount">本次退款金額（NT$）</label>

       <input

           type="number"

           id="refund_amount"

           name="refund_amount"

           min="0.01"

           max="<?= e(number_format($remainingRefund, 2, '.', '')) ?>"

           step="0.01"

           placeholder="最多 <?= e(number_format($remainingRefund, 2)) ?>"

           required

       >

</div>

<div class="refund-field refund-method-field">
       <label for="refund_method">退款方式</label>
       <select id="refund_method" name="refund_method" required>
           <option value="">請選擇退款方式</option>
           <option value="bank_transfer">銀行轉帳</option>
           <option value="original_payment">原付款方式</option>
           <option value="cash">現金退款</option>
       </select>
</div>

<div class="refund-field refund-reason-field">

       <label for="refund_reason">退款原因</label>

       <textarea

           id="refund_reason"

           name="refund_reason"

           maxlength="2000"

           placeholder="請填寫退款原因"

           required

       ></textarea>

</div>

<button

       type="submit"

       name="submit_refund"

       value="1"

       class="refund-submit"

>

       建立退款

</button>

</form>

               <p class="subtitle" style="margin:14px 0 0;">可輸入部分金額；若本次退款補足剩餘金額，系統會自動標記為全額退款。</p>

           <?php elseif ($remainingRefund <= 0): ?>

               <p class="timeline-empty">此訂單已完成全額退款，無法再次退款。</p>

           <?php else: ?>

               <p class="timeline-empty">目前付款狀態不是「已付款」，因此暫不開放退款。</p>

           <?php endif; ?>

           <h2 style="margin-top:30px;">退款紀錄</h2>

           <?php if (!empty($refundRecords)): ?>

               <div class="table-wrap">

                   <table class="refund-history">

                       <thead>

                           <tr>

                               <th>退款時間</th>

                               <th>退款金額</th>

                               <th>退款原因</th>

                               <th>操作人員</th>

                           </tr>

                       </thead>

                       <tbody>

                           <?php foreach ($refundRecords as $refundRecord): ?>

                               <tr>

                                   <td><?= e($refundRecord['refunded_at'] ?? $refundRecord['created_at'] ?? '') ?></td>

                                   <td class="price"><?= money($refundRecord['refund_amount']) ?></td>

                                   <td><?= nl2br(e($refundRecord['refund_reason'])) ?></td>

                                   <td><?= e($refundRecord['refunded_by']) ?></td>

                               </tr>

                           <?php endforeach; ?>

                       </tbody>

                   </table>

               </div>

           <?php else: ?>

               <p class="timeline-empty">目前沒有退款紀錄。</p>

           <?php endif; ?>

       </section>

       <!-- ========================================

            商品明細

       \======================================== -->

       <section class="card">

           <h2>商品明細</h2>

           <div class="table-wrap">

               <table>

                   <thead>

                       <tr>

                           <th>商品編號</th>

                           <th>商品名稱</th>

                           <th>尺寸</th>

                           <th>顏色</th>

                           <th>單價</th>

                           <th>數量</th>

                           <th>小計</th>

                       </tr>

                   </thead>

                   <tbody>

                   <?php if (empty($items)): ?>

                       <tr>

                           <td colspan="7" class="empty">

                               此訂單沒有商品明細

                           </td>

                       </tr>

                   <?php else: ?>

                       <?php foreach ($items as $item): ?>

                           <tr>

                               <td>

                                   <?= e($item['product_id']) ?>

                               </td>

                               <td>

                                   <?= e($item['product_name']) ?>

                               </td>

                               <td>

                                   <?= e($item['selected_size']) ?>

                               </td>

                               <td>

                                   <?= e($item['selected_color']) ?>

                               </td>

                               <td class="price">

                                   <?= money($item['unit_price']) ?>

                               </td>

                               <td>

                                   <?= e($item['quantity']) ?>

                               </td>

                               <td class="price">

                                   <?= money($item['subtotal']) ?>

                               </td>

                           </tr>

                       <?php endforeach; ?>

                   <?php endif; ?>

                   </tbody>

               </table>

           </div>

           <!-- ========================================

                金額統計

           \======================================== -->

           <div class="amount-box">

               <div class="amount-row">

                   <span>商品總數量</span>

                   <strong>

                       <?= number_format($totalQuantity) ?> 件

                   </strong>

               </div>

               <div class="amount-row">

                   <span>商品小計</span>

                   <strong>

                       <?= money($itemsSubtotal) ?>

                   </strong>

               </div>

               <div class="amount-row">

                   <span>運費</span>

                   <strong>

                       <?= money($shippingFee) ?>

                   </strong>

               </div>

               <div class="amount-total">

                   <span>訂單總金額</span>

                   <strong>

                       <?= money($totalAmount) ?>

                   </strong>

               </div>

           </div>

       </section>

       <!-- ========================================

            出貨及簽收資訊

       \======================================== -->

       <section class="card">

<h2>出貨及簽收紀錄</h2>

<?php if (!empty($shipment)): ?>

       <div class="info-grid" style="margin: 24px 0;">

           <div class="info-item">

               <p>物流公司</p>

               <strong><?= e($shipment['carrier_name'] ?? '尚未設定') ?></strong>

           </div>

           <div class="info-item">

               <p>出貨人員</p>

               <strong><?= e($shipment['shipped_by'] ?? '尚未設定') ?></strong>

           </div>

           <div class="info-item">

               <p>物流追蹤單號</p>

               <strong><?= e($shipment['tracking_number'] ?? '尚未設定') ?></strong>

           </div>

           <div class="info-item">

               <p>物流狀態</p>

               <strong>

       <?= e([

           'pending' => '待出貨',

           'shipped' => '已出貨',

           'in_transit' => '配送中',

           'delivered' => '已送達',

           'returned' => '退回',

           'cancelled' => '已取消'

       ][$shipment['shipment_status'] ?? 'pending'] ?? ($shipment['shipment_status'] ?? '待出貨')) ?>

</strong>

           </div>

           <div class="info-item">

               <p>出貨時間</p>

               <strong><?= e($shipment['shipped_at'] ?? '尚未出貨') ?></strong>

           </div>

           <div class="info-item">

               <p>送達時間</p>

               <strong><?= e($shipment['delivered_at'] ?? '尚未送達') ?></strong>

           </div>

           <div class="info-item">

               <p>物流查詢</p>

               <strong>

                   <?php

                   $trackingUrl = $shipment['tracking_url'] ?? '';

                   $validTrackingUrl = filter_var($trackingUrl, FILTER_VALIDATE_URL);

                   $scheme = strtolower((string) parse_url($trackingUrl, PHP_URL_SCHEME));

                   ?>

                   <?php if ($validTrackingUrl && in_array($scheme, ['http', 'https'], true)): ?>

                       <a href="<?= e($trackingUrl) ?>" target="_blank" rel="noopener noreferrer">

                           前往物流查詢

                       </a>

                   <?php else: ?>

                       尚未設定查詢網址

                   <?php endif; ?>

               </strong>

           </div>

       </div>

<?php else: ?>

       <p class="empty">目前尚未建立物流資料。</p>

<?php endif; ?>

<!-- ========================================

        物流狀態歷程時間軸

\======================================== -->

<h2>物流狀態歷程</h2>

<?php if (!empty($shipmentLogs)): ?>

       <div class="timeline">

           <?php foreach ($shipmentLogs as $log): ?>

               <?php

$historyLabels = [

       'pending' => '待出貨',

       'shipped' => '已出貨',

       'in_transit' => '配送中',

       'delivered' => '已送達',

       'exception' => '配送異常',

       'returned' => '退回',

       'cancelled' => '已取消'

];

                   $historyStatus = $log['shipment_status'] ?? '';

                   $historyText = $historyLabels[$historyStatus]

                       ?? $historyStatus;

               ?>

               <div class="timeline-item">

                   <strong>

                       <?= e($historyText) ?>

                   </strong>

                   <p>

                       <?= e($log['status_note'] ?? '物流狀態更新') ?>

                   </p>

                   <p>

                       操作人員：

                       <?= e($log['changed_by'] ?: '未記錄') ?>

                   </p>

                   <p>

                       更新時間：

                       <?= e($log['created_at'] ?? '') ?>

                   </p>

               </div>

           <?php endforeach; ?>

       </div>

<?php else: ?>

       <p class="timeline-empty">

           目前尚無物流狀態歷程紀錄。

       </p>

<?php endif; ?>

<div class="signature-grid">

               <div class="signature-item">

                   出貨日期：＿＿＿＿年＿＿月＿＿日

               </div>

               <div class="signature-item">

                   經手人員：＿＿＿＿＿＿＿＿

               </div>

               <div class="signature-item">

                   收件人簽名：＿＿＿＿＿＿＿＿

               </div>

               <div class="signature-item">

                   簽收日期：＿＿＿＿年＿＿月＿＿日

               </div>

           </div>

       </section>

<?php endif; ?>

</main>

<footer class="footer">

       © 2026 GUAMY. ORDER MANAGEMENT SYSTEM.

</footer>

</body>

</html>
