<?php
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../backend/config/database.php';
require_once __DIR__ . '/../backend/lib/operations.php';

function e($value): string { return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8'); }

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        exit('安全驗證失敗，請重新整理頁面。');
    }

    $productId = (int)($_POST['product_id'] ?? 0);
    $targetStock = filter_var($_POST['new_stock'] ?? null, FILTER_VALIDATE_INT);
    $reason = trim((string)($_POST['reason'] ?? ''));

    if ($productId < 1 || $targetStock === false || $targetStock < 0 || $reason === '' || mb_strlen($reason) > 500) {
        $error = '請輸入有效的盤點數量及調整原因。';
    } else {
        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('SELECT id, sku, product_name, stock FROM products WHERE id = ? FOR UPDATE');
            $stmt->execute([$productId]);
            $product = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$product) {
                throw new RuntimeException('找不到此商品。');
            }

            $oldStock = (int)$product['stock'];
            $delta = $targetStock - $oldStock;
            if ($delta === 0) {
                throw new RuntimeException('新庫存與目前數量相同，無需調整。');
            }

            $update = $pdo->prepare('UPDATE products SET stock = ? WHERE id = ?');
            $update->execute([$targetStock, $productId]);
            $movementId = recordInventoryMovement(
                $pdo,
                $productId,
                $delta,
                'adjustment',
                'manual',
                null,
                (string)($_SESSION['admin_username'] ?? 'admin')
            );
            $movementNote = $pdo->prepare('UPDATE inventory_movements SET note = ? WHERE id = ?');
            // The note is stored on the movement row in the same transaction.
            $movementNote->execute([$reason, $movementId]);
            recordAdminActivity($pdo, 'inventory.adjust', 'product', $productId, [
                'sku' => $product['sku'],
                'from' => $oldStock,
                'to' => (int)$targetStock,
                'delta' => $delta,
                'reason' => $reason,
            ]);
            $pdo->commit();
            $success = '庫存已更新，異動已寫入紀錄。';
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $exception instanceof RuntimeException
                ? $exception->getMessage()
                : '庫存更新失敗，請稍後再試。';
            error_log($exception->getMessage());
        }
    }
}

$keyword = trim((string)($_GET['q'] ?? ''));
$params = [];
$sql = "SELECT p.id, p.sku, p.product_name, p.stock, p.status FROM products p
        WHERE p.status <> 'deleted'
          AND NOT EXISTS (SELECT 1 FROM product_variants v WHERE v.product_id = p.id AND v.status = 'active')";
if ($keyword !== '') {
    $sql .= ' AND (p.sku LIKE ? OR p.product_name LIKE ?)';
    $params = ['%' . $keyword . '%', '%' . $keyword . '%'];
}
$sql .= ' ORDER BY p.stock ASC, p.product_name ASC LIMIT 200';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);

