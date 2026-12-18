
<?php
require_once __DIR__ . '/auth_check.php';



// 2. 連接資料庫
require_once __DIR__ . '/../backend/config/database.php';
require_once __DIR__ . '/../backend/lib/operations.php';

// 3. 安全輸出
function e($value) {
    return htmlspecialchars(
        (string)($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

// 將商品顏色、尺寸資料安全轉換成文字
function form_list_value($value): string
{
    if (is_string($value) || is_numeric($value)) {
        return (string)$value;
    }

    if (!is_array($value)) {
        return '';
    }

    $items = [];

    array_walk_recursive($value, function ($item) use (&$items) {
        if (is_scalar($item)) {
            $items[] = (string)$item;
        }
    });

    return implode(', ', $items);
}

// 4. CSRF 防護
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$message = '';
$error = '';
$editProduct = null;
$originalStock = null;


// 5. 處理新增、編輯、刪除
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

   if (
    !isset($_SESSION['csrf_token']) ||
    !isset($_POST['csrf_token']) ||
    !hash_equals(
        $_SESSION['csrf_token'],
        $_POST['csrf_token']
    )
) {
    $error = '安全驗證失敗，請重新操作。';
} else {

        $action = $_POST['action'] ?? '';

        try {
            $pdo->beginTransaction();

            // 新增商品
            if ($action === 'add' || $action === 'edit') {

                $id = (int)($_POST['id'] ?? 0);
                $sku = trim($_POST['sku'] ?? '');
                $name = trim($_POST['product_name'] ?? '');
                $category = trim($_POST['category'] ?? '');
                $description = trim($_POST['description'] ?? '');
                $price = $_POST['price'] ?? '';
                // 商品圖片處理
$image = trim($_POST['image_url'] ?? '');

$isUploadedImage = false;
$isExistingImage = false;

// 記錄商品原本的圖片路徑
$oldImage = '';

// 編輯商品時，先讀取原本的圖片路徑
if ($action === 'edit' && $id > 0) {

    $stmt = $pdo->prepare(
        "SELECT image_url, stock
         FROM products
         WHERE id = ?
         AND status != 'deleted'"
    );

    $stmt->execute([$id]);

    $existingProduct = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$existingProduct) {
        throw new Exception('找不到要編輯的商品。');
    }

    $existingImage = $existingProduct['image_url'] ?? '';
    $originalStock = (int)$existingProduct['stock'];
    $oldImage = $existingImage;

    // 沒有輸入新網址，或保留原本網址時，不更換圖片
    if ($image === '' || $image === $existingImage) {
        $image = $existingImage;
        $isExistingImage = true;
    }
}

// 檢查是否有選擇圖片
if (
    isset($_FILES['product_image']) &&
    $_FILES['product_image']['error'] !== UPLOAD_ERR_NO_FILE
) {

    $file = $_FILES['product_image'];

    // 檢查上傳錯誤
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('圖片上傳失敗，請重新選擇圖片。');
    }

    // 限制 5MB
    if ($file['size'] > 5 * 1024 * 1024) {
        throw new Exception('圖片不能超過 5MB。');
    }

    // 檢查實際 MIME 類型
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($file['tmp_name']);

    $allowedTypes = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp'
    ];

    if (!isset($allowedTypes[$mimeType])) {
        throw new Exception('只允許 JPG、PNG、WEBP 圖片。');
    }

    // 再次確認檔案確實是圖片
    $imageInfo = @getimagesize($file['tmp_name']);

    if (
        $imageInfo === false ||
        $imageInfo['mime'] !== $mimeType
    ) {
        throw new Exception('圖片檔案內容不正確。');
    }

    // 圖片儲存資料夾
    $uploadDir = dirname(__DIR__) . '/uploads/products/';

    if (
        !is_dir($uploadDir) ||
        !is_writable($uploadDir)
    ) {
        throw new Exception('圖片資料夾不存在或沒有寫入權限。');
    }

    // 自動產生唯一檔名
    $fileName = bin2hex(random_bytes(16))
        . '.'
        . $allowedTypes[$mimeType];

    $targetPath = $uploadDir . $fileName;

    // 移動圖片至正式資料夾
    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        throw new Exception('圖片儲存失敗，請檢查資料夾權限。');
    }

    // 儲存網站可讀取的圖片路徑
    $image = '/GUAMY/uploads/products/' . $fileName;

    $isUploadedImage = true;
}
                $stock = filter_var(
                    $_POST['stock'] ?? null,
                    FILTER_VALIDATE_INT
                );
                // Existing inventory is changed only from the inventory ledger screen.
                if ($action === 'edit' && $originalStock !== null) {
                    $stock = $originalStock;
                }
                $label = trim($_POST['label'] ?? '');
                $status = $_POST['status'] ?? 'active';

                $colors = array_filter(
                    array_map('trim', explode(',', $_POST['colors'] ?? ''))
                );

                $sizes = array_filter(
                    array_map('trim', explode(',', $_POST['sizes'] ?? ''))
                );

                if (
                    $sku === '' ||
                    $name === '' ||
                    !is_numeric($price) ||
                    (float)$price < 0 ||
                    $stock === false ||
                    $stock === null ||
                    $stock < 0
                ) {
                    throw new Exception('請確認商品貨號、名稱、價格及庫存。');
                }

                if (!in_array($status, ['active', 'inactive'], true)) {
                    throw new Exception('商品狀態不正確。');
                }

                // 商品圖片網址安全驗證
if (
    $image !== '' &&
    !$isUploadedImage &&
    !$isExistingImage
) {

    $imageUrl = filter_var($image, FILTER_VALIDATE_URL);
    $imageParts = parse_url($image);

    if (
        !$imageUrl ||
        !$imageParts ||
        !isset($imageParts['scheme']) ||
        !isset($imageParts['host']) ||
        !in_array(
            strtolower($imageParts['scheme']),
            ['http', 'https'],
            true
        )
    ) {
        throw new Exception(
            '商品圖片網址不安全，請使用有效的 HTTP 或 HTTPS 網址。'
        );
    }
}

                $colorsJson = json_encode(
                    array_values($colors),
                    JSON_UNESCAPED_UNICODE
                );

                $sizesJson = json_encode(
                    array_values($sizes),
                    JSON_UNESCAPED_UNICODE
                );

                if ($action === 'add') {

                    $sql = "INSERT INTO products
                    (
                        sku, product_name, category, description,
                        price, image_url, stock, status, label,
                        colors, sizes
                    )
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

                    $stmt = $pdo->prepare($sql);

                    $stmt->execute([
                        $sku, $name, $category, $description,
                        $price, $image, $stock, $status, $label,
                        $colorsJson, $sizesJson
                    ]);

                    $newProductId = (int)$pdo->lastInsertId();
                    if ($stock > 0) {
                        recordInventoryMovement(
                            $pdo,
                            $newProductId,
                            (int)$stock,
                            'opening',
                            'product',
                            $newProductId,
                            (string)($_SESSION['admin_username'] ?? 'admin')
                        );
                    }
                    recordAdminActivity($pdo, 'product.create', 'product', $newProductId, [
                        'sku' => $sku,
                        'initial_stock' => (int)$stock,
                    ]);

                    $message = '商品新增成功！';

                } else {

                    if ($id < 1) {
                        throw new Exception('商品編號錯誤。');
                    }

                    $sql = "UPDATE products SET
                        sku = ?,
                        product_name = ?,
                        category = ?,
                        description = ?,
                        price = ?,
                        image_url = ?,
                        stock = ?,
                        status = ?,
                        label = ?,
                        colors = ?,
                        sizes = ?
                        WHERE id = ?";

                    $stmt = $pdo->prepare($sql);

                    $stmt->execute([
    $sku, $name, $category, $description,
    $price, $image, $stock, $status, $label,
    $colorsJson, $sizesJson, $id
]);

recordAdminActivity($pdo, 'product.update', 'product', $id, [
    'sku' => $sku,
    'name' => $name,
]);

// ======================================
// 安全清理已被替換的舊商品圖片
// ======================================

if (
    $oldImage !== '' &&
    $oldImage !== $image
) {

    // 只處理 GUAMY 自動上傳的圖片路徑
    $imagePrefix = '/GUAMY/uploads/products/';

    if (strpos($oldImage, $imagePrefix) === 0) {

        $oldFileName = substr(
            $oldImage,
            strlen($imagePrefix)
        );

        // 只允許系統產生的隨機檔名
        if (
            preg_match(
                '/^[a-f0-9]{32}\.(jpg|png|webp)$/i',
                $oldFileName
            )
        ) {

            // 確認其他商品沒有使用這張圖片
            $checkImage = $pdo->prepare(
                "SELECT COUNT(*)
                 FROM products
                 WHERE image_url = ?"
            );

            $checkImage->execute([$oldImage]);

            $imageUsageCount = (int)$checkImage->fetchColumn();

            if ($imageUsageCount === 0) {

                $uploadDir = dirname(__DIR__) . '/uploads/products/';

                $oldFilePath = $uploadDir . $oldFileName;

                if (is_file($oldFilePath)) {

                    if (!@unlink($oldFilePath)) {
                        error_log(
                            'GUAMY 舊商品圖片清理失敗：' . $oldFileName
                        );
                    }
                }
            }
        }
    }
}

$message = '商品更新成功！';
                }
            }

            // 刪除商品：採用軟刪除，保留歷史訂單資料
            if ($action === 'delete') {

                $id = (int)($_POST['id'] ?? 0);

                if ($id < 1) {
                    throw new Exception('商品編號錯誤。');
                }

                $stmt = $pdo->prepare(
                    "UPDATE products SET status = 'deleted' WHERE id = ?"
                );

                $stmt->execute([$id]);

                recordAdminActivity($pdo, 'product.delete', 'product', $id);

                $message = '商品已移至刪除狀態。';
            }
// ======================================
// 商品還原功能
// ======================================
if ($action === 'restore') {

    $id = (int)($_POST['id'] ?? 0);

    if ($id < 1) {
        throw new Exception('商品編號錯誤。');
    }

    // 只允許還原已刪除的商品
    $stmt = $pdo->prepare(
        "UPDATE products
         SET status = 'active'
         WHERE id = ?
         AND status = 'deleted'"
    );

    $stmt->execute([$id]);

                recordAdminActivity($pdo, 'product.restore', 'product', $id);

    if ($stmt->rowCount() > 0) {
        $message = '商品還原成功！已重新上架。';
    } else {
        throw new Exception('商品不存在或目前不是已刪除狀態。');
    }
}
            // 商品上下架
            if ($action === 'toggle') {

                $id = (int)($_POST['id'] ?? 0);
                $status = $_POST['status'] ?? '';

                if (
                    $id < 1 ||
                    !in_array($status, ['active', 'inactive'], true)
                ) {
                    throw new Exception('商品狀態錯誤。');
                }

                $stmt = $pdo->prepare(
                    "UPDATE products SET status = ? WHERE id = ?"
                );

                $stmt->execute([$status, $id]);

                recordAdminActivity($pdo, 'product.status_update', 'product', $id, ['status' => $status]);

                $message = '商品狀態更新成功！';
            }

            $pdo->commit();

        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log($ex->getMessage());
            $error = '資料庫操作失敗，請確認商品貨號是否重複。';

        } catch (Exception $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $ex->getMessage();
        }
    }
}

