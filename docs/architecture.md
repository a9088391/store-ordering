# 架構與 API

瀏覽器從訂單應用載入 Vue 頁面並呼叫同源 API。訂單應用保存帳號、庫存、訂單、付款意圖及交易歷程。獨立的模擬金流服務保存付款結果、通知事件與派送待辦，以內部 HTTP 回應查詢及送出簽章通知。兩個服務各自使用 PostgreSQL 資料庫與服務帳號。通知與人工查詢共用結算路徑，在一個訂單資料庫交易內更新訂單、庫存與歷程。

- `backend/routes/web.php` 註冊同源 JSON API。登入與登出要帶 `GET /api/session` 回傳的 `csrfToken`，以 `X-CSRF-TOKEN` 送出。登入和登出回應會提供新的 token。
- 請求本文最多 64 KiB。PHP 原生解析的 multipart POST 需要可確認的 `Content-Length`。超限或長度無法確認時回傳 `413 PAYLOAD_TOO_LARGE`。
- Laravel 的 session guard 負責身分，查詢套用門市範圍，PostgreSQL 保障庫存資料約束。庫存資料以明確欄位回傳，後端逐次檢查門市存取權。資料庫 migration 與 PHP HTTP 測試位於 `backend/`。
- `POST /api/orders` 的店員／總部 JSON 包含 `storeId`、`operationKey` 和 `items`；顧客 JSON 不帶 `storeId`，改帶 `recipient: {name, address}`，固定台北出貨點由伺服器決定。姓名 1–100、地址 1–500 個 Unicode 字元，拒絕純空白、控制與格式字元，原值保存及比較。共用明細包含 `productId` 與 `quantity`，最多 100 個不同商品。數值須為 JSON 正整數，最高 `9007199254740991`。同一使用者以相同鍵及內容重送會回原訂單；顧客本文一併核對收件資料。
- 顧客使用 `GET /api/products` 選購，`GET /api/orders` 不傳 `storeId`，清單、詳情及取消限本人。顧客 ECPay 訂單詳情回傳 `recipient` 與 `shipment: null | {status: "pending" | "shipped" | "delivered", history: [{status, occurredAt}]}`；歷程只列已發生的固定節點，時間以 UTC 儲存及傳輸，畫面以臺北時間顯示。總部可按既有授權讀取同一訂單；店員同店讀取規則、跨店及顧客本人隔離維持不變。顧客與店員沒有配送控制。所有角色均不能對顧客單啟動或查詢門市模擬付款。顧客會話的 `draftScope` 是跨登入穩定、資料重建即更換的草稿識別，前端以它隔離待確認本文，避免同號新帳號復原舊世代內容。
- **綠界 ECPay 測試金流 · 模擬物流**：僅本人顧客可透過受 session／CSRF 保護的 `POST /api/orders/{id}/ecpay/checkout` 取得 `{data, checkout}`。第一次持久化付款意圖、Stage 表單快照及 `processing`；API 重送沿用原 UUID 與 20 位十六進位 `MerchantTradeNo`，不表示綠界允許已登錄交易重開。只有 `processing` 回傳 POST 表單，終局 `checkout: null`，瀏覽器核對本人單號、付款識別、金額及固定 `https://payment-stage.ecpay.com.tw/Cashier/AioCheckOut/V5` 後才使用原生表單離站。處理中訂單只有在當頁已明確發起 checkout、且原生表單尚未嘗試提交時可手動重試；提交前清除旗標，查詢、離頁、換單或會話重新確認也清除，不新增持久化狀態。回站及重新進頁的既有付款只提供原交易查詢。
- `POST /api/orders/{id}/ecpay/query` 只查已有意圖並回傳 `{data}`，不建立交易。ECPay 付款詳情增加 `provider: "ecpay"`、`environment: "stage"`、`merchantTradeNo`，原門市模擬付款形狀不變。瀏覽器只因明確操作查單；`/?order=id` 只觸發本人詳情 GET，URL 或回站本身不會更新付款。不明回應只回讀原單，不能自動重送表單。
- Stage 通知 `POST /api/ecpay/notifications` 獨立驗證檢查碼、特店、金額及原交易綁定，再經 Stage HTTPS 查單確認；通知與人工查詢共用有鎖的結果套用。付款成功、扣庫存和唯一待出貨在同一資料庫交易生效；通知重送不重複效果。未知、`SimulatePaid=1`、無法查單都不能確認成功，終局不可反轉。
- 僅總部可經受 session、CSRF 及總部角色保護的 `POST /api/orders/{id}/shipment/ship`、`POST /api/orders/{id}/shipment/deliver` 更新原待出貨紀錄。成功回傳 `{data: 訂單詳情}`；非已付款、沒有原待出貨紀錄或直接從 pending 送達回傳 `409 ORDER_STATE_CONFLICT`。重送沿用同一紀錄及原節點時間，不新增配送資料，也不再扣庫存；若請求結果不明，介面先讀回原訂單，讀回失敗提示「重新讀取訂單詳情」，不自動送第二次。`401`／`419` 要重新確認身分，不自動重送操作。原門市模擬付款及一般 staff/mock 詳情格式不變；只有顧客 ECPay 訂單包含上述配送資料。
- `shipments` 保留付款成功時建立的 `created_at`，新增 nullable `shipped_at` 及 `delivered_at` 保存已發生節點。應用在門市與訂單鎖內限制依 pending→shipped→delivered 推進；資料庫 `CHECK` 約束檢查狀態與節點時間是否一致，以及出貨不早於建立、送達不早於出貨。單靠此 `CHECK` 無法阻止直接寫入者同時填入兩個時間欄位而略過出貨操作。程式碼回滾不會撤銷已保存配送進度；migration rollback 遇到 shipped 或 delivered 資料會拒絕執行，避免遺失歷程。
- Stage 設定由 `ECPAY_STAGE_ENABLED`、`ECPAY_MERCHANT_ID`、`ECPAY_HASH_KEY`、`ECPAY_HASH_IV`、`ECPAY_RETURN_URL` 注入網站；預設關閉，僅接受官方測試特店 `3002607` 與指定通知路徑的 HTTPS URL。排程器不取得 Stage 憑證。實際對外隔離入口須在啟用前確認授權，設定及官方資料入口見 [README](../README.md#綠界-stage-測試付款)。
- 訂單清單的 HTTP 入口驗證分頁與篩選 DTO，訂單查詢負責門市範圍、日期與固定排序，最後以回應 DTO 序列化。
- `GET /api/orders` 可用 `storeId`、`status`、`orderNumber`、`from`、`to`、`page` 和 `perPage` 查詢。`GET /api/orders/{id}` 回傳單筆詳情。`POST /api/orders/{id}/cancel` 取消有效的待付款訂單。所有瀏覽器 POST 都須帶 CSRF token。
- `POST /api/orders/{id}/payment` 發起付款，`POST /api/orders/{id}/payment/query` 查詢並同步同一付款。訂單應用先保存意圖與固定識別，再呼叫模擬金流，每次外呼最長 3 秒。逾時、查無付款或服務無法連線時，可用人工查詢恢復。
- 訂單排程器每分鐘執行 `store-ordering:recover-payments`，以原付款識別補送尚未確認的建立請求。PostgreSQL 在送出前記下已用次數，程序在此時中斷也會占用一次。同一付款最多領取三次額度，每次領取至少間隔一分鐘。確認已建立後會停止補辦，後續結果可用人工查詢同步。
- 總部以 `GET /api/mock-payments` 查詢模擬付款，以 `POST /api/mock-payments/{paymentId}/decision` 提交 `{"status":"paid"}` 或 `{"status":"failed"}`。結果與固定事件一起保存，並可透過 `POST /api/mock-payments/{paymentId}/dispatch` 提交 `{"mode":"immediate"}` 或 `{"mode":"delayed"}`。`202` 回應包含事件識別 `eventId` 及 `mode`，代表已排入派送。既有終局付款在首次派送或重送相同決定時補建事件。
- 模擬金流排程器在啟動當下開始排程，每秒可領取到期通知，每次最多四筆。每筆外呼最多三秒，領取後若尚未記錄成功回應，30 秒租期結束即重新可送。每次嘗試用當下的 Unix 秒數重新簽章，事件識別與原始本文固定。訂單應用的 `POST /api/payment-notifications` 驗證 `X-Payment-Timestamp` 與 `X-Payment-Signature`，簽章為 `timestamp.rawBody` 的 HMAC-SHA256 小寫十六進位，接受前後五分鐘。此機器入口使用驗簽，瀏覽器寫入仍使用 CSRF token。
- 通知使用 `Content-Type: application/json`，必填欄位各出現一次。`eventId` 與 `paymentId` 為 UUID 字串。`orderId` 與 `amount` 為 JSON 正整數，上限 `9007199254740991`。`currency` 為字串 `TWD`，`status` 為終局字串 `paid` 或 `failed`。

  ```json
  {
    "eventId": "b76a4017-0c6d-4c77-96d1-86c7412e15ae",
    "paymentId": "5c101ace-03ca-4809-bcca-25cb78543f1b",
    "orderId": 42,
    "amount": 90,
    "currency": "TWD",
    "status": "paid"
  }
  ```

- 通知與查詢都會核對固定付款綁定，並使用同一訂單交易完成結果。通知成功回傳 `200`，本文為 `{"data":{"eventId":"b76a4017-0c6d-4c77-96d1-86c7412e15ae"}}`。相同事件及本文沿用首次結果。簽章或傳送時間驗證失敗回傳 `403`。本文格式、欄位或事件識別不合法回傳 `422`。事件識別明確且已收過時，異內容即使帶有其他錯誤欄位也會回傳 `409` 並留下異常。付款綁定不符或相反終局也回傳 `409`。具可信付款綁定的異常顯示在原訂單，無法確定綁定時只保留內部稽核紀錄。
- 到期排程每分鐘檢查待付款訂單。庫存查詢與新訂單會依資料庫時間即時處理該店的到期保留；逾期的同鍵重送會先釋放該單並回傳已到期詳情。建單、取消、到期、付款啟動及結果套用使用同一門市的交易鎖，同步訂單、庫存與歷程。處理中的付款繼續保留庫存。
- Session 閒置 30 分鐘或登入滿 8 小時後失效。每 60 秒，同一帳號及同一連線來源各可嘗試登入 5 次。超限時回傳 `429 LOGIN_THROTTLED` 和 `Retry-After`。
- Vue 從門市工作區切換庫存、訂單與總部模擬付款。訂單工作區維護目前門市、篩選、分頁和待確認操作，清單、新增與明細由各自的頁面元件呈現。Vite 建置時執行 TypeScript 型別檢查並產生 Laravel 讀取的資產 manifest。修改前端或後端後，用 `up` 重建對應映像。
- 展示與測試使用不同 Compose 專案、資料庫容器、volume、應用程式密鑰、通知簽章金鑰與 session cookie 名稱。各專案上限為 2 CPU、3 GiB，兩組同時啟動合計上限為 4 CPU、6 GiB。PostgreSQL 及模擬金流僅在各自的 Docker 網路內提供服務。訂單與模擬金流各自擁有資料庫與服務帳號，兩者透過 HTTP 交換付款資料。首次升級執行 `up` 會在各模式的 `.local/` 設定內補建 `payment-notifications.env`，並保留既有應用密鑰、帳密和資料。簽章金鑰只提供給模擬金流排程器和訂單網站。
