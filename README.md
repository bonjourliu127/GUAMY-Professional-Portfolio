# GUAMY｜營運電商專案

GUAMY 是以 PHP、PDO、MySQL、HTML、CSS 與 JavaScript 製作的女裝電商示範專案，涵蓋商品瀏覽、訪客／會員下單、會員訂單、管理後台、物流追蹤、退款紀錄、庫存異動與管理操作稽核。

目前結帳方式為**貨到付款**，已支援商品規格別 SKU 與獨立庫存。後台可記錄退款申請與人工退款結果，但尚未串接信用卡金流、物流商 API 或電子發票；正式營運前需依商家需求串接並完成法規、資安及資料保護檢核。

## 需求

- PHP 8.1 以上，啟用 PDO MySQL、Fileinfo、JSON、Mbstring
- MySQL 8.0 以上
- Apache 或 Nginx，網站根目錄指向此專案
- MAMP 本機環境可使用 MySQL port `8889`

## 全新安裝

1. 先在 MAMP/phpMyAdmin 或主機控制台建立資料庫；共享主機也要建立專用資料庫使用者並授權給該資料庫。SQL 腳本不再寫死資料庫名稱，匯入前請先選取目標資料庫：

   ```sh
   mysql -h 127.0.0.1 -P 8889 -u root -p GUAMY_DB < database/schema.sql
   ```

2. 本機 MAMP 可複製 `backend/config/local.example.php` 為 `backend/config/local.php`，再填入資料庫帳號密碼；`local.php` 已排除於 Git。正式環境請設定 `APP_ENV=production` 及 `GUAMY_DB_HOST`、`GUAMY_DB_PORT`、`GUAMY_DB_NAME`、`GUAMY_DB_USER`、`GUAMY_DB_PASSWORD` 環境變數。正式環境需使用專用資料庫帳號，只授予此資料庫所需權限。`.env.example` 僅供參考，PHP 不會自動載入它。

3. 建立第一個管理員。此指令只允許在 CLI 執行：

   ```sh
   php backend/create_admin.php store-owner
   ```

   指令會以隱藏輸入方式要求密碼；至少 12 個字元。角色可選 `owner`、`manager`、`catalog`、`fulfillment` 或 `finance`，預設為 `owner`。不要把這個初始化指令公開成網站頁面。

4. 確認 `uploads/products/` 可由 PHP 寫入。正式主機上只開放必要的上傳目錄權限。

5. 將專案放在網站的 `/GUAMY/` 路徑（例如 `public_html/GUAMY/`），再開啟 `/GUAMY/portfolio.html` 查看作品說明，或 `/GUAMY/index.html` 體驗商店。前台商品 API 與示範圖片路徑目前以 `/GUAMY/` 為基準。

可選擇匯入 `database/demo_seed.sql` 建立示範商品與規格庫存：

```sh
mysql -h 127.0.0.1 -P 8889 -u root -p GUAMY_DB < database/demo_seed.sql
```

此腳本使用 `INSERT IGNORE`，不會覆寫同 SKU 的既有資料。

## 既有資料庫升級

先備份資料庫，再依序執行一次：

```sh
mysql -h 127.0.0.1 -P 8889 -u root -p GUAMY_DB < database/migrations/001_operational_ledgers.sql
mysql -h 127.0.0.1 -P 8889 -u root -p GUAMY_DB < database/migrations/002_product_variants.sql
mysql -h 127.0.0.1 -P 8889 -u root -p GUAMY_DB < database/migrations/003_demo_catalog_image_paths.sql
```

升級新增庫存異動、管理操作紀錄、規格 SKU 庫存及登入失敗鎖定，並以升級當下商品庫存建立期初紀錄。第三支遷移只更新兩筆已知 Demo SKU 的圖片路徑，不改商品、價格或庫存。既有規格庫存歷史無法回溯。先在商品管理設定可選尺寸與顏色，再到「規格 SKU」按實際盤點數量建立每個 SKU；新增第一個規格後，該商品下單即改用 SKU 庫存，原商品總庫存不會自動分配。無規格商品則在「庫存管理」盤點。商品編輯頁不再直接修改既有庫存。

## 後台營運流程

1. 商品管理建立商品、價格、圖片、尺寸與顏色。新增商品時設定期初數量。
2. 規格 SKU 頁為尺寸／顏色建立獨立貨號與盤點數量；無規格商品在庫存管理輸入盤點後數量和原因。系統以交易鎖定商品或 SKU，記錄數量差異。
3. 訂單管理處理新訂單。訪客下單會由後端重新讀取商品價格、規格和庫存，建立訂單、扣庫存並記錄銷售異動。
4. 貨到付款需在實際收款後確認付款；取消未付款訂單會回補庫存並保留異動紀錄。
5. 物流管理登記承運資訊與配送狀態；狀態異動會記錄管理員和時間。
6. 退款管理建立申請、登記人工退款結果；商品完成退回驗收後才允許回補庫存。
7. 操作紀錄頁查看訂單、退款、物流和庫存調整摘要。

## 儀表板營收口徑

- **有效訂單金額**：排除已取消訂單的訂單總額，仍包含尚未收款的貨到付款訂單。
- **淨收款**：只統計已付款、部分退款及全額退款訂單，並扣除已完成退款紀錄。
- 目前儀表板為全期間總覽；如需月營收、稅務報表或會計對帳，應另行實作日期區間、付款對帳和正式發票流程。

## 本機整合測試

在本機 MAMP MySQL 啟動後，使用 PHP 8.1 以上執行 `php tests/integration.php`。
需啟用 PDO MySQL、cURL、Mbstring，並讓本機帳號具備建立及刪除測試資料庫的權限。
測試會建立隨機命名的獨立資料庫，透過本機暫時伺服器驗證訂單、物流、付款狀態、退款及庫存，結束時清除測試資料庫。測試不支援正式環境。

GitHub Actions 的 `PHP integration tests` 工作流程會在推送及建立或更新 Pull Request 時，使用獨立 MySQL 服務執行 PHP 語法檢查與整合測試。測試服務使用暫時性的測試帳密。

`Flutter checks` 工作流程會安裝指定版本的 Flutter，依鎖定檔安裝套件，並執行手機版靜態分析與單元測試。

## 安全與部署

- 管理員建立只允許 CLI；管理後台表單使用 CSRF Token，登入採每帳號與來源 IP 的失敗鎖定，資料庫操作使用 PDO 預備語句。
- 管理員角色為 `owner`、`manager`、`catalog`、`fulfillment`、`finance`；停用帳號與角色變更會在每次後台請求重新核對。
- 資料庫帳密由環境變數提供；切勿在正式環境使用 MAMP 的 `root` 帳號或預設密碼。
- 正式部署必須使用 HTTPS、關閉 PHP 錯誤輸出、限制上傳目錄執行權限、設定資料庫備份與還原演練。
- 建議公開 Demo 使用匿名化種子資料、限制個資保存，並定期重置訂單資料。
- Apache `.htaccess` 規則限制資料庫腳本與隱藏檔公開，並禁止上傳目錄執行 PHP；Nginx 部署需在站台設定中加入相同的拒絕規則。

## 展示建議

說明一次端到端訂單：前台挑規格 → API 重新驗價與庫存 → 資料庫交易建單 → 後台出貨 → 會員追蹤 → 退款與退貨回補。特別說明交易鎖、狀態轉換、庫存異動帳本、管理員操作留痕，以及目前貨到付款和人工物流／退款的範圍。