// 6. 讀取編輯商品
if (isset($_GET['edit'])) {

    $id = (int)$_GET['edit'];

    $stmt = $pdo->prepare(
        "SELECT * FROM products WHERE id = ? AND status != 'deleted'"
    );

    $stmt->execute([$id]);

    $editProduct = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($editProduct) {
        $editProduct['colors'] = json_decode(
            $editProduct['colors'] ?? '[]',
            true
        ) ?: [];

        $editProduct['sizes'] = json_decode(
            $editProduct['sizes'] ?? '[]',
            true
        ) ?: [];
    }
}

// 7. 搜尋商品
$keyword = trim($_GET['keyword'] ?? '');

$sql = "SELECT * FROM products WHERE 1=1";
$params = [];

if ($keyword !== '') {
    $sql .= " AND (
        product_name LIKE ?
        OR sku LIKE ?
        OR category LIKE ?
    )";

    $search = "%{$keyword}%";
    $params = [$search, $search, $search];
}

$sql .= " ORDER BY id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$products = $stmt->fetchAll(PDO::FETCH_ASSOC);

// 8. 統計商品
$total = count($products);
$activeCount = 0;
$inactiveCount = 0;

foreach ($products as $product) {
    if ($product['status'] === 'active') {
        $activeCount++;
    }

    if ($product['status'] === 'inactive') {
        $inactiveCount++;
    }
}

