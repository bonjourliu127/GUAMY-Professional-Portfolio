<?php
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../backend/config/database.php';
function e($value): string { return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8'); }
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;
$offset = ($page - 1) * $perPage;
$total = (int)$pdo->query('SELECT COUNT(*) FROM admin_activity_logs')->fetchColumn();
$stmt = $pdo->prepare('SELECT admin_username, action, entity_type, entity_id, details_json, ip_address, created_at FROM admin_activity_logs ORDER BY id DESC LIMIT ? OFFSET ?');
$stmt->bindValue(1, $perPage, PDO::PARAM_INT);
$stmt->bindValue(2, $offset, PDO::PARAM_INT);
$stmt->execute();
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html><html lang="zh-Hant"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>GUAMY｜操作紀錄</title>
<style>:root{--wine:#641c32;--dark:#39101f;--cream:#f8f5f0;--line:#e8ddd3;--muted:#81777a}*{box-sizing:border-box}body{margin:0;background:var(--cream);font:14px/1.6 -apple-system,BlinkMacSystemFont,"Noto Sans TC",sans-serif;color:#292326}header{background:var(--dark);color:white;padding:18px 5%;display:flex;justify-content:space-between}header a{color:#f0dfc1;text-decoration:none;margin-left:16px}.wrap{width:min(1200px,92%);margin:35px auto}.card{background:white;border:1px solid var(--line);padding:22px;overflow:auto}table{width:100%;border-collapse:collapse;min-width:900px}th,td{text-align:left;padding:12px;border-bottom:1px solid var(--line);vertical-align:top}th{color:var(--wine)}code{white-space:pre-wrap;overflow-wrap:anywhere;color:#55494c}.pager{display:flex;justify-content:space-between;padding:16px 0;color:var(--muted)}a{color:var(--wine)}</style></head><body>
<header><strong>GUAMY｜營運後台</strong><nav><a href="dashboard.php">儀表板</a><a href="inventory.php">庫存</a><a href="products.php">商品</a><a href="orders.php">訂單</a><a href="logout.php">登出</a></nav></header>
<main class="wrap"><h1>管理操作紀錄</h1><p>保留訂單狀態、物流、退款與庫存調整的管理者操作摘要。</p><section class="card"><table><thead><tr><th>時間</th><th>管理員</th><th>操作</th><th>對象</th><th>摘要</th><th>來源 IP</th></tr></thead><tbody>
<?php foreach ($logs as $log): ?><tr><td><?= e($log['created_at']) ?></td><td><?= e($log['admin_username']) ?></td><td><?= e($log['action']) ?></td><td><?= e($log['entity_type']) ?> #<?= e($log['entity_id']) ?></td><td><code><?= e($log['details_json']) ?></code></td><td><?= e($log['ip_address']) ?></td></tr><?php endforeach; ?>
</tbody></table><div class="pager"><span>共 <?= number_format($total) ?> 筆</span><span><?php if ($page > 1): ?><a href="?page=<?= $page - 1 ?>">← 上一頁</a><?php endif; ?>　<?php if ($offset + $perPage < $total): ?><a href="?page=<?= $page + 1 ?>">下一頁 →</a><?php endif; ?></span></div></section></main></body></html>
