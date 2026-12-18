<?php
require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/../backend/config/database.php';
require_once __DIR__ . '/../backend/lib/operations.php';

function e($value): string { return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8'); }
$roles = [
    'owner' => '擁有者（全部權限）',
    'manager' => '營運主管（營運模組）',
    'catalog' => '商品與庫存',
    'fulfillment' => '訂單與物流',
    'finance' => '訂單與退款',
];
$error = '';
$success = '';
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403); exit('安全驗證失敗，請重新整理頁面。');
    }
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'create') {
            $username = trim((string)($_POST['username'] ?? ''));
            $password = (string)($_POST['password'] ?? '');
            $role = (string)($_POST['role'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_.-]{3,100}$/', $username) || strlen($password) < 12 || !isset($roles[$role])) {
                throw new RuntimeException('帳號需為 3–100 個英數字或 . _ - 字元，密碼至少 12 字元，並選擇有效角色。');
            }
            $stmt = $pdo->prepare('INSERT INTO admin_users (username, password_hash, role) VALUES (?, ?, ?)');
            $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT), $role]);
            $newId = (int)$pdo->lastInsertId();
            recordAdminActivity($pdo, 'admin.create', 'admin_user', $newId, ['username' => $username, 'role' => $role]);
            $success = '管理員帳號已建立。請透過安全管道提供一次性密碼。';
        } elseif ($action === 'update') {
            $adminId = (int)($_POST['admin_id'] ?? 0);
            $role = (string)($_POST['role'] ?? '');
            $isActive = (int)($_POST['is_active'] ?? 0);
            if ($adminId < 1 || !isset($roles[$role]) || !in_array($isActive, [0, 1], true)) {
                throw new RuntimeException('管理員資料不正確。');
            }
            if ($adminId === (int)$_SESSION['admin_id'] && $isActive === 0) {
                throw new RuntimeException('不能停用目前登入中的管理員帳號。');
            }
            $stmt = $pdo->prepare('UPDATE admin_users SET role = ?, is_active = ? WHERE id = ?');
            $stmt->execute([$role, $isActive, $adminId]);
            recordAdminActivity($pdo, 'admin.update', 'admin_user', $adminId, ['role' => $role, 'is_active' => $isActive]);
            $success = '管理員權限已更新；對方重新登入後生效。';
        } else {
            throw new RuntimeException('不支援的管理員操作。');
        }
    } catch (Throwable $exception) {
        $error = $exception instanceof RuntimeException ? $exception->getMessage() : '管理員資料更新失敗，請確認帳號是否重複。';
        error_log($exception->getMessage());
    }
}

$admins = $pdo->query('SELECT id, username, role, is_active, last_login_at, created_at FROM admin_users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html><html lang="zh-Hant"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>GUAMY｜管理員帳號</title>
<style>:root{--wine:#641c32;--dark:#39101f;--cream:#f8f5f0;--line:#e8ddd3}*{box-sizing:border-box}body{margin:0;background:var(--cream);font:14px/1.6 -apple-system,BlinkMacSystemFont,"Noto Sans TC",sans-serif;color:#292326}header{background:var(--dark);color:white;padding:18px 5%;display:flex;justify-content:space-between}header a{color:#f0dfc1;text-decoration:none;margin-left:16px}.wrap{width:min(1100px,92%);margin:35px auto}.card{background:white;border:1px solid var(--line);padding:22px;margin:18px 0;overflow:auto}.grid{display:grid;grid-template-columns:repeat(4,1fr);gap:12px}.grid label{display:grid;gap:5px}input,select{padding:9px;border:1px solid var(--line)}button{background:var(--wine);color:white;border:0;padding:10px 14px;cursor:pointer}table{width:100%;border-collapse:collapse;min-width:700px}th,td{text-align:left;padding:11px;border-bottom:1px solid var(--line)}th{color:var(--wine)}.error{color:#a23636}.success{color:#24613e}.inline{display:flex;gap:6px}.note{background:#f4efe5;padding:12px}@media(max-width:700px){.grid{grid-template-columns:1fr 1fr}}</style></head><body>
<header><strong>GUAMY｜營運後台</strong><nav><a href="dashboard.php">儀表板</a><a href="activity.php">操作紀錄</a><a href="logout.php">登出</a></nav></header>
<main class="wrap"><h1>管理員帳號與角色</h1><p class="note">只有擁有者可管理帳號。角色採最小權限；權限更新會在下一次登入後生效。</p><?php if($error): ?><p class="error"><?=e($error)?></p><?php endif;?><?php if($success): ?><p class="success"><?=e($success)?></p><?php endif;?>
<section class="card"><h2>新增管理員</h2><form method="post"><input type="hidden" name="csrf_token" value="<?=e($_SESSION['csrf_token'])?>"><input type="hidden" name="action" value="create"><div class="grid"><label>帳號<input name="username" required minlength="3" maxlength="100" autocomplete="off"></label><label>初始密碼<input name="password" type="password" required minlength="12" autocomplete="new-password"></label><label>角色<select name="role" required><?php foreach($roles as $key=>$label): ?><option value="<?=e($key)?>"><?=e($label)?></option><?php endforeach;?></select></label><div><button>建立帳號</button></div></div></form></section>
<section class="card"><h2>現有管理員</h2><table><thead><tr><th>帳號</th><th>角色</th><th>狀態</th><th>上次登入</th><th>建立時間</th><th>更新</th></tr></thead><tbody><?php foreach($admins as $admin): $formId = 'admin-form-' . (int)$admin['id']; ?><tr><td><form id="<?=e($formId)?>" method="post"></form><input form="<?=e($formId)?>" type="hidden" name="csrf_token" value="<?=e($_SESSION['csrf_token'])?>"><input form="<?=e($formId)?>" type="hidden" name="action" value="update"><input form="<?=e($formId)?>" type="hidden" name="admin_id" value="<?=(int)$admin['id']?>"><?=e($admin['username'])?><?=((int)$admin['id']===(int)$_SESSION['admin_id'])?'（目前帳號）':''?></td><td><select form="<?=e($formId)?>" name="role"><?php foreach($roles as $key=>$label): ?><option value="<?=e($key)?>" <?=$admin['role']===$key?'selected':''?>><?=e($label)?></option><?php endforeach;?></select></td><td><select form="<?=e($formId)?>" name="is_active"><option value="1" <?=(int)$admin['is_active']===1?'selected':''?>>啟用</option><option value="0" <?=(int)$admin['is_active']===0?'selected':''?>>停用</option></select></td><td><?=e($admin['last_login_at'] ?: '尚未登入')?></td><td><?=e($admin['created_at'])?></td><td><button form="<?=e($formId)?>">更新</button></td></tr><?php endforeach;?></tbody></table></section></main></body></html>
