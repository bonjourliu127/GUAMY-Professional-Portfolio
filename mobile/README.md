# GUAMY 手機版

Flutter 商品瀏覽、搜尋、分類、規格選擇、購物袋與貨到付款結帳。購物袋目前保留於 App 執行期間。

結帳會向 `backend/api/orders.php` 建立真實訂單並扣除庫存。支援宅配與手動填寫超商門市名稱及地址。價格與庫存由後端重新驗證，成功後顯示訂單編號並清空購物袋。離線示範商品無法送單。送出結果不明時，請先查詢網站訂單，避免重複送單。

## 本機執行

先在 MAMP 啟動 Apache 與 MySQL，確認網站的 `/GUAMY/backend/api/products.php` 能回傳商品資料。預設使用 MAMP 的 8888 埠。從本目錄執行

```sh
flutter run -d "iPhone Duo"
```

若 Apache 使用其他埠或正式網站網址，可指定網站根網址，例如

```sh
flutter run -d "iPhone Duo" --dart-define=GUAMY_BASE_URL=http://localhost:80/GUAMY/
```

Android 模擬器預設使用 `10.0.2.2:8888` 連回 Mac。實體手機需使用手機能連到的網站位址。正式部署請使用 HTTPS 網址。

連線失敗時首次開啟會顯示附帶的離線示範商品。按重新整理可重新連線。已載入的商品在更新失敗時會保留並顯示提示。
