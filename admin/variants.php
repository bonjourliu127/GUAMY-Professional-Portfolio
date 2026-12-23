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
<style>
:root{--wine:#641c32;--dark:#39101f;--cream:#f8f5f0;--line:#e8ddd3;--muted:#81777a;--gold:#c4a46a;--control-height:44px}
*{box-sizing:border-box}
body{margin:0;background:var(--cream);font:15px/1.55 -apple-system,BlinkMacSystemFont,"Noto Sans TC",sans-serif;color:#292326}
header{background:var(--dark);color:#fff;padding:17px max(4%,calc((100% - 1320px)/2));display:flex;align-items:center;justify-content:space-between;gap:24px}
header strong{font-size:17px;white-space:nowrap}
header nav{display:flex;align-items:center;justify-content:flex-end;gap:clamp(10px,1.5vw,22px);flex-wrap:wrap}
header a{color:#f0dfc1;text-decoration:none;font-weight:600}
header a:hover,header a:focus-visible{color:#fff;text-decoration:underline;text-underline-offset:5px}
.wrap{width:min(1320px,92%);margin:clamp(24px,4vw,48px) auto}
.page-heading{margin-bottom:24px}
h1{margin:0 0 8px;color:var(--wine);font-size:clamp(28px,3vw,38px);line-height:1.2}
.intro{margin:0;color:#5b5154;font-size:16px}
.card{background:#fff;border:1px solid var(--line);border-radius:8px;padding:clamp(18px,2.3vw,30px);margin:18px 0;box-shadow:0 5px 18px rgb(57 16 31 / 4%)}
.card h2{margin:0 0 20px;color:#33292d;font-size:23px}
.grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px 18px}
.grid label{display:grid;gap:7px;font-weight:600}
input,select,button{font:inherit}
.grid input,.grid select,.variant-table input,.variant-table select{width:100%;height:var(--control-height);min-width:0;padding:0 12px;border:1px solid #d9cbbf;border-radius:5px;background:#fff;color:#292326;line-height:1.25}
input::placeholder{color:#968b8d;opacity:1}
input:focus,select:focus{outline:3px solid rgb(196 164 106 / 28%);outline-offset:1px;border-color:var(--gold)}
button{min-height:var(--control-height);background:var(--wine);color:#fff;border:1px solid var(--wine);border-radius:5px;padding:0 18px;font-weight:700;cursor:pointer;white-space:nowrap}
button:hover{background:#4f1528}
button:focus-visible{outline:3px solid var(--gold);outline-offset:2px}
.create-actions{margin:18px 0 0}
.note{background:#f4efe5;border-left:4px solid var(--gold);padding:14px 16px;margin:18px 0;color:#51464a}
.flash{padding:12px 15px;border-radius:5px;margin:14px 0}
.error{color:#842323;background:#fff0ef;border:1px solid #f0c6c3}
.success{color:#205b39;background:#eef8f0;border:1px solid #bfe0c7}
.table-scroll{overflow-x:auto;border:1px solid var(--line);border-radius:6px;overscroll-behavior-inline:contain}
.variant-table{width:100%;min-width:1120px;table-layout:fixed;border-collapse:separate;border-spacing:0}
.variant-table th,.variant-table td{padding:12px 10px;border-bottom:1px solid var(--line);text-align:left;vertical-align:middle}
.variant-table th{height:54px;background:#fbf8f4;color:var(--wine);font-size:13px;white-space:nowrap}
.variant-table tbody tr:last-child td{border-bottom:0}
.variant-table tbody tr:hover{background:#fdfbf8}
.variant-table th:nth-child(1){width:19%}.variant-table th:nth-child(2){width:14%}.variant-table th:nth-child(3){width:9%}.variant-table th:nth-child(4){width:11%}.variant-table th:nth-child(5){width:8%}.variant-table th:nth-child(6){width:12%}.variant-table th:nth-child(7){width:9%}.variant-table th:nth-child(8){width:18%}
.product-cell{font-weight:600;line-height:1.45;overflow-wrap:anywhere}
.variant-table input[type=number]{font-variant-numeric:tabular-nums}
.row-actions{display:flex;align-items:center;gap:8px;min-width:0}
.row-actions input{flex:1 1 auto}
.row-actions button{flex:0 0 auto;padding:0 13px}
.empty-state{padding:24px;text-align:center;color:var(--muted)}
@media(max-width:850px){header{align-items:flex-start;flex-direction:column;gap:12px}header nav{justify-content:flex-start}.grid{grid-template-columns:repeat(2,minmax(0,1fr))}.wrap{width:min(100% - 28px,1320px)}}
@media(max-width:520px){.grid{grid-template-columns:1fr}.card{padding:18px}.card h2{font-size:21px}.intro{font-size:15px}}
</style></head><body>
<header><strong>GUAMY｜營運後台</strong><nav aria-label="管理導覽"><a href="dashboard.php">儀表板</a><a href="products.php">商品</a><a href="variants.php" aria-current="page">規格 SKU</a><a href="inventory.php">庫存</a><a href="orders.php">訂單</a><a href="shipments.php">物流</a><a href="refunds.php">退款</a><a href="activity.php">操作紀錄</a><a href="logout.php">登出</a></nav></header>
<main class="wrap"><div class="page-heading"><h1>商品規格與 SKU 庫存</h1><p class="intro">每個尺寸／顏色組合使用獨立 SKU、庫存與可選價格。</p></div><div class="note">新增第一筆規格後，該商品下單會改以規格庫存為準。請先盤點並逐項輸入各組合實際數量；原商品總庫存不會自動分配，防止重複計算。</div><?php if($error): ?><p class="flash error" role="alert"><?=e($error)?></p><?php endif;?><?php if($success): ?><p class="flash success" role="status"><?=e($success)?></p><?php endif;?>
<section class="card"><h2>新增規格</h2><form method="post"><input type="hidden" name="csrf_token" value="<?=e($_SESSION['csrf_token'])?>"><div class="grid"><label>商品<select name="product_id" required><?php foreach($products as $product): ?><option value="<?= (int)$product['id']?>"><?=e($product['sku'].'｜'.$product['product_name'])?></option><?php endforeach;?></select></label><label>SKU<input name="sku" maxlength="100" required></label><label>尺寸<input name="size" maxlength="60" required placeholder="S、M、L"></label><label>顏色<input name="color" maxlength="100" required placeholder="酒紅"></label><label>庫存<input name="stock" type="number" min="0" required value="0"></label><label>規格價格（選填）<input name="price_override" type="number" min="0" step="0.01" placeholder="沿用商品價格"></label></div><p class="create-actions"><button>建立商品規格</button></p></form></section>
<section class="card"><h2>現有規格</h2><div class="table-scroll"><table class="variant-table"><thead><tr><th scope="col">商品</th><th scope="col">SKU</th><th scope="col">尺寸</th><th scope="col">顏色</th><th scope="col">庫存</th><th scope="col">價格覆寫</th><th scope="col">狀態</th><th scope="col">調整原因／儲存</th></tr></thead><tbody><?php if (!$variants): ?><tr><td class="empty-state" colspan="8">目前尚無商品規格</td></tr><?php else: foreach($variants as $variant): $formId = 'variant-form-' . (int)$variant['id']; ?><tr><td class="product-cell"><form id="<?=e($formId)?>" method="post"></form><input form="<?=e($formId)?>" type="hidden" name="csrf_token" value="<?=e($_SESSION['csrf_token'])?>"><input form="<?=e($formId)?>" type="hidden" name="variant_id" value="<?=(int)$variant['id']?>"><input form="<?=e($formId)?>" type="hidden" name="product_id" value="<?=(int)$variant['product_id']?>"><?=e($variant['product_sku'].'｜'.$variant['product_name'])?></td><td><input aria-label="SKU：<?=e($variant['product_name'])?>" form="<?=e($formId)?>" name="sku" value="<?=e($variant['sku'])?>" required></td><td><input aria-label="尺寸：<?=e($variant['product_name'])?>" form="<?=e($formId)?>" name="size" value="<?=e($variant['size'])?>" required></td><td><input aria-label="顏色：<?=e($variant['product_name'])?>" form="<?=e($formId)?>" name="color" value="<?=e($variant['color'])?>" required></td><td><input aria-label="庫存：<?=e($variant['product_name'])?>" form="<?=e($formId)?>" name="stock" type="number" min="0" value="<?=(int)$variant['stock']?>" required></td><td><input aria-label="價格覆寫：<?=e($variant['product_name'])?>" form="<?=e($formId)?>" name="price_override" type="number" min="0" step="0.01" value="<?=e($variant['price_override'])?>"></td><td><select aria-label="狀態：<?=e($variant['product_name'])?>" form="<?=e($formId)?>" name="status"><option value="active" <?=$variant['status']==='active'?'selected':''?>>啟用</option><option value="inactive" <?=$variant['status']==='inactive'?'selected':''?>>停用</option></select></td><td><div class="row-actions"><input aria-label="庫存調整原因：<?=e($variant['product_name'])?>" form="<?=e($formId)?>" name="reason" maxlength="500" placeholder="庫存調整原因"><button aria-label="儲存：<?=e($variant['product_name'])?>" form="<?=e($formId)?>">儲存</button></div></td></tr><?php endforeach; endif; ?></tbody></table></div></section></main></body></html>
