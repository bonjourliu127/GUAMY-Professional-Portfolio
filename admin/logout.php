
<?php

// GUAMY 管理員安全登出

// Session 安全設定
ini_set('session.use_strict_mode', '1');

// 確認 Session 是否已啟動
if (session_status() !== PHP_SESSION_ACTIVE) {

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

    session_start();
}

// 清除 Session 資料
$_SESSION = [];

// 刪除瀏覽器 Session Cookie
if (ini_get('session.use_cookies')) {

    $params = session_get_cookie_params();

    setcookie(
        session_name(),
        '',
        [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => 'Lax'
        ]
    );
}

// 銷毀 Session
session_destroy();

// 返回登入頁
header('Location: login.php');
exit;