$form = $editProduct ?: [
    'id' => '',
    'sku' => '',
    'product_name' => '',
    'category' => '',
    'description' => '',
    'price' => '',
    'image_url' => '',
    'stock' => 0,
    'status' => 'active',
    'label' => '',
    'colors' => [],
    'sizes' => []
];
?>

<!DOCTYPE html>
<html lang="zh-TW">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>GUAMY 商品管理系統</title>

<style>
:root {
    --brand-primary: #641C32;
    --brand-dark: #39101F;
    --brand-accent: #C4A46A;
    --bg-soft: #F8F5F0;
    --text-dark: #30252A;
    --border: #E8DDD4;
    --white: #FFFFFF;
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, "Noto Sans TC", sans-serif;
    background: var(--bg-soft);
    color: var(--text-dark);
}

header {
    background: var(--brand-dark);
    color: var(--white);
    padding: 24px 5%;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.logo {
    color: var(--brand-accent);
    font-size: 30px;
    font-weight: bold;
    letter-spacing: 5px;
}

header a {
    color: var(--white);
    text-decoration: none;
}

main {
    max-width: 1450px;
    margin: 40px auto;
    padding: 0 24px;
}

h1 {
    color: var(--brand-primary);
}

.subtitle {
    color: #897D77;
    margin-bottom: 30px;
}

.stats {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 24px;
    margin-bottom: 30px;
}

.stat-card,
.panel {
    background: var(--white);
    border: 1px solid var(--border);
    padding: 24px;
}

.stat-card span {
    color: #897D77;
}

.stat-card strong {
    display: block;
    color: var(--brand-primary);
    font-size: 30px;
    margin-top: 12px;
}

.panel {
    margin-bottom: 28px;
}

.panel h2 {
    color: var(--brand-primary);
    margin-top: 0;
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 18px;
}

.field {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.field.full {
    grid-column: 1 / -1;
}

input, select, textarea {
    width: 100%;
    padding: 12px;
    border: 1px solid var(--border);
    border-radius: 4px;
    font-size: 14px;
}

textarea {
    min-height: 90px;
    resize: vertical;
}

button, .button {
    border: 0;
    padding: 11px 18px;
    background: var(--brand-primary);
    color: var(--white);
    cursor: pointer;
    border-radius: 4px;
    text-decoration: none;
    display: inline-block;
}

button:hover, .button:hover {
    background: var(--brand-dark);
}

.secondary {
    background: #81736D;
}

.danger {
    background: #9C3434;
}

.success {
    color: #256029;
    background: #E8F5E9;
    padding: 14px;
    margin-bottom: 20px;
}

.error {
    color: #9C3434;
    background: #FCE8E8;
    padding: 14px;
    margin-bottom: 20px;
}

.search {
    display: flex;
    gap: 10px;
    margin-bottom: 20px;
}

.search input {
    max-width: 400px;
}

.table-wrap {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 850px;
}

th {
    background: var(--brand-dark);
    color: var(--white);
    padding: 15px;
    text-align: left;
}

td {
    padding: 14px;
    border-bottom: 1px solid var(--border);
}

td img {
    width: 65px;
    height: 75px;
    object-fit: cover;
}

.status-active {
    color: #26723A;
    font-weight: bold;
}

.status-inactive,
.status-deleted {
    color: #A04B4B;
    font-weight: bold;
}

.actions {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.actions button,
.actions a {
    padding: 8px 10px;
    font-size: 12px;
}

@media (max-width: 768px) {
    .stats {
        grid-template-columns: 1fr;
    }

    .form-grid {
        grid-template-columns: 1fr;
    }

    .field.full {
        grid-column: auto;
    }

    header {
        padding: 18px;
    }

    main {
        padding: 0 14px;
    }
}
</style>
</head>

<body>

<header>
    <div class="logo">GUAMY.</div>
    <div>
        <span>PRODUCT MANAGEMENT</span>
        &nbsp; | &nbsp;
        <a href="orders.php">訂單管理</a>
        &nbsp; | &nbsp;
        <a href="logout.php">管理員登出</a>
    </div>
</header>

<main>

<h1>商品管理</h1>

<p class="subtitle">
    GUAMY 精品女裝｜商品資料管理系統
</p>

<?php if ($message !== ''): ?>
    <div class="success"><?= e($message) ?></div>
<?php endif; ?>

<?php if ($error !== ''): ?>
    <div class="error"><?= e($error) ?></div>
<?php endif; ?>

<section class="stats">

    <div class="stat-card">
        <span>目前搜尋結果</span>
        <strong><?= $total ?></strong>
    </div>

    <div class="stat-card">
        <span>上架商品</span>
        <strong><?= $activeCount ?></strong>
    </div>

    <div class="stat-card">
        <span>下架商品</span>
        <strong><?= $inactiveCount ?></strong>
    </div>

</section>

<!-- 新增與編輯商品 -->

<section class="panel">

<h2>
    <?= $editProduct ? '編輯商品' : '新增商品' ?>
</h2>

<form method="POST" enctype="multipart/form-data">

<input type="hidden" name="csrf_token"
value="<?= e($_SESSION['csrf_token']) ?>">

<input type="hidden" name="action"
value="<?= $editProduct ? 'edit' : 'add' ?>">

<input type="hidden" name="id"
value="<?= e($form['id']) ?>">

<div class="form-grid">

    <div class="field">
        <label>商品貨號 *</label>
        <input name="sku" required
        value="<?= e($form['sku']) ?>"
        placeholder="例如：GU-001">
    </div>

    <div class="field">
        <label>商品名稱 *</label>
        <input name="product_name" required
        value="<?= e($form['product_name']) ?>"
        placeholder="商品名稱">
    </div>

    <div class="field">
        <label>商品分類</label>
        <input name="category"
        value="<?= e($form['category']) ?>"
        placeholder="例如：洋裝">
    </div>

    <div class="field">
        <label>商品價格 *</label>
        <input type="number" name="price"
        min="0" step="0.01" required
        value="<?= e($form['price']) ?>">
    </div>

    <div class="field">
        <label>庫存數量 *</label>
        <input type="number" name="stock"
        min="0" required
        <?= $editProduct ? 'readonly aria-describedby="stock-management-note"' : '' ?>
        value="<?= e($form['stock']) ?>">
        <?php if ($editProduct): ?>
            <small id="stock-management-note">請至庫存管理調整數量，系統會保留異動紀錄。</small>
        <?php endif; ?>
    </div>

    <div class="field">
        <label>商品標籤</label>
        <input name="label"
        value="<?= e($form['label']) ?>"
        placeholder="例如：NEW">
    </div>

    <!-- 商品圖片網址 -->
<div class="field full">
    <label>商品圖片網址（選填）</label>

    <input type="text" name="image_url"
    value="<?= e($form['image_url']) ?>"
    placeholder="https://example.com/image.jpg">
</div>

<!-- 本機圖片上傳 -->
<div class="field full">
    <label>從電腦選擇商品圖片</label>

    <input
        type="file"
        name="product_image"
        id="product_image"
        accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
    >

    <small>支援 JPG、PNG、WEBP，單張圖片限制 5MB。</small>

    <div style="margin-top:12px;">
        <img
            id="image_preview"
            src=""
            alt="商品圖片預覽"
            style="display:none;width:150px;height:180px;object-fit:cover;border:1px solid #E8DDD4;border-radius:6px;"
        >
    </div>
</div>

    <div class="field">
        <label>商品顏色（使用逗號分隔）</label>
        <input name="colors"
    value="<?= e(form_list_value($form['colors'] ?? '')) ?>"
    placeholder="黑色, 白色, 酒紅色">
    </div>

    <div class="field">
        <label>商品尺寸（使用逗號分隔）</label>
        <input name="sizes"
        value="<?= e(form_list_value($form['sizes'] ?? '')) ?>"
        placeholder="S, M, L, XL">
    </div>

    <div class="field">
        <label>商品狀態</label>
        <select name="status">
            <option value="active"
            <?= $form['status'] === 'active' ? 'selected' : '' ?>>
                上架
            </option>

            <option value="inactive"
            <?= $form['status'] === 'inactive' ? 'selected' : '' ?>>
                下架
            </option>
        </select>
    </div>

    <div class="field full">
        <label>商品介紹</label>
        <textarea name="description"><?= e($form['description']) ?></textarea>
    </div>

    <div class="field full">
        <div class="actions">
            <button type="submit">
                <?= $editProduct ? '儲存商品修改' : '新增商品' ?>
            </button>

            <?php if ($editProduct): ?>
                <a href="products.php" class="button secondary">
                    取消編輯
                </a>
            <?php endif; ?>
        </div>
    </div>

</div>

</form>
</section>

<!-- 商品列表 -->

<section class="panel">

<h2>商品列表</h2>

<form method="GET" class="search">

    <input type="text" name="keyword"
    value="<?= e($keyword) ?>"
    placeholder="搜尋商品名稱、貨號或分類">

    <button type="submit">搜尋</button>

    <a href="products.php" class="button secondary">清除</a>

</form>

<div class="table-wrap">

<table>

<thead>
<tr>
    <th>圖片</th>
    <th>商品貨號</th>
    <th>商品名稱</th>
    <th>分類</th>
    <th>價格</th>
    <th>庫存</th>
    <th>狀態</th>
    <th>操作</th>
</tr>
</thead>

<tbody>

<?php if (count($products) > 0): ?>

<?php foreach ($products as $product): ?>

<tr>

<td>
    <?php if (!empty($product['image_url'])): ?>
        <img src="<?= e($product['image_url']) ?>"
        alt="<?= e($product['product_name']) ?>">
    <?php else: ?>
        無圖片
    <?php endif; ?>
</td>

<td><?= e($product['sku']) ?></td>

<td><?= e($product['product_name']) ?></td>

<td><?= e($product['category']) ?></td>

<td>
    NT$ <?= number_format((float)$product['price']) ?>
</td>

<td><?= (int)$product['stock'] ?></td>

<td>
    <?php
    $statusText = [
        'active' => '上架中',
        'inactive' => '已下架',
        'deleted' => '已刪除'
    ];

    $statusClass = [
        'active' => 'status-active',
        'inactive' => 'status-inactive',
        'deleted' => 'status-deleted'
    ];

    $currentStatus = $product['status'];
    ?>

    <span class="<?= e($statusClass[$currentStatus] ?? '') ?>">
        <?= e($statusText[$currentStatus] ?? '未知') ?>
    </span>
</td>

<td>

<div class="actions">

    <?php if ($currentStatus !== 'deleted'): ?>

        <a class="button"
        href="products.php?edit=<?= (int)$product['id'] ?>">
            編輯
        </a>

        <form method="POST">

            <input type="hidden" name="csrf_token"
            value="<?= e($_SESSION['csrf_token']) ?>">

            <input type="hidden" name="id"
            value="<?= (int)$product['id'] ?>">

            <input type="hidden" name="action"
            value="toggle">

            <input type="hidden" name="status"
            value="<?= $currentStatus === 'active' ? 'inactive' : 'active' ?>">

            <button type="submit">
                <?= $currentStatus === 'active' ? '下架' : '上架' ?>
            </button>

        </form>

        <form method="POST"
        onsubmit="return confirm('確定要刪除這項商品嗎？');">

            <input type="hidden" name="csrf_token"
            value="<?= e($_SESSION['csrf_token']) ?>">

            <input type="hidden" name="id"
            value="<?= (int)$product['id'] ?>">

            <input type="hidden" name="action"
            value="delete">

            <button type="submit" class="danger">
                刪除
            </button>

        </form>

    <?php else: ?>

    <span>已移至刪除狀態</span>

    <form method="POST">
        <input type="hidden" name="csrf_token"
               value="<?= e($_SESSION['csrf_token']) ?>">

        <input type="hidden" name="id"
               value="<?= (int)$product['id'] ?>">

        <input type="hidden" name="action"
               value="restore">

        <button type="submit"
                onclick="return confirm('確定要還原這項商品嗎？')">
            還原商品
        </button>
    </form>

<?php endif; ?>
</div>

</td>

</tr>

<?php endforeach; ?>

<?php else: ?>

<tr>
    <td colspan="8">目前沒有商品資料。</td>
</tr>

<?php endif; ?>

</tbody>
</table>

</div>
</section>

</main>
<script>
const imageInput = document.getElementById('product_image');
const imagePreview = document.getElementById('image_preview');

imageInput.addEventListener('change', function () {

    const file = this.files[0];

    if (!file) {
        imagePreview.src = '';
        imagePreview.style.display = 'none';
        return;
    }

    if (file.size > 5 * 1024 * 1024) {
        alert('圖片不能超過 5MB！');
        this.value = '';
        imagePreview.style.display = 'none';
        return;
    }

    const allowedTypes = [
        'image/jpeg',
        'image/png',
        'image/webp'
    ];

    if (!allowedTypes.includes(file.type)) {
        alert('只允許 JPG、PNG、WEBP 圖片！');
        this.value = '';
        imagePreview.style.display = 'none';
        return;
    }

    const imageUrl = URL.createObjectURL(file);

    imagePreview.src = imageUrl;
    imagePreview.style.display = 'block';
});
</script>
</body>
</html>
