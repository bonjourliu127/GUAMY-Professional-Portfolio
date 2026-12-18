
<?php

require_once __DIR__ . '/../backend/lib/session.php';
startGuamySession();

// 1. 檢查會員是否登入
if (empty($_SESSION['customer_id'])) {
    header('Location: login.php');
    exit;
}

// 2. 載入資料庫
require_once __DIR__ . '/../backend/config/database.php';

// 3. 建立 CSRF Token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$errors = [];
$customer = null;

// 4. 會員登出處理
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['csrf_token'], $token)
    ) {
        http_response_code(403);
        exit('安全驗證失敗，請重新整理頁面。');
    }

    // 清除 Session
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();

        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    session_destroy();

    header('Location: login.php');
    exit;
}

// 5. 查詢目前登入會員
try {

    $sql = "
        SELECT
            id,
            name,
            phone,
            email
        FROM customers
        WHERE id = :id
        LIMIT 1
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':id' => (int)$_SESSION['customer_id']
    ]);

    $customer = $stmt->fetch();

    // 會員不存在時，清除登入狀態
    if (!$customer) {

        $_SESSION = [];
        session_destroy();

        header('Location: login.php');
        exit;
    }

} catch (PDOException $e) {

    error_log($e->getMessage());

    $errors[] = '會員資料讀取失敗，請稍後再試。';
}

// 6. HTML 安全輸出
function e($value): string {
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

?>

<!DOCTYPE html>
<html lang="zh-Hant">

<head>

<meta charset="UTF-8">

<meta name="viewport"
content="width=device-width, initial-scale=1.0">

<title>會員中心 | GUAMY</title>

<style>

:root {
    --brand-primary: #641C32;
    --brand-dark: #39101F;
    --brand-light: #8C4057;
    --brand-gold: #C4A46A;
    --bg-soft: #F8F5F0;
    --text-dark: #292326;
    --text-muted: #8A7D78;
    --border: #E8DDD4;
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family:
        -apple-system,
        BlinkMacSystemFont,
        "Noto Sans TC",
        sans-serif;

    background: var(--bg-soft);
    color: var(--text-dark);
    min-height: 100vh;
}

a {
    text-decoration: none;
    color: inherit;
}

/* HEADER */

.header {
    height: 85px;
    background: #fff;
    border-bottom: 1px solid var(--border);

    display: flex;
    justify-content: space-between;
    align-items: center;

    padding: 0 8%;
}

.logo {
    font-family: Georgia, serif;
    font-size: 30px;
    font-weight: bold;
    letter-spacing: 4px;
    color: var(--brand-primary);
}

.logo span {
    color: var(--brand-gold);
}

.header-link {
    font-size: 12px;
    letter-spacing: 1px;
    color: var(--brand-primary);
}

/* MAIN */

.main {
    max-width: 1150px;
    margin: auto;
    padding: 65px 25px;
}

.eyebrow {
    color: var(--brand-gold);
    font-size: 11px;
    letter-spacing: 5px;
    margin-bottom: 12px;
}

h1 {
    font-family: Georgia, serif;
    color: var(--brand-primary);
    font-size: 36px;
    letter-spacing: 2px;
    margin-bottom: 12px;
}

.subtitle {
    color: var(--text-muted);
    font-size: 14px;
    margin-bottom: 40px;
}

/* DASHBOARD */

.dashboard {
    display: grid;
    grid-template-columns: 280px 1fr;
    gap: 25px;
}

/* SIDEBAR */

.sidebar {
    background: #fff;
    border: 1px solid var(--border);
    padding: 30px 24px;
}

.avatar {
    width: 75px;
    height: 75px;
    border-radius: 50%;
    background: var(--brand-primary);
    color: white;

    display: flex;
    justify-content: center;
    align-items: center;

    font-family: Georgia, serif;
    font-size: 28px;

    margin-bottom: 20px;
}

.sidebar h2 {
    color: var(--brand-primary);
    font-size: 19px;
    margin-bottom: 8px;
}

.member-label {
    color: var(--text-muted);
    font-size: 12px;
    margin-bottom: 30px;
}

.menu {
    border-top: 1px solid var(--border);
    padding-top: 20px;
}

.menu a {
    display: block;
    padding: 13px 10px;
    font-size: 13px;
    color: var(--text-muted);
    transition: 0.3s;
}

.menu a:hover {
    color: var(--brand-primary);
    background: var(--bg-soft);
}

/* CONTENT */

.content {
    display: flex;
    flex-direction: column;
    gap: 22px;
}

.welcome-card {
    background: var(--brand-primary);
    color: white;
    padding: 35px;
    position: relative;
    overflow: hidden;
}

.welcome-card::after {
    content: "G";
    position: absolute;
    right: 25px;
    top: -45px;
    font-family: Georgia, serif;
    font-size: 180px;
    color: rgba(255,255,255,0.07);
}

.welcome-card p {
    font-size: 12px;
    letter-spacing: 3px;
    color: var(--brand-gold);
    margin-bottom: 15px;
}

.welcome-card h2 {
    font-family: Georgia, serif;
    font-size: 27px;
    margin-bottom: 10px;
}

.welcome-card span {
    font-size: 13px;
    color: #E9DDE0;
}

/* PROFILE */

.profile-card {
    background: #fff;
    border: 1px solid var(--border);
    padding: 32px;
}

.section-title {
    font-family: Georgia, serif;
    color: var(--brand-primary);
    font-size: 22px;
    margin-bottom: 25px;
}

.profile-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 25px;
}

