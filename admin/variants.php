<?php
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../backend/config/database.php';
require_once __DIR__ . '/../backend/lib/operations.php';

function e($value): string { return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8'); }
function optionNames($raw): array {
    $values = json_decode((string)$raw, true);
    if (!is_array($values)) $values = array_filter(array_map('trim', explode(',', (string)$raw)));
    $result = [];
    foreach ($values as $value) {
        if (is_array($value)) $value = $value['name'] ?? $value['value'] ?? $value['size'] ?? '';
        if (is_scalar($value) && trim((string)$value) !== '') $result[] = trim((string)$value);
    }
    return $result;
}

if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$error = '';
$success = '';
$products = $pdo->query("SELECT id, sku, product_name, colors, sizes FROM products WHERE status = 'active' ORDER BY product_name")->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403); exit('安全驗證失敗，請重新整理頁面。');
    }
    $variantId = (int)($_POST['variant_id'] ?? 0);
    $productId = (int)($_POST['product_id'] ?? 0);
    $sku = trim((string)($_POST['sku'] ?? ''));
    $size = trim((string)($_POST['size'] ?? ''));
    $color = trim((string)($_POST['color'] ?? ''));
    $stock = filter_var($_POST['stock'] ?? null, FILTER_VALIDATE_INT);
    $priceRaw = trim((string)($_POST['price_override'] ?? ''));
    $priceOverride = $priceRaw === '' ? null : (is_numeric($priceRaw) ? (float)$priceRaw : false);
    $status = (string)($_POST['status'] ?? 'active');
    $reason = trim((string)($_POST['reason'] ?? ''));

    if ($productId < 1 || $sku === '' || $size === '' || $color === '' || $stock === false || $stock < 0 || $priceOverride === false || ($priceOverride !== null && $priceOverride < 0) || !in_array($status, ['active', 'inactive'], true) || mb_strlen($reason) > 500) {
        $error = '請輸入有效的貨號、規格、庫存與價格。';
    } else {
        try {
            $pdo->beginTransaction();
            $productStmt = $pdo->prepare('SELECT id, colors, sizes, stock FROM products WHERE id = ? AND status = \'active\' FOR UPDATE');
            $productStmt->execute([$productId]);
            $product = $productStmt->fetch(PDO::FETCH_ASSOC);
            if (!$product) throw new RuntimeException('找不到上架中的商品。');
            if (!in_array($size, optionNames($product['sizes']), true) || !in_array($color, optionNames($product['colors']), true)) {
                throw new RuntimeException('尺寸或顏色必須先在商品資料中設定。');
            }

            if ($variantId > 0) {
                $lock = $pdo->prepare('SELECT id, stock FROM product_variants WHERE id = ? AND product_id = ? FOR UPDATE');
                $lock->execute([$variantId, $productId]);
                $oldVariant = $lock->fetch(PDO::FETCH_ASSOC);
                if (!$oldVariant) throw new RuntimeException('找不到此商品規格。');
                $oldStock = (int)$oldVariant['stock'];
                $save = $pdo->prepare('UPDATE product_variants SET sku = ?, size = ?, color = ?, stock = ?, price_override = ?, status = ? WHERE id = ? AND product_id = ?');
                $save->execute([$sku, $size, $color, $stock, $priceOverride, $status, $variantId, $productId]);
                $delta = (int)$stock - $oldStock;
                if ($delta !== 0) {
                    if ($reason === '') throw new RuntimeException('調整 SKU 庫存時請填寫原因。');
                    recordInventoryMovement($pdo, $productId, $delta, 'adjustment', 'variant', $variantId, (string)($_SESSION['admin_username'] ?? 'admin'), $variantId, $reason);
                }
                recordAdminActivity($pdo, 'variant.update', 'variant', $variantId, ['sku' => $sku, 'from_stock' => $oldStock, 'to_stock' => (int)$stock]);
                $success = '商品規格已更新。';
            } else {
                $existingVariants = $pdo->prepare("SELECT COUNT(*) FROM product_variants WHERE product_id = ? AND status = 'active'");
                $existingVariants->execute([$productId]);
                $isFirstActiveVariant = (int)$existingVariants->fetchColumn() === 0;
                $save = $pdo->prepare('INSERT INTO product_variants (product_id, sku, size, color, stock, price_override) VALUES (?, ?, ?, ?, ?, ?)');
                $save->execute([$productId, $sku, $size, $color, $stock, $priceOverride]);
                $newId = (int)$pdo->lastInsertId();
                if ((int)$stock > 0) recordInventoryMovement($pdo, $productId, (int)$stock, 'opening', 'variant', $newId, (string)($_SESSION['admin_username'] ?? 'admin'), $newId, 'Initial SKU stock');
                if ($isFirstActiveVariant && (int)$product['stock'] > 0) {
                    $legacyStock = (int)$product['stock'];
                    $clearLegacy = $pdo->prepare('UPDATE products SET stock = 0 WHERE id = ?');
                    $clearLegacy->execute([$productId]);
                    recordInventoryMovement($pdo, $productId, -$legacyStock, 'variant_conversion', 'variant', $newId, (string)($_SESSION['admin_username'] ?? 'admin'), null, 'Moved legacy product stock into SKU-managed inventory; verify SKU opening counts');
                }
                recordAdminActivity($pdo, 'variant.create', 'variant', $newId, ['sku' => $sku, 'size' => $size, 'color' => $color, 'stock' => (int)$stock]);
                $success = '商品規格已新增。此商品下單將改用規格庫存。';
            }
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $exception instanceof RuntimeException ? $exception->getMessage() : '規格儲存失敗，請確認 SKU 與規格沒有重複。';
            error_log($exception->getMessage());
        }
    }
}

