
<?php
// 此初始化入口僅允許在伺服器命令列執行，避免公開網站被任意註冊管理員。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Not Found');
}

require_once __DIR__ . '/config/database.php';

$username = trim((string)($argv[1] ?? ''));
$role = trim((string)($argv[2] ?? 'owner'));
$password = '';

$allowedRoles = ['owner', 'manager', 'catalog', 'fulfillment', 'finance'];

if ($username === '' || !in_array($role, $allowedRoles, true)) {
    fwrite(STDERR, "用法：php backend/create_admin.php <帳號> [owner|manager|catalog|fulfillment|finance]\n");
    exit(2);
}

fwrite(STDERR, "管理員密碼（至少 12 字元）：");
$stdinIsTty = function_exists('posix_isatty') && posix_isatty(STDIN);
if ($stdinIsTty && function_exists('shell_exec')) {
    shell_exec('stty -echo');
}
$password = trim((string)fgets(STDIN));
if ($stdinIsTty && function_exists('shell_exec')) {
    shell_exec('stty echo');
    fwrite(STDERR, "\n");
}

if (strlen($password) < 12) {
    fwrite(STDERR, "密碼至少需要 12 個字元。\n");
    exit(2);
}

try {
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $pdo->prepare('INSERT INTO admin_users (username, password_hash, role) VALUES (?, ?, ?)');
    $stmt->execute([$username, $passwordHash, $role]);
    fwrite(STDOUT, "管理員帳號已建立。\n");
} catch (PDOException $e) {
    error_log($e->getMessage());
    fwrite(STDERR, "建立失敗，請確認帳號是否重複及資料庫設定。\n");
    exit(1);
}
