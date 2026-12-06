# 啟動、展示與測試

以下命令皆從專案根目錄執行。展示環境的初始化、帳號與初始庫存見[專案首頁](../README.md#本機啟動)和下方的展示路線。

## 顧客下單與本人查單

展示站使用 `.local/demo/accounts.json`；隔離站 `http://127.0.0.1:8011` 使用 `.local/test/accounts.json`。兩站均有 `customer1@example.test`、`customer2@example.test`，密碼只從所屬環境的本機檔案取得。既有資料再次 `up` 會保留原店員／總部密碼並補齊顧客帳號，不需 `reset`。

1. 以第一位顧客登入，在「選購商品」選濾掛咖啡並填數量，輸入合成收件姓名與地址。姓名 1–100 字、地址 1–500 字，不可只有空白或含控制／格式字元。固定台北出貨點由後端決定，不能自行切換。
2. 按「建立訂單」，核對待付款、後端金額、品項、收件資料與保留紀錄。全部品項有貨才成立；缺貨時整筆拒絕。顧客付款使用綠界 Stage，這張單不可使用店員／總部的模擬付款。
3. 從「我的訂單」按單號查回明細，取消待付款訂單，再返回清單核對已取消及一次釋放。未發起付款的訂單滿 15 分鐘依既有到期規則釋放。
4. 登出、改用第二位顧客登入，確認清單及直接查詢第一位顧客的 `/api/orders/<單號>` 均不會取得他人資料；畫面無門市庫存或總部模擬付款入口。每位顧客可建立並查回自己的訂單。

建單結果不明時，不要另開新單。在原分頁用原帳號回到「選購商品」，按「確認同一筆訂單」；原操作鍵、品項、數量與收件資料會保持不變。重新載入或恢復登入不會自動重送，不同帳號也不會讀取彼此的待確認本文；重設後的顧客帳號不會復原重設前的本文。取消結果不明時只會重新讀取原訂單；請依最新狀態操作。顧客流程驗證後以取消清理待付款測試單，不要發起付款。

## 綠界 Stage 付款驗證

結帳及展示標示：**綠界 ECPay 測試金流 · 模擬物流**。啟用前提及五個 `ECPAY_*` 設定見 [README](../README.md#綠界-stage-測試付款)。隔離 HTTPS 主機與公開通知路徑必須先確認授權；不要把整個本機站台公開。

本機 `npm run test:browser` 沿用完整門市／顧客套件，先以真實 8011 登入、建單、讀取本人與拒絕他人回站，再檢查 Stage 關閉時的實際 503 與原單狀態。供應商頁面及後續 ECPay 回應使用 `frontend/tests/ecpay.mjs` 的 route fixture：只攔截固定官方 Stage action，阻擋其他 HTTPS 請求。驗證首次原生 POST、尚未提交表單前的同交易手動重試，以及 Stage 重複交易拒絕後回站只查原單；離頁、換單、查單失敗與 419 不得恢復表單重試。另驗證錯交易拒絕、終局入口及待出貨顯示，並跑 320／390／480／481／1280 寬版面。合成原單仍待付款，以本人取消清理。這些是前端受控結果，不能當作 Stage 實際付款、通知或查單成功的證據。

另行取得授權後，實際 Stage 驗收路線如下：

1. 使用合成收件資料建單，記下原單號、金額及保留量，確認「綠界 ECPay 測試金流 · 模擬物流」。按「前往綠界測試付款」，使用[官方測試卡及測試特店資料](https://developers.ecpay.com.tw/2856/)，不保存卡資料或密鑰。
2. 完成測試卡交易後回到原單，確認回站只讀本人詳情，不自動查單；手動查詢後比對原 `MerchantTradeNo`、付款結果、一次庫存扣除及唯一待出貨。總部可查同單，但不能代顧客付款。
3. 總部以已登入的 HQ 帳號，從同一張已付款訂單詳情依序按「模擬出貨」及「標記已送達」。登出後以原顧客帳號從「我的訂單」查回同一單號，核對收件資料、狀態與歷程；確認付款後只扣一次訂購量，出貨與送達不再異動庫存。
4. 分別保留真實 Stage 結帳、HTTPS 通知及伺服器查單的去敏證據。`SimulatePaid=1` 僅證明通知連通；缺少真實測試卡交易或可信查單，不得記為付款成功。
5. 關閉付款頁、查單逾時、綠界無法使用或查無交易時，確認仍在處理中、庫存保持保留，只手動查詢原交易。不能假設已登錄交易可重新開啟：若綠界回報同編號重複，返回原單查詢，不再送表單、不換交易或另建單。只有當頁明確結帳但尚未原生提交的失敗可手動重試原表單。未知結果不取消、不釋放庫存；可信失敗才釋放，不建立出貨。通知重送、錯簽、錯金額及通知／查單併發的本機 PostgreSQL 證據與外部證據分開保存。

## 模擬物流驗證

結帳及展示標示：**綠界 ECPay 測試金流 · 模擬物流**。Stage 付款沿用上一節，只有已獲授權時才執行；本機受控 fixture 不會提交另一筆 Stage 交易，也不能代替真實 Stage 付款證據。

### 本機 HTTP 與重啟

需要 Docker、Docker Compose、Python 3.9 以上及已啟動的 `./bin/local test up`（8011）。工具使用 Python 標準庫建立專用 `shipment_http_<12hex>` PostgreSQL schema 和 loopback `127.0.0.1:8013` fixture，並以同一訂單應用映像執行真實登入、HTTP、CSRF、API 與資料庫操作。fixture 只替換外部付款查單回應並攔截 Stage 頁面，不連接 ECPay；因此它不能作為新的 Stage 刷卡證據。setup 輸出的 state、帳號及環境檔位於私有臨時目錄，權限為 `0600`（目錄為私有），勿貼出、複製至公開位置或提交。

```sh
./bin/local test up
python3 bin/shipment-fixture.py setup
```

從 setup 輸出複製 `STATE=...` 的完整路徑設定為 shell 變數；依輸出位置替換範例中的 placeholder：

```sh
shipment_state="<setup 輸出的 STATE 完整路徑>"
python3 bin/shipment-fixture.py verify "$shipment_state"
python3 bin/shipment-fixture.py restart-check "$shipment_state"
```

需要瀏覽器端驗證時，主機需有 Node.js 22.12 以上、既有 Playwright Core 套件及 Google Chrome。留在執行 setup 並設定 `shipment_state` 的同一個終端和專案根目錄執行：

```sh
(cd frontend && npm ci && npm run build && node tests/shipment-api.mjs && SHIPMENT_FIXTURE_STATE="$shipment_state" node tests/shipment.mjs)
```

只在 verify、restart-check 及所需瀏覽器案例均成功，且已確認其狀態與證據後清理：

```sh
python3 bin/shipment-fixture.py cleanup "$shipment_state"
```

若任何一步失敗，停止後續相依操作，先檢查輸出、私有 state 及容器／schema 狀態並保存證據；未確認失敗現場前不要 cleanup。成功 cleanup 只移除本工具建立的 schema、fixture 容器及私有暫存，不重設或刪除 8011 測試資料。工具的標準庫用法最低為 Python 3.9；本機本次實測版本為 Python 3.13.3。

### 完整瀏覽器回歸與既有資料

`npm run test:browser` 的預設模式是初始資料的 `test`，固定連到 8011。測試也接受封閉模式 `load-<12 位小寫十六進位>`，固定連到 8012；模式會同時隔離 session cookie 與 `.local/<mode>/accounts.json`。任意模式或 URL 不受支援。

若需保留 8011 中既有 Stage／測試資料，先完成並清理上述 8013 fixture，再停止 8011 服務但保留 volume，為回歸建立獨立 load 模式；不要重設資料或執行負載 benchmark：

```sh
./bin/local test down
load_mode="load-$(openssl rand -hex 6)"
./bin/local "$load_mode" up
```

新的 load 模式初始只建立總部與兩店店員帳號。完整門市／顧客瀏覽器套件需要兩個顧客帳號；在新 load 模式第一次執行前，依序升級私有帳號檔並正式播種。這只適用於此新建模式，不重設資料、不更動 `bin/local` 的三帳號 load 語意，也不執行負載 benchmark。準備階段只寫入主機建立的 staging 副本，核對檔案身分及權限後原子發布，再以同一份容器私有副本正常播種；任何命令失敗都停止後續步驟並保留現場。

```sh
set -eu
umask 077
shipment_regression_app="store-ordering-${load_mode}-app-1"
shipment_accounts_stage=".local/${load_mode}/.browser-accounts-prepared.json"
test ! -e "$shipment_accounts_stage"
docker exec -i --user root "$shipment_regression_app" sh -eu -c 'umask 077; cat > /tmp/browser-accounts-prepared.json' < ".local/${load_mode}/accounts.json"
docker exec --user root "$shipment_regression_app" php artisan store-ordering:seed-demo /tmp/browser-accounts-prepared.json --upgrade-accounts
docker cp "$shipment_regression_app:/tmp/browser-accounts-prepared.json" "$shipment_accounts_stage"
LOAD_MODE="$load_mode" python3 - <<'PY'
import json
import os
from pathlib import Path

mode = os.environ['LOAD_MODE']
accounts = Path('.local') / mode / 'accounts.json'
staged = Path('.local') / mode / '.browser-accounts-prepared.json'
before_stat = accounts.lstat()
staged_stat = staged.lstat()
assert accounts.is_file() and not accounts.is_symlink()
assert staged.is_file() and not staged.is_symlink()
assert before_stat.st_mode & 0o777 == 0o600
assert staged_stat.st_mode & 0o777 == 0o600
assert (before_stat.st_uid, before_stat.st_gid) == (staged_stat.st_uid, staged_stat.st_gid)
before = json.loads(accounts.read_text())
after = json.loads(staged.read_text())
customers = {'customer1@example.test', 'customer2@example.test'}
assert set(before) == {'hq@example.test', 'taipei@example.test', 'taichung@example.test'}
assert set(after) == set(before) | customers
assert all(after[key] == value for key, value in before.items())
os.replace(staged, accounts)
print('Private customer account file published atomically.')
PY
docker exec --user root "$shipment_regression_app" php artisan store-ordering:seed-demo /tmp/browser-accounts-prepared.json
docker exec --user root "$shipment_regression_app" rm /tmp/browser-accounts-prepared.json
(cd frontend && STORE_ORDERING_BROWSER_MODE="$load_mode" npm run test:browser)
```

只有瀏覽器回歸成功且證據已保存後，停止這個獨立模式；`down` 保留其資料卷。失敗時先保存證據並停止相依操作。

```sh
./bin/local "$load_mode" down
```

### 顧客與總部操作路線

在測試站建立合成顧客訂單，取得 Stage 付款並回到原單查詢的流程及授權前提見[綠界 Stage 付款驗證](#綠界-stage-付款驗證)。對同一筆已付款訂單，以 `hq@example.test` 登入，從訂單詳情依序執行「模擬出貨」及「標記已送達」；以原顧客帳號重新登入，查回同一單號，核對收件資料、目前狀態和配送歷程。比較付款前後庫存，付款成功扣除訂購量一次，兩個配送節點都不再扣庫存。完成後以其他顧客帳號確認無法讀取該筆訂單；店員可沿既有同店規則讀取訂單，但沒有配送操作。

非已付款訂單、缺少原待出貨紀錄及不合法的跨階段操作不得推進配送。重送或同時操作仍只更新原配送紀錄、不重扣庫存；正常重啟後用同一訂單回查配送進度與歷程。詳細案例涵蓋角色隔離與競爭，見 fixture 操作及自動化測試。

## 展示路線

以下數字以初始庫存為例。既有環境請先記下畫面的實體及可售數量。

| 商品 | 單價（TWD） | 台北初始庫存 | 台中初始庫存 |
| --- | ---: | ---: | ---: |
| 濾掛咖啡 | 45 | 12 | 4 |
| 燕麥餅乾 | 60 | 3 | 0 |

要在隔離站練習，可先執行 `./bin/local test up`，改用 [8011 測試站](http://127.0.0.1:8011) 及 `.local/test/accounts.json`。切換帳號時先從頁首登出。

1. **台北店員建立多品項訂單。**從「門市庫存」或「訂單清單」按「建立訂單」，依序選濾掛咖啡及燕麥餅乾，各按一次「新增品項」，分別填 2、1，按「建立訂單」。記下訂單編號。詳情應顯示待付款、總額 150 元及兩筆保留。切到「門市庫存」後，咖啡與餅乾的實體／可售庫存分別是 12／10、3／2。回「訂單清單」開啟該筆訂單，按「發起付款」，記下付款識別，確認訂單進入付款處理中，庫存維持原值。
2. **台中店員確認隔離與缺貨。**庫存應顯示咖啡 4／4、餅乾 0／0，畫面只有台中門市，且沒有總部模擬付款面板。切到「訂單清單」，以台北的訂單編號套用篩選，應查不到訂單。清除篩選，按「建立訂單」嘗試各買 1 件咖啡及餅乾。應收到可售庫存不足，兩個品項數量與訂單清單均不變。移除餅乾、重新建立 1 件咖啡的訂單並發起付款。記下台中訂單編號與付款識別，咖啡應為 4／3。
3. **總部完成成功付款並重送。**在「總部模擬付款」按「重新載入付款」，以台北訂單編號與付款識別核對同一列，按「決定成功」再按「立即送出／重送」，記下畫面顯示的通知事件識別。切至台北門市，在「訂單清單」依編號套用篩選，點該列的「查看詳情」。若通知尚在排程，稍候再開同一筆詳情。訂單與付款應同為「已付款」，兩品項各有一筆保留、扣除及釋放。重新整理頁面並選台北門市，庫存應為 10／10、2／2。切回「總部模擬付款」，再次按原付款列的「立即送出／重送」，應顯示相同的事件識別。在測試站可依「派送與重啟核對」確認第二次實際送達，再重新整理、開詳情，比對歷程與庫存數量。
4. **總部確認失敗、重啟及延遲通知。**在台中訂單對應的付款列按「決定失敗」，再按「延遲 60 秒送出」並記下事件識別。在通知送達前查看台中訂單，應仍為付款處理中且咖啡為 4／3。依下方的重啟命令操作，測試站使用 `./bin/local test restart`。自排入通知約 60 秒後，重新整理頁面、選台中門市，再開同一筆詳情。應顯示同一付款識別，訂單及付款均為「付款失敗」，只有一筆保留與一筆釋放，台中咖啡回到 4／4。台北的成功訂單、歷程與扣庫存結果應保留。用測試手冊比對重啟與送達時間。先確認通知已結算，再試「查詢付款結果」，因為人工查詢也會同步結果。
5. **試走取消及到期。**各建一張只有 1 件咖啡的台中訂單。第一張按「取消訂單」，第二張保持待付款滿 15 分鐘。到期後重新整理頁面、選台中門市，依編號打開詳情。兩張應分別顯示「已取消」與「已到期」，各釋放一次保留，咖啡實體庫存仍為 4。完成後登出。

在「建立訂單」頁面選擇商品，按「新增品項」並填寫數量，再按「建立訂單」。所有品項都有足夠可售量才成立。後端保存下單時的單價、數量與金額，並保留各品項庫存。提交結果不明時，在原分頁使用同一帳號及門市，在「訂單清單」按「查看待確認訂單」，再按「確認同一筆訂單」以原鍵重送。若已關閉原分頁，先從訂單清單確認是否成立。

訂單成立後可用狀態、建立日期和單號篩選。日期依臺灣時間，起日包含、迄日不包含。以「查看詳情」開啟獨立的訂單頁面，查看明細、狀態與庫存異動。按「返回訂單清單」可回到原先的篩選條件與頁碼。待付款的訂單可取消，建立滿 15 分鐘也會釋放保留量，實體庫存維持原值。

在待付款的訂單詳情按「發起付款」，記下訂單編號。進入處理中後，訂單會保留庫存並顯示固定的付款識別。若連線中斷，先重新讀取原訂單。仍待付款時可再按「發起付款」。尚未確認建立的付款會由背景補辦，服務重啟後沿用原識別與剩餘次數。最多補辦三次。若顯示「自動補辦已達上限」，庫存仍會保留，可按「查詢付款結果」繼續處理同一筆付款。

總部面板的派送回應表示通知已排入。要確認是否結算，以訂單詳情的付款狀態、歷程及庫存異動為準。付款確認後，終局不可反轉。明確失敗後如要再購買，請建立新訂單。

`.local/demo/` 保存應用程式密鑰、訂單和模擬金流的資料庫密碼、通知簽章金鑰及初始帳密，請留在本機私密位置。建置及啟動只顯示帳密檔路徑。請一併備份私密設定與 PostgreSQL 資料。若只遺失通知金鑰，`up` 會產生新金鑰並讓兩端一起使用，待送通知仍沿用原事件。其他私密檔案遺失時，須從本機備份復原。

```sh
./bin/local demo ps
./bin/local demo restart
./bin/local demo down
```

`restart` 重啟網站、模擬金流、兩個排程器與 PostgreSQL，仍會處理先前排入的通知。`down` 停止並移除本案容器，保留 PostgreSQL volume。再次執行 `up` 會使用原有資料與帳密，適用於修改程式後重建。請一次執行一個啟動命令。若初始化中斷且 PostgreSQL 仍可啟動，使用原有設定重跑 `up` 可補齊缺少的角色及資料庫。角色權限或資料庫擁有者不符時，啟動會停止，請先檢查既有設定。

## 重設示範資料

```sh
./bin/local demo reset
```

先核對畫面上的工作目錄、Docker socket、Compose 專案、網站、資料庫及 volume，再輸入 `reset store-ordering`。直接按 Enter、關閉輸入或輸入其他文字會取消。測試模式使用 `./bin/local test reset`，確認文字是 `reset store-ordering-test`，清除的測試 volume 也包含 PHPUnit 資料庫。

重設會先停止並移除該模式的容器，再清除該模式的 PostgreSQL volume。沒有備份就無法還原訂單、庫存異動、付款歷程和待辦。完成後，網站會以初始商品和庫存重新啟動。從該模式的 `.local/<mode>/accounts.json` 取得新密碼並重新登入。舊 session 失效，新的簽章金鑰會拒絕使用舊金鑰送達的通知。

既有資料卷若尚未登記，請先用原工作目錄與原私密設定執行同模式的 `up`。初始化成功後會記錄歸屬。容器移除後，仍能透過工作目錄與私密設定指紋核對資料卷。

重設途中若失敗，請先閱讀錯誤。若新資料卷已建立但尚未登記，使用同模式的 `up` 補完初始化；其他重設失敗可重跑同模式的 `reset`。若程序被強制終止並留下 `/tmp/store-ordering.local.lock` 或 `/tmp/store-ordering-test.local.lock`，先確認原命令及其 Docker 子程序都已結束，再以 `rmdir` 移除該模式的鎖目錄。若要還原重設前的環境，須使用同一時間點的 volume 與私密設定備份。

## 測試手冊

先在初始庫存的隔離測試站執行自動化瀏覽器測試，再跑本頁的展示路線。展示中的成功付款會實際扣減測試庫存。若打算再次使用需要初始庫存的腳本，請依重設示範資料章節核對並確認清除範圍。

```sh
./bin/local test up
./bin/local test phpunit
(cd frontend && npm ci && npm run typecheck && npm run build && npm run test:browser)
```

瀏覽器腳本使用既有來源登入限制，會先跑門市案例與延遲通知，再驗證兩位顧客。顧客登入若收到 `429 LOGIN_THROTTLED`，測試依 `Retry-After` 等候後只重試一次，不會清除限流紀錄。腳本結束後等滿 60 秒，再從同一來源重跑、走展示路線或做 API 登入。若已收到 `429 LOGIN_THROTTLED`，可依回應的 `Retry-After` 秒數等候。

完成瀏覽器、HTTP 及重啟檢查後，執行 `./bin/local test down` 停止測試站並保留資料。

可先執行 `bash bin/test-reset-guards` 檢查確認與目標保護。該測試使用臨時設定及模擬的 Docker 指令。

測試網站為 `http://127.0.0.1:8011`，瀏覽器帳密由 `.local/test/accounts.json` 提供。PHPUnit 透過 Laravel HTTP 測試入口使用測試專案內的 `store_ordering_phpunit`。實際 HTTP 和瀏覽器使用同一測試專案內獨立的 `store_ordering_test`。

瀏覽器測試需要主機 Node.js 22.12 以上，預設使用 macOS 安裝的 Google Chrome。使用其他 Chrome 或 Chromium 時，可在執行 `npm run test:browser` 前設定 `CHROME_PATH`。如果測試在建單後中斷，先在隔離測試站查閱這次的測試訂單。待付款的訂單可取消或等候到期。若訂單已進入付款處理中，先用原訂單的「查詢付款結果」確認或補建同一筆付款。總部在「總部模擬付款」找到該筆付款，若仍待決定就按「決定失敗」。回原訂單再次查詢，確認付款失敗及保留釋放。核對可售量回到測試前的數量後，再重跑瀏覽器測試。

實際服務的安全檢查可先取得 `GET /api/session` 的 cookie 與 `csrfToken`，再用同一 cookie 呼叫 `POST /api/login`。省略或改錯 `X-CSRF-TOKEN` 時應收到 `419 CSRF_MISMATCH`。成功登入後，用回應的 `Set-Cookie` 更新 cookie jar，並使用回應本文的新 token。對 `POST /api/logout` 和合法內容的 `POST /api/orders` 分別省略或改錯 token，應回 419。以該登入 cookie 查詢 `GET /api/stores` 仍應成功，訂單清單與庫存也應維持原值。使用正確 token 登出後，重送登出前的登入 cookie 查詢門市應回 `401 UNAUTHENTICATED`。Chrome 可分別以三個帳號登入，核對可選門市與庫存數量。

驗收重設時，在隔離站記下既有訂單與庫存，先執行 `./bin/local test reset` 並直接按 Enter。確認命令取消後，查回原訂單、庫存及歷程。確定可以清除畫面列出的測試資料後，再重新執行重設並輸入正確的確認字串。重設完成後驗證舊 session 失效，以新初始密碼登入，兩店訂單清單應為空白，庫存應回到上表數量。

### 派送與重啟核對

僅在 8011 隔離站操作。執行下列指令後貼上要查的通知事件識別。第一列依序顯示排入數、已送達數、首次送達時間。第二列是訂單資料庫的成功收件數。對展示路線的新成功訂單，第一次派送後應為 1 次送達及 1 筆收件。再送一次後應為 2 次送達及 1 筆收件，詳情與庫存維持成功結算後的數值。

```sh
printf '通知事件識別\n'
IFS= read -r event_id
docker exec -i --user postgres store-ordering-test-db-1 psql -XAt -v ON_ERROR_STOP=1 \
  -d store_ordering_mock_payment_test -v "event_id=$event_id" <<'SQL'
SELECT count(*), count(delivered_at), min(delivered_at) AT TIME ZONE 'UTC'
FROM payment_notification_dispatches WHERE event_id = :'event_id'::uuid;
SQL
docker exec -i --user postgres store-ordering-test-db-1 psql -XAt -v ON_ERROR_STOP=1 \
  -d store_ordering_test -v "event_id=$event_id" <<'SQL'
SELECT count(*) FROM payment_notification_receipts
WHERE event_id = :'event_id'::uuid AND status = 200;
SQL
```

延遲案例在重啟前查同一事件，應有 1 筆排入、0 筆送達及 0 筆收件。重啟後用 `docker inspect store-ordering-test-mock-payment-scheduler-1 --format '{{.State.StartedAt}}'` 取得排程器啟動時間。通知送達後再查，應有 1 筆送達及 1 筆收件，首次送達的 UTC 時間須晚於排程器重啟的時間。若重啟前已送達，請用新的測試訂單重做延遲案例。

### 隔離站併發驗收

在 8011 登入總部，選台北門市。兩個情境都可用下面的門市列鎖確認請求確實重疊。先備妥要送出的操作，再開一個終端執行 `docker exec -it --user postgres store-ordering-test-db-1 psql -X -d store_ordering_test` 並輸入：

```sql
SET idle_in_transaction_session_timeout = '45s';
BEGIN;
SELECT id FROM stores WHERE id = 1 FOR UPDATE;
```

在另一個終端開同一個 `psql` 命令，輸入下面的查詢，並用 `\watch 0.2` 重複查看。觀察到兩筆等待後，立即在持鎖的終端執行 `ROLLBACK;` 釋放鎖。若操作失敗或中斷，也先執行 `ROLLBACK;`。

```sql
SELECT count(*) FROM pg_stat_activity
WHERE datname = current_database() AND usename = 'store_ordering'
  AND wait_event_type = 'Lock' AND query ILIKE '%from "stores"%'
  AND query ILIKE '%FOR NO KEY UPDATE%';
```

- **最後一件庫存。**用兩個獨立瀏覽器會話分別登入總部與台北店員，例如一般視窗與無痕視窗。先用一張待付款訂單把台北濾掛咖啡留到可售 1 件。取得門市鎖後，在兩個會話的開發者工具 Console 各執行下面的指令一次。程式會各自產生操作鍵。釋放鎖後應只得到一個 `201` 和一個 `409 INSUFFICIENT_STOCK`。台北可售變 0、實體庫存維持原值，台中數量不變。取消兩張成立的待付款訂單，確認台北可售量恢復。

  ```js
  const { csrfToken } = await (await fetch('/api/session')).json()
  const result = await fetch('/api/orders', {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken },
    body: JSON.stringify({
      storeId: 1, operationKey: crypto.randomUUID(), items: [{ productId: 1, quantity: 1 }],
    }),
  })
  console.log(result.status, await result.json())
  ```

- **通知與人工查詢。**用新的台北訂單發起付款，用同一總部瀏覽器會話的兩個分頁分別開啟訂單詳情與該筆模擬付款。先在模擬付款分頁決定失敗，保留該付款列。取得鎖後，按詳情的「查詢付款結果」。觀察到一筆等待時，在模擬付款分頁的付款列按「立即送出／重送」。見到兩筆等待即釋放鎖，讓兩個請求繼續。依前節確認事件已送達，重新整理核對同一付款識別、唯一的失敗終局、一筆釋放及實體庫存不變。若未觀察到兩筆同時等待，請用新訂單重跑該情境。

### 負載驗收

主機需有 Python 3.10 以上。先停止 8011 測試環境並確認 `127.0.0.1:8012` 可用。每次用新的識別建立專用 Compose 專案、資料卷與帳密。

```sh
load_mode="load-$(openssl rand -hex 6)"
./bin/local "$load_mode" up
project="store-ordering-$load_mode"
evidence=".local/$load_mode"
{
    git rev-parse HEAD
    python3 --version
    docker version
    docker compose version
    docker exec "${project}-app-1" php --version
    docker exec "${project}-app-1" php artisan --version
    docker exec "${project}-db-1" postgres --version
    for active_project in "$project" store-ordering; do
        docker ps -q --filter "label=com.docker.compose.project=$active_project" |
        while IFS= read -r id; do
            docker inspect --format '{{.Name}} {{.Image}} {{.HostConfig.NanoCpus}} {{.HostConfig.Memory}}' "$id"
        done
    done
} > "$evidence/runtime.txt"
```

把主機型號、作業系統與記憶體也記入 `runtime.txt`。上面每個容器記錄映像、CPU 配額（十億分之一核心）及記憶體配額（位元組），核對本案合計不超過 4 CPU、6 GiB。先在另一個終端設為同一個 `load_mode`，開始記錄主機背景負載及五個容器的資源採樣。

```sh
project="store-ordering-$load_mode"
while :; do
    date -u
    uptime
    top -l 1 -n 0 | awk '/^(CPU usage|PhysMem|Load Avg)/'
    docker stats --no-stream "${project}-app-1" "${project}-db-1" "${project}-scheduler-1" \
        "${project}-mock-payment-1" "${project}-mock-payment-scheduler-1"
    sleep 5
done > ".local/$load_mode/resources.log"
```

回到原終端執行負載。腳本只接受空白的專用交易資料庫，建立兩店共 10,000 筆已結束的合成訂單及足量測試庫存。暖機 60 秒後，正式排定 300 秒、每秒 20 次的訂單入口請求。正式工作包含清單 1,800 次、詳情 1,200 次、庫存 600 次，以及建單、發起付款、決定結果、通知各 600 次。兩店各 300 組交易，其中各有 240 組成功、60 組明確失敗。

```sh
./bin/local "$load_mode" benchmark
```

負載結束後，用 Ctrl+C 停止另一個終端的採樣。在移除容器前保存模擬金流的存取日誌，即使量測未通過也保留。依 `benchmark/summary.json` 的 UTC 暖機及正式時窗，分別統計 `/api/payments` 與 `/api/payments/{id}/decision` 的實際次數，並記下其他衍生呼叫。

```sh
docker logs --timestamps "${project}-mock-payment-1" > "$evidence/mock-access.log" 2>&1
```

確認日誌命令成功，且已保存版本、配額、主機負載和容器採樣，再移除容器。採集失敗時先保留容器以便補錄。

```sh
./bin/local "$load_mode" down
```

產生器以測試金鑰簽署模擬金流實際保存的事件本文，按排程送至訂單通知入口，量測驗簽及結算。金流的派送佇列、輪詢、重送、故障與競爭由獨立測試驗證。發起付款與決定結果引發的內部 HTTP 會佔用服務資源，其耗時也包含在入口量測內。

`.local/$load_mode/benchmark/` 保存逐筆請求、未送出原因、兩個資料庫的一致性核對及摘要。腳本的通過訊息涵蓋正式流量與配比、交易完整性、讀取 p95 ≤500 毫秒、交易操作 p95 ≤1 秒、非預期錯誤率 <1% 和正確性錯誤為 0。完整驗收另須核對實際內部 HTTP、版本、配額與資源採樣。量測中斷或未通過時保留證據，重新驗收請使用新識別。`down` 保留資料卷與私密設定，供測後檢查。

#### 2026-11-07 本機實測摘要

2026-11-07 在 Apple M3、24 GiB RAM、macOS 27.0.1 上，以 Docker Engine 29.8.2、Compose 5.5.0、PHP 8.5.12、Laravel 13.40.0 與 PostgreSQL 18.6 執行。本案容器合計配額為 4 CPU、6 GiB。起始有 10,000 筆歷史訂單，暖機 60 秒，正式量測 300 秒。

| 項目 | 正式量測 | 驗收門檻 |
| --- | ---: | ---: |
| 入口請求 | 6,000（每秒 20 次） | 6,000（每秒 20 次） |
| 讀取 p95 | 27.07 毫秒 | ≤500 毫秒 |
| 交易操作 p95 | 36.71 毫秒 | ≤1 秒 |
| 未送出的排定請求 | 0 | 0 |
| 非預期錯誤 | 0（0%） | <1% |
| 交易正確性錯誤 | 0 | 0 |

兩店各完成 300 組交易，其中各 240 組成功、60 組明確失敗。另觀察到 1,200 次衍生的內部 HTTP（建立付款 600 次、決定結果 600 次）。測後核對含暖機共 720 筆新增訂單的付款、庫存及歷程，結果一致。交易 p95 衡量單次入口操作。回呼使用模擬金流保存的事件本文送到實際驗簽與結算端點，派送佇列的輪詢與等待時間由獨立測試涵蓋。

正式量測期間，每個負載容器採樣 32 次。主機的 1 分鐘平均負載介於 2.10～3.64，CPU 閒置率介於 61.50%～75.57%。訂單應用的抽樣峰值為單核心的 25.42% 與 81.64 MiB 記憶體，PostgreSQL 為 18.62% 與 65.17 MiB。