.profile-item label {
    display: block;
    font-size: 11px;
    color: var(--text-muted);
    margin-bottom: 8px;
}

.profile-item p {
    font-size: 14px;
    color: var(--text-dark);
    padding-bottom: 12px;
    border-bottom: 1px solid var(--border);
    overflow-wrap: anywhere;
}

/* QUICK LINKS */

.quick-links {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 15px;
}

.quick-card {
    background: #fff;
    border: 1px solid var(--border);
    padding: 25px;
    transition: 0.3s;
}

.quick-card:hover {
    border-color: var(--brand-gold);
    transform: translateY(-3px);
}

.quick-card h3 {
    color: var(--brand-primary);
    font-size: 15px;
    margin-bottom: 10px;
}

.quick-card p {
    color: var(--text-muted);
    font-size: 12px;
    line-height: 1.8;
}

/* LOGOUT */

.logout-form {
    margin-top: 10px;
}

.logout-btn {
    width: 100%;
    padding: 15px;
    background: transparent;
    border: 1px solid var(--brand-primary);
    color: var(--brand-primary);
    letter-spacing: 2px;
    cursor: pointer;
    transition: 0.3s;
}

.logout-btn:hover {
    background: var(--brand-primary);
    color: #fff;
}

/* ERROR */

.error {
    background: #FFF1F0;
    border: 1px solid #E9B9B5;
    color: #A12D2D;
    padding: 18px;
    margin-bottom: 20px;
}

/* FOOTER */

.footer {
    text-align: center;
    padding: 30px;
    color: var(--text-muted);
    font-size: 11px;
    letter-spacing: 1px;
}

/* RWD */

@media (max-width: 768px) {

    .header {
        padding: 0 20px;
    }

    .dashboard {
        grid-template-columns: 1fr;
    }

    .profile-grid {
        grid-template-columns: 1fr;
    }

    .quick-links {
        grid-template-columns: 1fr;
    }

    h1 {
        font-size: 29px;
    }

    .main {
        padding: 40px 18px;
    }

}

</style>

</head>

<body>

<header class="header">

    <a href="../index.html" class="logo">
        GUAMY<span>.</span>
    </a>

    <a href="../index.html" class="header-link">
        RETURN TO SHOP
    </a>

</header>

<main class="main">

    <div class="eyebrow">
        GUAMY EXCLUSIVE MEMBERSHIP
    </div>

    <h1>會員中心</h1>

    <p class="subtitle">
        歡迎回到 GUAMY，享受您的專屬會員服務。
    </p>

    <?php if (!empty($errors)): ?>

        <div class="error">
            <?= e($errors[0]) ?>
        </div>

    <?php elseif ($customer): ?>

    <div class="dashboard">

        <!-- 左側會員資訊 -->

        <aside class="sidebar">

            <div class="avatar">
                G
            </div>

            <h2>
                <?= e($customer['name']) ?>
            </h2>

            <p class="member-label">
                GUAMY PREMIUM MEMBER
            </p>

            <nav class="menu">

                <a href="member.php">
                    會員首頁
                </a>

                <a href="my-orders.php">
    我的訂單
</a>

                <a href="../index.html">
                    繼續購物
                </a>

            </nav>

            <form method="POST"
                  action="member.php"
                  class="logout-form">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($_SESSION['csrf_token']) ?>"
                >

                <button type="submit" class="logout-btn">
                    MEMBER LOGOUT
                </button>

            </form>

        </aside>

        <!-- 右側會員內容 -->

        <section class="content">

            <div class="welcome-card">

                <p>WELCOME BACK</p>

                <h2>
                    Hello, <?= e($customer['name']) ?>
                </h2>

                <span>
                    感謝您成為 GUAMY 的專屬會員。
                </span>

            </div>

            <!-- 會員基本資料 -->

            <div class="profile-card">

                <h2 class="section-title">
                    個人會員資料
                </h2>

                <div class="profile-grid">

                    <div class="profile-item">

                        <label>會員編號 MEMBER ID</label>

                        <p>
                            #<?= e($customer['id']) ?>
                        </p>

                    </div>

                    <div class="profile-item">

                        <label>會員姓名 NAME</label>

                        <p>
                            <?= e($customer['name']) ?>
                        </p>

                    </div>

                    <div class="profile-item">

                        <label>電子郵件 EMAIL</label>

                        <p>
                            <?= e($customer['email']) ?>
                        </p>

                    </div>

                    <div class="profile-item">

                        <label>聯絡電話 PHONE</label>

                        <p>
                            <?= e($customer['phone']) ?>
                        </p>

                    </div>

                </div>

            </div>

            <!-- 快速功能 -->

            <div class="quick-links">

                <a href="my-orders.php"
   class="quick-card">

                    <h3>我的訂單</h3>

                    <p>
                        查看訂單追蹤及配送資訊。
                    </p>

                </a>

                <a href="../index.html"
                   class="quick-card">

                    <h3>探索 GUAMY</h3>

                    <p>
                        探索最新女裝系列與精品單品。
                    </p>

                </a>

            </div>

        </section>

    </div>

    <?php endif; ?>

</main>

<footer class="footer">

    © 2026 GUAMY. ALL RIGHTS RESERVED.

</footer>

</body>
</html>
