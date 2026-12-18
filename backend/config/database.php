
<?php
// Local credentials come from ignored local.php; production must provide environment variables.
$appEnvironment = getenv('APP_ENV') ?: 'local';
$requiredProductionSettings = [
    'GUAMY_DB_HOST',
    'GUAMY_DB_PORT',
    'GUAMY_DB_NAME',
    'GUAMY_DB_USER',
    'GUAMY_DB_PASSWORD',
];

// Optional machine-local overrides live in local.php, which is excluded from Git.
$localSettings = [];
$localSettingsFile = __DIR__ . '/local.php';
if (is_file($localSettingsFile)) {
    $loadedSettings = require $localSettingsFile;
    if (is_array($loadedSettings)) {
        $localSettings = $loadedSettings;
    }
}

if ($appEnvironment === 'production') {
    foreach ($requiredProductionSettings as $setting) {
        if (getenv($setting) === false || getenv($setting) === '') {
            error_log('Missing required production setting: ' . $setting);
            http_response_code(503);
            exit('系統設定不完整，請聯絡管理員。');
        }
    }
}
date_default_timezone_set(getenv('APP_TIMEZONE') ?: ($localSettings['APP_TIMEZONE'] ?? 'Asia/Taipei'));

$host = getenv('GUAMY_DB_HOST') ?: ($localSettings['GUAMY_DB_HOST'] ?? '127.0.0.1');
$port = getenv('GUAMY_DB_PORT') ?: ($localSettings['GUAMY_DB_PORT'] ?? '8889');
$dbname = getenv('GUAMY_DB_NAME') ?: ($localSettings['GUAMY_DB_NAME'] ?? 'GUAMY_DB');
$username = getenv('GUAMY_DB_USER') ?: ($localSettings['GUAMY_DB_USER'] ?? '');
$password = getenv('GUAMY_DB_PASSWORD') ?: ($localSettings['GUAMY_DB_PASSWORD'] ?? '');

if ($username === '' || $password === '') {
    error_log('Missing database credentials. Configure GUAMY_DB_USER and GUAMY_DB_PASSWORD.');
    http_response_code(503);
    exit('資料庫設定不完整，請聯絡管理員。');
}

try {
    $pdo = new PDO(
        "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );

} catch (PDOException $e) {
    error_log($e->getMessage());
    http_response_code(503);
    exit('資料庫服務目前無法使用，請稍後再試。');
}
