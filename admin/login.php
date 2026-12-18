
<?php

// ======================================
// GUAMY 管理員 Session 安全設定
// ======================================

// 啟用嚴格 Session 模式
ini_set('session.use_strict_mode', '1');

// Cookie 安全設定
$isHttps = (
    !empty($_SERVER['HTTPS']) &&
    $_SERVER['HTTPS'] !== 'off'
);

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax'
]);

// 啟動 Session
session_start();

// 連接資料庫
require_once __DIR__ . '/../backend/config/database.php';
$error = '';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        http_response_code(403);
        exit('安全驗證失敗，請重新整理頁面。');
    }

    $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    if ($username === '' || $password === '') {
        $error = '請輸入管理員帳號與密碼！';
    } else {
        try {
            $clientIp = mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 45, 'UTF-8');
            $attemptStmt = $pdo->prepare(
                'SELECT locked_until FROM admin_login_attempts WHERE username = ? AND ip_address = ? LIMIT 1'
            );
            $attemptStmt->execute([$username, $clientIp]);
            $lockedUntil = $attemptStmt->fetchColumn();
            if ($lockedUntil && strtotime((string)$lockedUntil) > time()) {
                throw new RuntimeException('登入暫時鎖定，請稍後再試。');
            }

            $stmt = $pdo->prepare(
                "SELECT id, username, password_hash, role, is_active
                 FROM admin_users
                 WHERE username = ?
                 LIMIT 1"
            );

            $stmt->execute([$username]);
            $admin = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($admin && (int)$admin['is_active'] === 1 && password_verify(
                $password,
                $admin['password_hash']
            )) {

                session_regenerate_id(true);

                $_SESSION['admin_id'] = $admin['id'];
                $_SESSION['admin_username'] = $admin['username'];
                $_SESSION['admin_role'] = $admin['role'];
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                $lastLogin = $pdo->prepare('UPDATE admin_users SET last_login_at = NOW() WHERE id = ?');
                $lastLogin->execute([(int)$admin['id']]);
                $clearAttempt = $pdo->prepare('DELETE FROM admin_login_attempts WHERE username = ? AND ip_address = ?');
                $clearAttempt->execute([$username, $clientIp]);

                $landingPage = in_array($admin['role'], ['catalog'], true)
                    ? 'products.php'
                    : 'dashboard.php';
                header('Location: ' . $landingPage);
                exit;

            } else {
                $recordFailure = $pdo->prepare("
                    INSERT INTO admin_login_attempts (username, ip_address, failed_attempts, window_started)
                    VALUES (?, ?, 1, NOW())
                    ON DUPLICATE KEY UPDATE
                      failed_attempts = IF(window_started < DATE_SUB(NOW(), INTERVAL 15 MINUTE), 1, failed_attempts + 1),
                      locked_until = IF(
                        IF(window_started < DATE_SUB(NOW(), INTERVAL 15 MINUTE), 1, failed_attempts + 1) >= 5,
                        DATE_ADD(NOW(), INTERVAL 15 MINUTE), NULL
                      ),
                      window_started = IF(window_started < DATE_SUB(NOW(), INTERVAL 15 MINUTE), NOW(), window_started)
                ");
                $recordFailure->execute([$username, $clientIp]);
                $error = '帳號或密碼錯誤，請重新輸入！';
            }

        } catch (RuntimeException $exception) {
            $error = $exception->getMessage();
        } catch (PDOException $exception) {
            error_log($exception->getMessage());
            $error = '系統發生錯誤，請稍後再試。';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>GUAMY 管理員登入</title>

    <style>
        :root {
            --brand-primary: #641C32;
            --brand-dark: #39101F;
            --brand-gold: #C4A46A;
            --bg-soft: #F8F5F0;
            --text-dark: #292323;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            background: var(--bg-soft);
            font-family: Arial, "Noto Sans TC", sans-serif;
        }

        .login-card {
            width: min(420px, 90%);
            padding: 45px 35px;
            background: #FFFFFF;
            border: 1px solid #E8DDD4;
            text-align: center;
        }

        .logo {
            color: var(--brand-gold);
            font-family: Georgia, serif;
            font-size: 34px;
            letter-spacing: 5px;
            margin-bottom: 12px;
        }

        h1 {
            color: var(--brand-primary);
            font-size: 25px;
            margin-bottom: 30px;
        }

        .form-group {
            margin-bottom: 20px;
            text-align: left;
        }

        label {
            display: block;
            margin-bottom: 8px;
            color: var(--text-dark);
        }

        input {
            width: 100%;
            padding: 13px;
            border: 1px solid #E8DDD4;
            font-size: 15px;
        }

        input:focus {
            outline: 2px solid var(--brand-gold);
        }

        button {
            width: 100%;
            padding: 14px;
            border: none;
            background: var(--brand-primary);
            color: #FFFFFF;
            font-size: 16px;
            cursor: pointer;
        }

        button:hover {
            background: var(--brand-dark);
        }

        .error {
            padding: 12px;
            margin-bottom: 20px;
            background: #FCE8E8;
            color: #9B2525;
        }

        .footer {
            margin-top: 25px;
            color: #888888;
            font-size: 12px;
        }
    </style>
</head>

<body>

    <main class="login-card">

        <div class="logo">GUAMY.</div>

        <h1>管理員登入</h1>

        <?php if ($error !== ''): ?>
            <div class="error">
                <?= e($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="">

            <input type="hidden" name="csrf_token" value="<?= e($_SESSION['csrf_token']) ?>">

            <div class="form-group">
                <label for="username">管理員帳號</label>
                <input
                    type="text"
                    id="username"
                    name="username"
                    autocomplete="username"
                    required
                >
            </div>

            <div class="form-group">
                <label for="password">管理員密碼</label>
                <input
                    type="password"
                    id="password"
                    name="password"
                    autocomplete="current-password"
                    required
                >
            </div>

            <button type="submit">
                登入管理後台
            </button>

        </form>

        <div class="footer">
            © 2026 GUAMY ADMIN MANAGEMENT SYSTEM
        </div>

    </main>

</body>
</html>