$variants = $pdo->query("SELECT v.*, p.sku AS product_sku, p.product_name FROM product_variants v INNER JOIN products p ON p.id = v.product_id WHERE p.status = 'active' ORDER BY p.product_name, v.size, v.color")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html><html lang="zh-Hant"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>GUAMY｜商品規格庫存</title>
<style>:root{--wine:#641c32;--dark:#39101f;--cream:#f8f5f0;--line:#e8ddd3;--muted:#81777a}*{box-sizing:border-box}body{margin:0;background:var(--cream);font:14px/1.6 -apple-system,BlinkMacSystemFont,"Noto Sans TC",sans-serif;color:#292326}header{background:var(--dark);color:white;padding:18px 5%;display:flex;justify-content:space-between}header a{color:#f0dfc1;text-decoration:none;margin-left:16px}.wrap{width:min(1200px,92%);margin:35px auto}.card{background:white;border:1px solid var(--line);padding:22px;margin:18px 0;overflow:auto}.grid{display:grid;grid-template-columns:repeat(3,minmax(150px,1fr));gap:12px}.grid label{display:grid;gap:5px}.grid input,.grid select{padding:10px;border:1px solid var(--line)}button{background:var(--wine);color:white;border:0;padding:10px 16px;cursor:pointer}table{width:100%;border-collapse:collapse;min-width:760px}th,td{text-align:left;padding:11px;border-bottom:1px solid var(--line)}th{color:var(--wine)}.note{background:#f4efe5;padding:12px;margin:12px 0}.error{color:#a23636}.success{color:#24613e}@media(max-width:700px){.grid{grid-template-columns:1fr 1fr}header{display:block}header nav{margin-top:10px}}</style></head><body>
<header><strong>GUAMY｜營運後台</strong><nav><a href="dashboard.php">儀表板</a><a href="products.php">商品</a><a href="inventory.php">庫存</a><a href="orders.php">訂單</a><a href="activity.php">操作紀錄</a><a href="logout.php">登出</a></nav></header>
<main class="wrap"><h1>商品規格與 SKU 庫存</h1><p>每個尺寸／顏色組合使用獨立 SKU、庫存與可選價格。</p><div class="note">新增第一筆規格後，該商品下單會改以規格庫存為準。請先盤點並逐項輸入各組合實際數量；原商品總庫存不會自動分配，防止重複計算。</div><?php if($error): ?><p class="error"><?=e($error)?></p><?php endif;?><?php if($success): ?><p class="success"><?=e($success)?></p><?php endif;?>
<section class="card"><h2>新增規格</h2><form method="post"><input type="hidden" name="csrf_token" value="<?=e($_SESSION['csrf_token'])?>"><div class="grid"><label>商品<select name="product_id" required><?php foreach($products as $product): ?><option value="<?= (int)$product['id']?>"><?=e($product['sku'].'｜'.$product['product_name'])?></option><?php endforeach;?></select></label><label>SKU<input name="sku" maxlength="100" required></label><label>尺寸<input name="size" maxlength="60" required placeholder="S、M、L"></label><label>顏色<input name="color" maxlength="100" required placeholder="酒紅"></label><label>庫存<input name="stock" type="number" min="0" required value="0"></label><label>規格價格（選填）<input name="price_override" type="number" min="0" step="0.01" placeholder="沿用商品價格"></label></div><p><button>建立商品規格</button></p></form></section>
<section class="card"><h2>現有規格</h2><table><thead><tr><th>商品</th><th>SKU</th><th>尺寸</th><th>顏色</th><th>庫存</th><th>價格覆寫</th><th>狀態</th><th>調整原因／儲存</th></tr></thead><tbody><?php foreach($variants as $variant): $formId = 'variant-form-' . (int)$variant['id']; ?><tr><td><form id="<?=e($formId)?>" method="post"></form><input form="<?=e($formId)?>" type="hidden" name="csrf_token" value="<?=e($_SESSION['csrf_token'])?>"><input form="<?=e($formId)?>" type="hidden" name="variant_id" value="<?=(int)$variant['id']?>"><input form="<?=e($formId)?>" type="hidden" name="product_id" value="<?=(int)$variant['product_id']?>"><?=e($variant['product_sku'].'｜'.$variant['product_name'])?></td><td><input form="<?=e($formId)?>" name="sku" value="<?=e($variant['sku'])?>" required></td><td><input form="<?=e($formId)?>" name="size" value="<?=e($variant['size'])?>" required></td><td><input form="<?=e($formId)?>" name="color" value="<?=e($variant['color'])?>" required></td><td><input form="<?=e($formId)?>" name="stock" type="number" min="0" value="<?=(int)$variant['stock']?>" required></td><td><input form="<?=e($formId)?>" name="price_override" type="number" min="0" step="0.01" value="<?=e($variant['price_override'])?>"></td><td><select form="<?=e($formId)?>" name="status"><option value="active" <?=$variant['status']==='active'?'selected':''?>>啟用</option><option value="inactive" <?=$variant['status']==='inactive'?'selected':''?>>停用</option></select></td><td><input form="<?=e($formId)?>" name="reason" maxlength="500" placeholder="庫存調整原因"><button form="<?=e($formId)?>">更新</button></td></tr><?php endforeach;?></tbody></table></section></main></body></html>