$movementStmt = $pdo->query(
    'SELECT m.id, m.product_id, p.sku, p.product_name, v.sku AS variant_sku,
            v.size AS variant_size, v.color AS variant_color, m.quantity_delta,
            m.movement_type, m.reference_type, m.reference_id, m.actor, m.note, m.created_at
     FROM inventory_movements m
     INNER JOIN products p ON p.id = m.product_id
     LEFT JOIN product_variants v ON v.id = m.variant_id
     ORDER BY m.id DESC LIMIT 50'
);
$movements = $movementStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>GUAMY｜庫存管理</title>
<style>
:root{--wine:#641c32;--dark:#39101f;--gold:#c4a46a;--cream:#f8f5f0;--line:#e8ddd3;--muted:#81777a}*{box-sizing:border-box}body{margin:0;background:var(--cream);color:#292326;font:14px/1.6 -apple-system,BlinkMacSystemFont,"Noto Sans TC",sans-serif}header{background:var(--dark);color:#fff;padding:18px max(5%,calc((100% - 1200px)/2));display:flex;justify-content:space-between;gap:20px;align-items:center}header a{color:#f0dfc1;text-decoration:none;margin-left:18px}.wrap{width:min(1200px,92%);margin:35px auto}.heading{display:flex;justify-content:space-between;gap:18px;align-items:end;margin-bottom:22px}.heading h1{margin:0;color:var(--wine)}.card{background:white;border:1px solid var(--line);padding:22px;margin:18px 0;overflow:auto}.notice{padding:12px 15px;margin:12px 0;background:#f4efe5;border-left:3px solid var(--gold)}.error{color:#8e2c2c}.success{color:#24613e}form.adjust{display:flex;align-items:center;gap:8px;min-width:450px}input{padding:9px;border:1px solid var(--line);border-radius:4px}button{background:var(--wine);color:white;border:0;padding:10px 14px;border-radius:4px;cursor:pointer}table{width:100%;border-collapse:collapse;min-width:700px}th,td{text-align:left;padding:11px;border-bottom:1px solid var(--line);vertical-align:top}th{color:var(--wine);white-space:nowrap}.delta.plus{color:#24613e}.delta.minus{color:#a23636}.search{display:flex;gap:8px}.muted{color:var(--muted);font-size:12px}
</style>
</head><body>
<header><strong>GUAMY｜營運後台</strong><nav><a href="dashboard.php">儀表板</a><a href="products.php">商品</a><a href="variants.php">規格 SKU</a><a href="orders.php">訂單</a><a href="shipments.php">物流</a><a href="refunds.php">退款</a><a href="activity.php">操作紀錄</a><a href="logout.php">登出</a></nav></header>
<main class="wrap">
<div class="heading"><div><h1>庫存管理</h1><div class="muted">每次盤點調整、銷售、取消回補與退貨入庫都會留下異動紀錄。</div></div><form class="search"><input name="q" value="<?= e($keyword) ?>" placeholder="搜尋貨號或商品"><button>搜尋</button></form></div>
<?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?><?php if ($success): ?><p class="success"><?= e($success) ?></p><?php endif; ?>
<div class="notice">此頁管理未設定規格 SKU 的商品庫存。已啟用尺寸／顏色 SKU 的商品請到「規格 SKU」頁盤點各規格；期初數量以升級當下建立，歷史異動無法回溯。</div>
<section class="card"><h2>目前庫存與盤點調整</h2><table><thead><tr><th>貨號</th><th>商品</th><th>狀態</th><th>目前庫存</th><th>盤點後數量</th><th>調整原因</th><th></th></tr></thead><tbody>
<?php foreach ($products as $product): ?><tr><td><?= e($product['sku']) ?></td><td><?= e($product['product_name']) ?></td><td><?= e(['active' => '上架中', 'inactive' => '已下架'][$product['status']] ?? $product['status']) ?></td><td><?= (int)$product['stock'] ?></td><td colspan="3"><form class="adjust" method="post"><input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>"><input type="hidden" name="product_id" value="<?= (int)$product['id'] ?>"><input type="number" min="0" name="new_stock" value="<?= (int)$product['stock'] ?>" required><input name="reason" maxlength="500" placeholder="盤點、瑕疵、進貨…" required><button>記錄調整</button></form></td></tr><?php endforeach; ?>
</tbody></table></section>
<section class="card"><h2>最近 50 筆庫存異動</h2><table><thead><tr><th>時間</th><th>貨號／商品</th><th>異動</th><th>類型</th><th>來源</th><th>操作人</th><th>原因</th></tr></thead><tbody>
<?php foreach ($movements as $movement): ?><tr><td><?= e($movement['created_at']) ?></td><td><?= e($movement['sku']) ?><br><?= e($movement['product_name']) ?><?php if($movement['variant_sku']): ?><br><span class="muted"><?= e($movement['variant_sku']) ?> · <?= e($movement['variant_size']) ?> / <?= e($movement['variant_color']) ?></span><?php endif; ?></td><td class="delta <?= (int)$movement['quantity_delta'] > 0 ? 'plus' : 'minus' ?>"><?= (int)$movement['quantity_delta'] > 0 ? '+' : '' ?><?= (int)$movement['quantity_delta'] ?></td><td><?= e($movement['movement_type']) ?></td><td><?= e($movement['reference_type']) ?> <?= e($movement['reference_id']) ?></td><td><?= e($movement['actor']) ?></td><td><?= e($movement['note']) ?></td></tr><?php endforeach; ?>
</tbody></table></section>
</main></body></html>
