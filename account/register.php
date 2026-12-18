
<?php


require_once __DIR__ . '/../backend/lib/session.php';
startGuamySession();

require_once __DIR__ . '/../backend/config/database.php';

// 建立 CSRF Token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$errors = [];
$success = false;

$name = '';
$phone = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // 接收表單資料
    $name = trim($_POST['name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';
    $csrfToken = $_POST['csrf_token'] ?? '';

    // CSRF 驗證
    if (
        !is_string($csrfToken) ||
        !hash_equals($_SESSION['csrf_token'], $csrfToken)
    ) {
        $errors[] = '表單驗證失敗，請重新整理頁面。';
    }

    // 基本欄位驗證
    if ($name === '' || mb_strlen($name) > 100) {
        $errors[] = '請輸入正確的姓名。';
    }

    if ($phone === '' || !preg_match('/^[0-9+\-\s()]{8,30}$/', $phone)) {
        $errors[] = '請輸入正確的聯絡電話。';
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Email 格式不正確。';
    }

    if (strlen($password) < 8) {
        $errors[] = '密碼至少需要 8 個字元。';
    }

    if ($password !== $confirmPassword) {
        $errors[] = '兩次輸入的密碼不一致。';
    }

    // 寫入資料庫
    if (empty($errors)) {
        try {
            // 檢查 Email 是否已存在
            $check = $pdo->prepare(
                "SELECT id FROM customers WHERE email = :email LIMIT 1"
            );

            $check->execute([
                ':email' => $email
            ]);

            if ($check->fetch()) {
                $errors[] = '此 Email 已經註冊或存在於顧客資料中，請聯絡客服協助開通會員。';
            } else {

                // 安全雜湊密碼
                $passwordHash = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                // 新增會員
                $sql = "
                    INSERT INTO customers
                    (name, phone, email, password_hash)
                    VALUES
                    (:name, :phone, :email, :password_hash)
                ";

                $stmt = $pdo->prepare($sql);

                $stmt->execute([
                    ':name' => $name,
                    ':phone' => $phone,
                    ':email' => $email,
                    ':password_hash' => $passwordHash
                ]);

                $success = true;

                // 更新 CSRF Token
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                // 清空表單資料
                $name = '';
                $phone = '';
                $email = '';
            }

        } catch (PDOException $e) {

            error_log($e->getMessage());

            if ($e->getCode() === '23000') {
                $errors[] = '此 Email 已經註冊，請使用其他 Email。';
            } else {
                $errors[] = '會員註冊失敗，請稍後再試。';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>會員註冊 | GUAMY</title>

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

        .register-card {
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
            margin-bottom: 20px;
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
            height: 48px;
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

        .hint {
            display: block;
            color: var(--text-muted);
            font-size: 11px;
            margin-top: 7px;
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

        .success {
            background: #EDF7EF;
            border: 1px solid #B8DCC0;
            color: #28663B;
        }

        .login-link {
            text-align: center;
            margin-top: 27px;
            font-size: 13px;
            color: var(--text-muted);
        }

        .login-link a {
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

            .register-card {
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

    <section class="register-card">

        <div class="eyebrow">GUAMY MEMBERSHIP</div>

        <h1>會員註冊</h1>

        <p class="subtitle">
            建立您的 GUAMY 專屬會員帳戶
        </p>

        <?php if ($success): ?>

            <div class="message success">
                會員註冊成功！您的帳戶已建立。
                <br>
                下一步可以前往會員登入頁面。
            </div>

        <?php endif; ?>

        <?php if (!empty($errors)): ?>

            <div class="message error">
                <?php foreach ($errors as $error): ?>
                    <div>
                        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endforeach; ?>
            </div>

        <?php endif; ?>

        <?php if (!$success): ?>

        <form method="POST" action="register.php">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>"
            >

            <div class="form-group">
                <label for="name">會員姓名 *</label>

                <input
                    type="text"
                    id="name"
                    name="name"
                    maxlength="100"
                    placeholder="請輸入您的姓名"
                    value="<?= htmlspecialchars($name, ENT_QUOTES, 'UTF-8') ?>"
                    autocomplete="name"
                    required
                >
            </div>

            <div class="form-group">
                <label for="phone">聯絡電話 *</label>

                <input
                    type="tel"
                    id="phone"
                    name="phone"
                    maxlength="30"
                    placeholder="請輸入手機號碼"
                    value="<?= htmlspecialchars($phone, ENT_QUOTES, 'UTF-8') ?>"
                    autocomplete="tel"
                    required
                >
            </div>

            <div class="form-group">
                <label for="email">電子郵件 Email *</label>

                <input
                    type="email"
                    id="email"
                    name="email"
                    maxlength="150"
                    placeholder="example@email.com"
                    value="<?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?>"
                    autocomplete="email"
                    required
                >
            </div>

            <div class="form-group">
                <label for="password">設定密碼 *</label>

                <input
                    type="password"
                    id="password"
                    name="password"
                    minlength="8"
                    placeholder="請設定至少 8 個字元"
                    autocomplete="new-password"
                    required
                >

                <span class="hint">
                    密碼至少 8 個字元，建議包含英文及數字。
                </span>
            </div>

            <div class="form-group">
                <label for="confirm_password">確認密碼 *</label>

                <input
                    type="password"
                    id="confirm_password"
                    name="confirm_password"
                    minlength="8"
                    placeholder="請再次輸入密碼"
                    autocomplete="new-password"
                    required
                >
            </div>

            <button type="submit" class="submit-btn">
                CREATE ACCOUNT
            </button>

        </form>

        <?php endif; ?>

        <div class="login-link">
            已經是 GUAMY 會員？

            <a href="login.php">會員登入</a>
        </div>

    </section>

</main>

<footer class="footer">
    © 2026 GUAMY. ALL RIGHTS RESERVED.
</footer>

</body>
</html>
