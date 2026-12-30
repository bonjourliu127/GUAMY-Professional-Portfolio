<?php
// Run only against local MAMP MySQL. Creates and removes a uniquely named database.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
// Reject non-local targets before opening any database connection.
$localFile = $root . '/backend/config/local.php';
$settings = is_file($localFile) ? require $localFile : [];
$targetHost = getenv('GUAMY_DB_HOST') ?: ($settings['GUAMY_DB_HOST'] ?? '127.0.0.1');
if ((getenv('APP_ENV') ?: 'local') === 'production' ||
    !in_array($targetHost, ['127.0.0.1', 'localhost', '::1'], true)) {
    fwrite(STDERR, "Local development database required.\n"); exit(1);
}
require $root . '/backend/config/database.php';
if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true) || $appEnvironment === 'production') {
    fwrite(STDERR, "Local development database required.\n"); exit(1);
}
$db = 'guamy_test_' . bin2hex(random_bytes(8));
$temp = sys_get_temp_dir() . '/' . $db;
$created = false;
$server = null;
$checks = 0;
function checkResult($condition, $label) {
    global $checks;
    if (!$condition) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n"; $checks++;
}
try {
    $pdo->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created = true;
    $pdo->exec("USE `$db`");
    $schema = file_get_contents($root . '/database/schema.sql');
    $schema = preg_replace('/^\s*--.*$/m', '', $schema);
    foreach (explode(';', $schema) as $statement) {
        if (trim($statement) !== '') $pdo->exec($statement);
    }
    mkdir($temp, 0700);
    $passwordTest = bin2hex(random_bytes(16));
    $pdo->prepare("INSERT INTO admin_users (username,password_hash,role) VALUES (?,?,'owner')")
        ->execute(['integration-test', password_hash($passwordTest, PASSWORD_DEFAULT)]);
    $pdo->exec("INSERT INTO products (sku,product_name,price,stock,sizes,colors) VALUES ('TEST-SKU','Test product',1200,20,'[\"M\"]','[\"black\"]')");
    $product = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO product_variants (product_id,sku,size,color,stock) VALUES (?,'TEST-M','M','black',5)")->execute([$product]);
    $variant = (int)$pdo->lastInsertId();
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$socket) throw new RuntimeException('Cannot allocate test port');
    $address = stream_socket_get_name($socket, false); fclose($socket);
    $env = array_merge(getenv(), [
        'APP_ENV' => 'local', 'GUAMY_DB_HOST' => $host, 'GUAMY_DB_PORT' => (string)$port,
        'GUAMY_DB_NAME' => $db, 'GUAMY_DB_USER' => $username, 'GUAMY_DB_PASSWORD' => $password
    ]);
    $server = proc_open([PHP_BINARY, '-d', 'output_buffering=0', '-d', "session.save_path=$temp", '-S', $address, '-t', $root],
        [0 => ['file','/dev/null','r'], 1 => ['file',"$temp/server.log",'a'], 2 => ['file',"$temp/server.log",'a']], $pipes, $root, $env);
    if (!is_resource($server)) throw new RuntimeException('Cannot start test server');
    for ($i=0; $i<60; $i++) {
        $probe = @stream_socket_client("tcp://$address", $errno, $errstr, 0.1);
        if ($probe) { fclose($probe); break; }
        usleep(100000);
    }
    $base = "http://$address";
    $cookie = "$temp/cookies";
    function requestTest($path, $data = null, $json = false) {
        global $base, $cookie;
        $c = curl_init($base . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $cookie,
            CURLOPT_COOKIEFILE => $cookie, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false]);
        if ($data !== null) {
            curl_setopt($c, CURLOPT_POST, true);
            curl_setopt($c, CURLOPT_POSTFIELDS, $json ? json_encode($data) : http_build_query($data));
            if ($json) curl_setopt($c, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        }
        $body = curl_exec($c);
        if ($body === false) throw new RuntimeException('HTTP request failed');
        $status = curl_getinfo($c, CURLINFO_HTTP_CODE);
        curl_close($c);
        return [$status, $body];
    }
    function scalarTest($sql, $params = []) {
        global $pdo;
        $s = $pdo->prepare($sql); $s->execute($params); return $s->fetchColumn();
    }
    function tokenTest($html) {
        if (!preg_match('/name="csrf_token"[^>]*value="([a-f0-9]+)"/s', $html, $m)) {
            throw new RuntimeException('CSRF token missing');
        }
        return $m[1];
    }
    // Verify the lock starts on the fifth failed login, using a separate account and session.
    $pdo->prepare("INSERT INTO admin_users (username,password_hash,role) VALUES (?,?,'owner')")
        ->execute(['lock-test', password_hash($passwordTest, PASSWORD_DEFAULT)]);
    $originalCookie = $cookie;
    $cookie = "$temp/lock-test.cookies";
    [, $loginHtml] = requestTest('/admin/login.php');
    $lockToken = tokenTest($loginHtml);
    $lockLogin = ['csrf_token'=>$lockToken, 'username'=>'lock-test', 'password'=>'incorrect-test-password'];
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        requestTest('/admin/login.php', $lockLogin);
        $locked = (int)scalarTest("SELECT locked_until IS NOT NULL AND locked_until > NOW() FROM admin_login_attempts WHERE username='lock-test'");
        checkResult($locked === ($attempt === 5 ? 1 : 0), "Login lock threshold attempt $attempt");
    }
    [$status,$body] = requestTest('/admin/login.php', array_merge($lockLogin, ['password'=>$passwordTest]));
    checkResult($status === 200 && str_contains($body, '登入暫時鎖定'), 'Correct password blocked while locked');
    $pdo->exec("UPDATE admin_login_attempts SET locked_until=DATE_SUB(NOW(),INTERVAL 1 SECOND), window_started=DATE_SUB(NOW(),INTERVAL 16 MINUTE) WHERE username='lock-test'");
    [$status] = requestTest('/admin/login.php', array_merge($lockLogin, ['password'=>$passwordTest]));
    checkResult($status === 302 && (int)scalarTest("SELECT COUNT(*) FROM admin_login_attempts WHERE username='lock-test'") === 0, 'Expired lock clears on successful login');
    $cookie = $originalCookie;
    [$status,$body] = requestTest('/backend/api/products.php');
    $catalog = json_decode($body, true);
    checkResult($status === 200 && ($catalog['data'][0]['has_variants'] ?? false), 'Catalog SKU');
    $order = ['name'=>'Integration Test','phone'=>'0000000000','email'=>'test@example.invalid',
        'address'=>'Test only','shipping_method'=>'home','note'=>'Automated isolated test',
        'items'=>[['productId'=>$product,'variantId'=>$variant,'quantity'=>1,'size'=>'M','color'=>'black']]];
    [$status,$body] = requestTest('/backend/api/orders.php', $order, true);
    $result = json_decode($body, true);
    checkResult($status === 201 && ($result['success'] ?? false), 'Create COD order');
    $id = (int)$result['data']['order_id'];
    checkResult((int)scalarTest('SELECT stock FROM product_variants WHERE id=?', [$variant]) === 4, 'SKU stock deducted');
    checkResult((float)$result['data']['total_amount'] === 1200.0, 'Server price');
    checkResult((int)scalarTest("SELECT COUNT(*) FROM inventory_movements WHERE reference_id=? AND movement_type='sale'", [$id]) === 1, 'Sale ledger');
    $bad = $order; unset($bad['items'][0]['variantId']);
    [$status,$body] = requestTest('/backend/api/orders.php', $bad, true);
    checkResult($status >= 400 && (int)scalarTest('SELECT stock FROM product_variants WHERE id=?', [$variant]) === 4, 'Reject missing SKU without stock change');
    $bad = $order; $bad['items'][0]['quantity'] = 99;
    [$status,$body] = requestTest('/backend/api/orders.php', $bad, true);
    $stockError = json_decode($body, true);
    checkResult($status === 409 && ($stockError['success'] ?? true) === false
        && str_contains($stockError['message'] ?? '', '庫存不足'), 'Return actionable stock error');
    checkResult((int)scalarTest('SELECT stock FROM product_variants WHERE id=?', [$variant]) === 4
        && (int)scalarTest('SELECT COUNT(*) FROM orders') === 1, 'Reject insufficient stock without changes');
    $bad = $order;
    $bad['items'][] = ['productId'=>$product,'variantId'=>$variant,'quantity'=>99,'size'=>'M','color'=>'black'];
    [$status,$body] = requestTest('/backend/api/orders.php', $bad, true);
    checkResult($status >= 400 && (int)scalarTest('SELECT stock FROM product_variants WHERE id=?', [$variant]) === 4,
        'Rollback earlier deductions when a later item fails');
    [$status,$body] = requestTest('/admin/login.php');
    checkResult($status === 200, 'Admin login page');
    $token = tokenTest($body);
    [$status,$body] = requestTest('/admin/login.php', ['csrf_token'=>$token,'username'=>'integration-test','password'=>$passwordTest]);
    checkResult($status === 302, 'Admin login and session');
    [, $body] = requestTest('/admin/orders.php'); $token = tokenTest($body);
    [$status,$body] = requestTest('/admin/orders.php', ['admin_update_order'=>1,'csrf_token'=>'invalid','order_id'=>$id,'order_status'=>'processing','payment_status'=>'unpaid']);
    checkResult($status === 403, 'Reject invalid CSRF');
    requestTest('/admin/orders.php', ['admin_update_order'=>1,'csrf_token'=>$token,'order_id'=>$id,'order_status'=>'processing','payment_status'=>'unpaid']);
    checkResult(scalarTest('SELECT order_status FROM orders WHERE id=?', [$id]) === 'processing', 'Order processing');
    $shipment = ['save_shipment'=>1,'csrf_token'=>$token,'order_id'=>$id,'recipient_name'=>'Integration Test',
        'recipient_phone'=>'0000000000','shipping_address'=>'Test only','carrier_name'=>'Test carrier',
        'tracking_number'=>'TEST-001','tracking_url'=>'','shipment_note'=>''];
    foreach (['shipped'=>'shipped','in_transit'=>'shipped','delivered'=>'completed'] as $shipmentStatus=>$orderStatus) {
        requestTest('/admin/shipments.php', $shipment + ['shipment_status'=>$shipmentStatus]);
        checkResult(scalarTest('SELECT order_status FROM orders WHERE id=?', [$id]) === $orderStatus
            && scalarTest('SELECT shipment_status FROM shipments WHERE order_id=?', [$id]) === $shipmentStatus,
            "Shipment $shipmentStatus");
    }
    requestTest('/admin/orders.php', ['admin_update_order'=>1,'csrf_token'=>$token,'order_id'=>$id,'order_status'=>'completed','payment_status'=>'paid']);
    checkResult(scalarTest('SELECT payment_status FROM orders WHERE id=?', [$id]) === 'paid', 'Simulate COD payment');
    $createRefund = ['action'=>'create','csrf_token'=>$token,'order_id'=>$id,'refund_amount'=>400,'refund_reason'=>'Test partial','refund_method'=>'cash'];
    requestTest('/admin/refunds.php', $createRefund);
    $refund = (int)scalarTest('SELECT id FROM refunds WHERE order_id=?', [$id]);
    checkResult($refund > 0, 'Create partial refund');
    foreach (['processing','completed'] as $state) {
        requestTest('/admin/refunds.php', ['action'=>'update','csrf_token'=>$token,'refund_id'=>$refund,'refund_status'=>$state]);
    }
    checkResult(scalarTest('SELECT payment_status FROM orders WHERE id=?', [$id]) === 'partially_refunded', 'Partial refund recorded');
    requestTest('/admin/refunds.php', ['action'=>'inventory_return','csrf_token'=>$token,'refund_id'=>$refund,'confirm_inventory_return'=>1]);
    checkResult((int)scalarTest('SELECT stock FROM product_variants WHERE id=?', [$variant]) === 4, 'Block partial refund restock');
    $createRefund['refund_amount'] = 801;
    requestTest('/admin/refunds.php', $createRefund);
    checkResult((int)scalarTest('SELECT COUNT(*) FROM refunds WHERE order_id=?', [$id]) === 1, 'Reject excess refund');
    $createRefund['refund_amount'] = 800; $createRefund['refund_reason'] = 'Test remainder';
    requestTest('/admin/refunds.php', $createRefund);
    $second = (int)scalarTest('SELECT MAX(id) FROM refunds WHERE order_id=?', [$id]);
    checkResult($second > $refund, 'Create remaining refund');
    foreach (['processing','completed'] as $state) {
        requestTest('/admin/refunds.php', ['action'=>'update','csrf_token'=>$token,'refund_id'=>$second,'refund_status'=>$state]);
    }
    checkResult(scalarTest('SELECT payment_status FROM orders WHERE id=?', [$id]) === 'refunded', 'Full refund recorded');
    requestTest('/admin/refunds.php', ['action'=>'inventory_return','csrf_token'=>$token,'refund_id'=>$second,'confirm_inventory_return'=>1]);
    checkResult((int)scalarTest('SELECT stock FROM product_variants WHERE id=?', [$variant]) === 5, 'Restock after full refund');
    requestTest('/admin/refunds.php', ['action'=>'inventory_return','csrf_token'=>$token,'refund_id'=>$second,'confirm_inventory_return'=>1]);
    checkResult((int)scalarTest('SELECT stock FROM product_variants WHERE id=?', [$variant]) === 5, 'Prevent duplicate restock');
    [$status,$body] = requestTest('/backend/api/orders.php', $order, true);
    $cancelId = (int)(json_decode($body, true)['data']['order_id'] ?? 0);
    checkResult($status === 201 && $cancelId > 0, 'Create cancellation test order');
    $cancel = ['admin_update_order'=>1,'csrf_token'=>$token,'order_id'=>$cancelId,'order_status'=>'cancelled','payment_status'=>'unpaid'];
    requestTest('/admin/orders.php', $cancel); requestTest('/admin/orders.php', $cancel);
    checkResult(scalarTest('SELECT order_status FROM orders WHERE id=?', [$cancelId]) === 'cancelled'
        && (int)scalarTest('SELECT stock FROM product_variants WHERE id=?', [$variant]) === 5, 'Cancellation restores stock once');
    // Also exercise the product-level inventory used by the current hosted catalog.
    $pdo->exec("INSERT INTO products (sku,product_name,price,stock,sizes,colors)
        VALUES ('TEST-BASE','Test base stock',500,3,'[]','[]')");
    $baseProduct = (int)$pdo->lastInsertId();
    $baseOrder = $order;
    $baseOrder['items'] = [['productId'=>$baseProduct,'quantity'=>1,'price'=>1]];
    [$status,$body] = requestTest('/backend/api/orders.php', $baseOrder, true);
    $baseResult = json_decode($body, true);
    checkResult($status === 201 && ($baseResult['success'] ?? false), 'Create product-level stock order');
    $baseId = (int)$baseResult['data']['order_id'];
    checkResult((float)$baseResult['data']['subtotal'] === 500.0
        && (float)$baseResult['data']['shipping_fee'] === 100.0
        && (float)$baseResult['data']['total_amount'] === 600.0, 'Server price and shipping fee');
    checkResult((int)scalarTest('SELECT stock FROM products WHERE id=?', [$baseProduct]) === 2, 'Product stock deducted');
    requestTest('/admin/orders.php', ['admin_update_order'=>1,'csrf_token'=>$token,'order_id'=>$baseId,
        'order_status'=>'cancelled','payment_status'=>'unpaid']);
    checkResult((int)scalarTest('SELECT stock FROM products WHERE id=?', [$baseProduct]) === 3
        && scalarTest('SELECT order_status FROM orders WHERE id=?', [$baseId]) === 'cancelled',
        'Product stock restored on cancellation');
    echo "All $checks integration checks passed.\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    if ($created) $pdo->exec("DROP DATABASE `$db`");
    if (is_dir($temp)) {
        foreach (glob($temp . '/*') as $file) { if (is_file($file)) unlink($file); }
        rmdir($temp);
    }
}
