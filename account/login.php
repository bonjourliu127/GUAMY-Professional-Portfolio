
<?php


require_once __DIR__ . '/../backend/lib/session.php';
startGuamySession();

// 已登入會員直接進入會員中心
if (!empty($_SESSION['customer_id'])) {
    header('Location: member.php');
    exit;
}

// 載入資料庫
require_once __DIR__ . '/../backend/config/database.php';

// 建立 CSRF Token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$errors = [];
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // 接收表單資料
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';
    $csrfToken = $_POST['csrf_token'] ?? '';

    // CSRF 驗證
    if (
        !is_string($csrfToken) ||
        !hash_equals($_SESSION['csrf_token'], $csrfToken)
    ) {
        $errors[] = '表單驗證失敗，請重新整理頁面。';
    }

    // 基本欄位驗證
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = '請輸入正確的 Email。';
    }

    if (!is_string($password) || $password === '') {
        $errors[] = '請輸入會員密碼。';
    }

    // 執行登入驗證
    if (empty($errors)) {

        try {

            // 查詢會員資料
            $sql = "
                SELECT
                    id,
                    name,
                    phone,
                    email,
                    password_hash
                FROM customers
                WHERE email = :email
                LIMIT 1
            ";

            $stmt = $pdo->prepare($sql);

            $stmt->execute([
                ':email' => $email
            ]);

            $customer = $stmt->fetch();

            // 驗證密碼
            if (
                $customer &&
                !empty($customer['password_hash']) &&
                password_verify(
                    $password,
                    $customer['password_hash']
                )
            ) {

                // 防止 Session Fixation
                session_regenerate_id(true);

                // 儲存會員登入資訊
                $_SESSION['customer_id'] = (int)$customer['id'];
                $_SESSION['customer_name'] = $customer['name'];
                $_SESSION['customer_email'] = $customer['email'];

                // 更新 CSRF Token
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                // 前往會員中心
                header('Location: member.php');
                exit;

            } else {

                // 不透露帳號是否存在
                $errors[] = 'Email 或密碼錯誤，請重新輸入。';
            }

        } catch (PDOException $e) {

            error_log($e->getMessage());

            $errors[] = '系統暫時無法登入，請稍後再試。';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="zh-Hant">

<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>會員登入 | GUAMY</title>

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
            color: inherit;
            text-decoration: none;
        }

        .header {
            height: 88px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 8%;
            background: #fff;
            border-bottom: 1px solid var(--border);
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
            color: var(--brand-primary);
            font-size: 13px;
            letter-spacing: 1px;
        }

        .main {
            min-height: calc(100vh - 150px);
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 55px 20px;
        }

        .login-card {
            width: 100%;
            max-width: 520px;
            background: #fff;
            padding: 48px 52px;
            border: 1px solid var(--border);
            box-shadow: 0 15px 45px rgba(57, 16, 31, 0.06);
        }

        .eyebrow {
            text-align: center;
            color: var(--brand-gold);
            font-size: 11px;
            letter-spacing: 4px;
            margin-bottom: 15px;
        }

        h1 {
            text-align: center;
            color: var(--brand-primary);
            font-family: Georgia, serif;
            font-size: 32px;
            letter-spacing: 3px;
            margin-bottom: 12px;
        }

        .subtitle {
            text-align: center;
            color: var(--text-muted);
            font-size: 13px;
            margin-bottom: 35px;
        }

        .form-group {
            margin-bottom: 23px;
        }

        label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            margin-bottom: 9px;
            color: var(--brand-dark);
        }

        input {
            width: 100%;
            height: 50px;
            padding: 0 14px;
            border: 1px solid var(--border);
            background: #FFFEFC;
            font-size: 14px;
            outline: none;
            transition: 0.25s;
        }

        input:focus {
            border-color: var(--brand-primary);
            box-shadow: 0 0 0 3px rgba(100, 28, 50, 0.08);
        }

        .submit-btn {
            width: 100%;
            height: 52px;
            border: none;
            background: var(--brand-primary);
            color: #fff;
            font-size: 14px;
            letter-spacing: 3px;
            cursor: pointer;
            transition: 0.3s;
            margin-top: 10px;
        }

        .submit-btn:hover {
            background: var(--brand-dark);
        }

        .message {
            padding: 14px 16px;
            margin-bottom: 22px;
            font-size: 13px;
            line-height: 1.8;
        }

        .error {
            background: #FFF1F0;
            border: 1px solid #E9B9B5;
            color: #A12D2D;
        }

        .register-link {
            text-align: center;
            margin-top: 27px;
            font-size: 13px;
            color: var(--text-muted);
        }

        .register-link a {
            color: var(--brand-primary);
            font-weight: bold;
            margin-left: 5px;
            text-decoration: underline;
        }

        .footer {
            text-align: center;
            padding: 25px 15px;
            font-size: 11px;
            color: var(--text-muted);
            letter-spacing: 1px;
        }

        @media (max-width: 600px) {

            .header {
                height: 70px;
                padding: 0 20px;
            }

            .logo {
                font-size: 24px;
            }

            .login-card {
                padding: 35px 24px;
            }

            h1 {
                font-size: 27px;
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

    <section class="login-card">

        <div class="eyebrow">
            GUAMY MEMBERSHIP
        </div>

        <h1>會員登入</h1>

        <p class="subtitle">
            歡迎回到 GUAMY 精品女裝
        </p>

        <?php if (!empty($errors)): ?>

            <div class="message error">

                <?php foreach ($errors as $error): ?>

                    <div>
                        <?= htmlspecialchars(
                            $error,
                            ENT_QUOTES,
                            'UTF-8'
                        ) ?>
                    </div>

                <?php endforeach; ?>

            </div>

        <?php endif; ?>

        <form method="POST" action="login.php">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars(
                    $_SESSION['csrf_token'],
                    ENT_QUOTES,
                    'UTF-8'
                ) ?>"
            >

            <div class="form-group">

                <label for="email">
                    電子郵件 Email *
                </label>

                <input
                    type="email"
                    id="email"
                    name="email"
                    maxlength="150"
                    placeholder="example@email.com"
                    value="<?= htmlspecialchars(
                        $email,
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>"
                    autocomplete="username"
                    required
                >

            </div>

            <div class="form-group">

                <label for="password">
                    會員密碼 *
                </label>

                <input
                    type="password"
                    id="password"
                    name="password"
                    placeholder="請輸入會員密碼"
                    autocomplete="current-password"
                    required
                >

            </div>

            <button type="submit" class="submit-btn">
                MEMBER LOGIN
            </button>

        </form>

        <div class="register-link">

            還不是 GUAMY 會員？

            <a href="register.php">
                立即註冊
            </a>

        </div>

    </section>

</main>

<footer class="footer">
    © 2026 GUAMY. ALL RIGHTS RESERVED.
</footer>

</body>
</html>
