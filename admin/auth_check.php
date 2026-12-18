
<?php


// ======================================
// GUAMY 管理員登入權限檢查
// ======================================

// Session 安全設定
if (session_status() !== PHP_SESSION_ACTIVE) {

    // 啟用 Session 嚴格模式
    ini_set('session.use_strict_mode', '1');

    // 判斷是否使用 HTTPS
    $isHttps = (
        !empty($_SERVER['HTTPS']) &&
        $_SERVER['HTTPS'] !== 'off'
    );

    // 設定 Session Cookie
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    // 啟動 Session
    session_start();
}

// ======================================
// 檢查管理員是否登入
// ======================================

if (empty($_SESSION['admin_id'])) {

    header('Location: login.php');
    exit;

}

require_once __DIR__ . '/../backend/config/database.php';
$accountStmt = $pdo->prepare('SELECT role, is_active FROM admin_users WHERE id = ? LIMIT 1');
$accountStmt->execute([(int)$_SESSION['admin_id']]);
$account = $accountStmt->fetch(PDO::FETCH_ASSOC);
if (!$account || (int)$account['is_active'] !== 1) {
    $_SESSION = [];
    session_destroy();
    header('Location: login.php');
    exit;
}
$_SESSION['admin_role'] = (string)$account['role'];

// Re-read the role on every request so role changes and account deactivation take effect immediately.
$role = (string)($_SESSION['admin_role'] ?? '');
$permissions = [
    'owner' => ['*'],
    'manager' => ['dashboard.php', 'products.php', 'variants.php', 'inventory.php', 'orders.php', 'order-detail.php', 'shipments.php', 'refunds.php', 'activity.php'],
    'catalog' => ['dashboard.php', 'products.php', 'variants.php', 'inventory.php', 'activity.php'],
    'fulfillment' => ['dashboard.php', 'inventory.php', 'orders.php', 'shipments.php', 'activity.php'],
    'finance' => ['dashboard.php', 'orders.php', 'order-detail.php', 'refunds.php', 'activity.php'],
];

if (!isset($permissions[$role])) {
    session_destroy();
    header('Location: login.php');
    exit;
}

$currentPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
if (!in_array('*', $permissions[$role], true) && !in_array($currentPage, $permissions[$role], true)) {
    http_response_code(403);
    exit('您目前的管理員角色沒有此頁面的操作權限。');
}
