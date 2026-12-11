import assert from 'node:assert/strict'
import { createHash, randomUUID } from 'node:crypto'
import { execFileSync } from 'node:child_process'
import { lstat, readFile, realpath, mkdir, writeFile } from 'node:fs/promises'
import { dirname, join, resolve } from 'node:path'
import { tmpdir } from 'node:os'
import { fileURLToPath } from 'node:url'
import { chromium } from 'playwright-core'

const root = fileURLToPath(new URL('../../', import.meta.url)).replace(/\/$/, '')
const origin = 'http://127.0.0.1:8013'
const stage = 'https://payment-stage.ecpay.com.tw/Cashier/AioCheckOut/V5'
const cookieName = 'shipment11_fixture_session'
const marker = '綠界 ECPay 測試金流 · 模擬物流'
const statePath = resolve(process.env.SHIPMENT_FIXTURE_STATE ?? '/missing-shipment-fixture-state')
let phase = '隔離目標 guard'
let browser
const failures = []
const pages = []
const measurements = []
const domSnapshots = []
const shipmentWrites = []
const externalRequests = []
const expectedErrors = []
const observedExpectedErrors = []
const pendingReads = new WeakMap()
const cancellationWindows = new WeakMap()
const cancellableReads = new WeakMap()
const recipient = { name: '物流前端合成收件人𠮷', address: '測試市合成配送地址' + '長地址'.repeat(45) }
const labels = ['待出貨', '已出貨', '已送達']
const dateFormat = new Intl.DateTimeFormat('zh-TW', { timeZone: 'Asia/Taipei', dateStyle: 'medium', timeStyle: 'medium', hourCycle: 'h23' })
let accounts

// 私有檔只接受真正的 0600 普通檔，不讓符號連結或錯誤路徑提供憑證。
async function privateJson(path) {
  // 先讀取檔案本身資訊再檢查權限與型別，不沿符號連結取憑證。
  const info = await lstat(path)
  assert.equal(
    info.isFile()
    && !info.isSymbolicLink()
    && (info.mode & 0o777) === 0o600,
    true,
    'private file guard',
  )
  return JSON.parse(await readFile(path, 'utf8'))
}

// 建立可明確釋放的請求屏障，觀察載入及帳號切換，不以任意 sleep 模擬競爭。
function barrier() {
  // 先保留 resolver 再交回屏障，呼叫端決定何時允許在途請求繼續。
  let release
  const promise = new Promise((resolveBarrier) => { release = resolveBarrier })
  return { promise, release }
}

// 故障注入只容許精確 URL、訊息及單次次數；非預期資產或 API 錯誤仍使驗收失敗。
function expectNetworkError(url, kind, pattern) {
  expectedErrors.push({ url, kind, pattern, remaining: 1 })
}

// 消耗已安排的單次錯誤，保留安全的 URL 與種類以供核對故障範圍。
function recordNetworkError(url, kind, message) {
  // 逐項搜尋精確 URL、種類、剩餘次數與錯誤樣式，只消耗一次預期故障。
  const expected = expectedErrors.find((entry) => (
    entry.url === url
    && entry.kind === kind
    && entry.remaining > 0
    && entry.pattern.test(message)
  ))
  // 沒有匹配安排的錯誤照常記為失敗，避免取消例外放寬所有網路錯誤。
  if (!expected) {
    failures.push(`${kind} ${url}: ${message}`)
    return
  }
  expected.remaining--
  observedExpectedErrors.push({ url, kind, message })
}

// 只標記明確導覽／卸載期間的實際唯讀請求；每個 request identity 最多接受一次 ERR_ABORTED。
function beginReadCancellation(page, reason) {
  // 只將目前在途的讀取標記為可取消，回傳回呼僅結束該頁取消視窗。
  const window = { reason }
  cancellationWindows.set(page, window)
  for (const request of pendingReads.get(page) ?? []) cancellableReads.set(request, reason)
  return () => cancellationWindows.delete(page)
}

// 所有瀏覽器請求限制為精確 fixture origin；Stage 只由單一攔截器回應，絕不外送。
async function guardedPage(context) {
  // 每頁各自保存讀取集合，後續取消資格依 request identity 核對。
  const page = await context.newPage()
  pendingReads.set(page, new Set())
  page.setDefaultTimeout(10000)
  // 頁面例外是失敗；網路錯誤僅允許下方有明確斷言的回應遺失測試。
  page.on('pageerror', (error) => failures.push(error.message))
  // console 及 requestfailed 分開記錄，明確卸載取消才接受對應的 ERR_ABORTED。
  page.on('console', (message) => {
    if (message.type() === 'error') recordNetworkError(message.location().url, 'console', message.text())
  })
  page.on('requestfailed', (request) => {
    const error = request.failure()?.errorText ?? 'unknown network failure'
    const reason = cancellableReads.get(request)
    if (reason && error === 'net::ERR_ABORTED') {
      observedExpectedErrors.push({ url: request.url(), kind: 'requestfailed', message: error, reason })
      cancellableReads.delete(request)
    } else recordNetworkError(request.url(), 'requestfailed', error)
    pendingReads.get(page).delete(request)
  })
  // 正常完成的請求不再持有取消資格。
  page.on('requestfinished', (request) => pendingReads.get(page).delete(request))
  // 請求事件只統計配送入口；符合精確 GET 路徑才加入可取消讀取集合。
  // 精確記錄配送寫入次數，不記 session、收件人或付款表單。
  page.on('request', (request) => {
    if (/\/api\/orders\/\d+\/shipment\/(ship|deliver)$/.test(request.url())) shipmentWrites.push(new URL(request.url()).pathname)
    const url = new URL(request.url())
    if (
      request.method() === 'GET'
      && url.origin === origin
      && /^\/api\/(?:orders|products)$/.test(url.pathname)
      && (
        url.search === '?page=1'
        || url.search === '?page=1&storeId=1'
      )
    ) {
      pendingReads.get(page).add(request)
      const window = cancellationWindows.get(page)
      if (window) cancellableReads.set(request, window.reason)
    }
  })
  // 攔截所有出站來源，只有 fixture origin 可繼續，其他記錄後中止。
  await page.route('**/*', async (route) => {
    if (new URL(route.request().url()).origin === origin) return route.continue()
    externalRequests.push(new URL(route.request().url()).origin)
    await route.abort()
  })
  pages.push(page)
  return page
}

// 真實登入遵守來源限流；最多依實際 Retry-After 重試一次，不清快取或重送其他操作。
async function login(page, email) {
  // 建立登入掛載的取消視窗，限制限流恢復最多一次且仍用原帳號。
  const stop = beginReadCancellation(page, '登入掛載工作區，回站單號可取消初始商品 GET')
  expectNetworkError(`${origin}/api/login`, 'console', /429/)
  for (let attempt = 0; attempt < 2; attempt++) {
    await page.getByLabel('帳號', { exact: true }).fill(email)
    await page.getByLabel('密碼', { exact: true }).fill(accounts[email])
    // 先觀察登入 POST 回應再點擊；不以畫面等待替代實際登入成功。
    const pending = page.waitForResponse((response) => new URL(response.url()).pathname === '/api/login' && response.request().method() === 'POST')
    await page.getByRole('button', { name: '登入', exact: true }).click()
    const response = await pending
    if (response.status() !== 429) {
      assert.equal(response.status(), 200, 'real login')
      await page.locator('.workspace-main').waitFor()
      stop()
      return
    }
    assert.equal(attempt, 0, 'login retry bound')
    // 只在明確 429 下核對 Retry-After 與嘗試上限，再由 Promise 回呼安排等待。
    const seconds = Number(response.headers()['retry-after'])
    assert.ok(
      Number.isInteger(seconds)
      && seconds > 0
      && seconds <= 60
    )
    console.log(`INFO login throttled; wait Retry-After ${seconds + 1}s, then retry once.`)
    // 等候回呼只延遲下一次明確限流重試，不重送任何其他請求。
    await new Promise((resume) => setTimeout(resume, (seconds + 1) * 1000))
  }
}

// 每個新會話先確認精確 cookie 與未登入狀態，才允許顯示登入及取用帳密。
async function actor(email) {
  // 每位操作者使用獨立 context；先驗匿名 session、精確 URL 與隔離 cookie。
  const context = await browser.newContext({ baseURL: origin, viewport: { width: 1280, height: 1000 } })
  const response = await context.request.get('/api/session', { maxRedirects: 0, headers: { Accept: 'application/json' } })
  assert.equal(response.status(), 200)
  assert.equal(response.url(), `${origin}/api/session`)
  assert.equal((await response.json()).user, null)
  // cookie 回呼只接受本 fixture 指定名稱，通過後才開頁及輸入帳密。
  assert.equal((await context.cookies(origin)).some((cookie) => cookie.name === cookieName), true)
  const page = await guardedPage(context)
  await page.goto('/')
  assert.equal(await page.title(), '連鎖門市訂單')
  await login(page, email)
  return { context, page }
}

// API 輔助僅用真實本人會話與 CSRF，準備及讀回仍走正式路由。
async function api(context, path, body) {
  // 先取得目前會話 token，再依是否有本文選擇 GET 或受保護 POST。
  const session = await context.request.get('/api/session')
  assert.equal(session.status(), 200)
  const token = (await session.json()).csrfToken
  const response = body === undefined
    ? await context.request.get(path, { headers: { Accept: 'application/json' } })
    : await context.request.post(path, { headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token }, data: body })
  assert.ok(response.ok(), `real API ${path}: ${response.status()}`)
  return (await response.json()).data
}

// 從真正清單找同一單，避免用不存在的 HQ 深連結或只看 API 成功。
async function openOrder(page, id, customer = false) {
  // 只在既有工作區清單找原單，期間以明確視窗記錄被導覽取代的 GET。
  const stop = beginReadCancellation(page, '清單導覽重讀取代在途清單 GET')
  await page
    .getByRole('navigation', { name: '工作區' })
    .getByRole('button', { name: customer ? '我的訂單' : '訂單清單', exact: true })
    .click()
  await page.getByRole('button', { name: `查看訂單 #${id}`, exact: true }).click()
  await page.getByRole('heading', { name: `訂單 #${id}`, exact: true }).waitFor()
  await page.getByRole('heading', { name: '收件資料', exact: true }).waitFor()
  stop()
}

// 比對狀態節點與台北時間的可讀文字，且確認原收件資料未被覆寫。
async function expectShipment(page, detail) {
  // 等最後一個配送節點出現，才核對狀態、時間與原收件資料。
  const timeline = page.getByRole('list', { name: '配送歷程', exact: true })
  await timeline
    .getByRole('listitem')
    .nth(detail.shipment.history.length - 1)
    .waitFor()
  assert.deepEqual(await timeline.locator('strong').allTextContents(), labels.slice(0, detail.shipment.history.length))
  // 瀏覽器回呼逐節點抽出原 UTC 屬性，預期值由相同原歷程產生；顯示時間另轉台北。
  assert.deepEqual(await timeline.locator('time').evaluateAll((entries) => entries.map((entry) => entry.dateTime)), detail.shipment.history.map((event) => event.occurredAt))
  assert.deepEqual(await timeline.locator('time').allTextContents(), detail.shipment.history.map((event) => dateFormat.format(new Date(event.occurredAt))))
  assert.equal(await page.getByText(detail.recipient.name, { exact: true }).count(), 1)
  assert.equal(await page.getByText(detail.recipient.address, { exact: true }).count(), 1)
}

// 長頁截圖可能受瀏覽器拼接影響；實際 DOM 必須唯一，並另留物流區可見的單一 viewport。
async function captureShipment(page, path) {
  // 先捲到物流區，再分別核對唯一 app、main、標題及歷程的實際 DOM。
  await page.locator('[aria-labelledby="shipment-heading"]').scrollIntoViewIfNeeded()
  const snapshot = await page.evaluate(() => ({
    app: document.querySelectorAll('#app').length,
    main: document.querySelectorAll('main').length,
    detailHeading: document.querySelectorAll('#order-detail-heading').length,
    shipmentHeading: document.querySelectorAll('#shipment-heading').length,
    // 只抽取目前配送節點文字，保留順序供截圖與 DOM 證據交叉對照。
    history: Array.from(document.querySelectorAll('[aria-label="配送歷程"] strong'), (element) => element.textContent.trim()),
  }))
  assert.equal(snapshot.app, 1)
  assert.equal(snapshot.main, 1)
  assert.equal(snapshot.detailHeading, 1)
  assert.equal(snapshot.shipmentHeading, 1)
  domSnapshots.push({ screenshot: path, ...snapshot })
  await page.screenshot({ path, fullPage: false })
}

// 在實際斷點兩側量測物流區與長地址；檢查文字內部裁切、控制大小及 viewport，而非只看 overflow。
async function layout(page, name) {
  for (const width of [320, 390, 480, 481, 759, 760, 761, 1079, 1080, 1081, 1280]) {
    await page.setViewportSize({ width, height: 1000 })
    // 每個寬度在瀏覽器內同時量測頁面、物流區、文字範圍與按鈕。
    const result = await page.evaluate(() => {
      const panel = document.querySelector('.order-panel')
      const shipment = document.getElementById('shipment-heading')?.parentElement
      // 以文字範圍檢查每一行，避免 overflow:hidden 把長文字隱藏仍通過頁面寬度。
      const textFits = (element) => {
        const range = document.createRange()
        range.selectNodeContents(element)
        const box = element.getBoundingClientRect()
        return Array.from(range.getClientRects()).every((rect) => rect.left >= box.left - 1 && rect.right <= box.right + 1)
      }
      // 逐按鈕量測實際邊界、觸控高度與文字範圍；不把容器未溢位當文字完整。
      const controls = Array.from(panel.querySelectorAll('button'), (button) => {
        const box = button.getBoundingClientRect()
        return { text: button.textContent.trim(), left: box.left, right: box.right, height: box.height, shipment: !!button.closest('[aria-labelledby="shipment-heading"]'), fits: textFits(button) }
      })
      // 逐欄及節點擷取文字與可見性，沿用上方原生 Range 檢查。
      const texts = Array.from(panel.querySelectorAll('dd, #shipment-heading, [aria-label="配送歷程"] strong, [aria-label="配送歷程"] time'), (element) => ({ text: element.textContent.trim(), fits: textFits(element) }))
      const box = shipment?.getBoundingClientRect()
      return { width: innerWidth, scrollWidth: document.documentElement.scrollWidth, controls, texts, shipment: box ? { left: box.left, right: box.right } : null }
    })
    assert.equal(result.width, width)
    assert.equal(result.scrollWidth, width, `${name} page overflow ${width}`)
    // 所有控制項逐一核對邊界及物流按鈕高度，再獨立核對文字未裁切。
    assert.equal(result.controls.every((entry) => (
      entry.left >= 0
      && entry.right <= width
      && (
        !entry.shipment
        || entry.height >= 40
      )
      && entry.fits
    )), true, `${name} visible controls ${width}: ${JSON.stringify(result.controls)}`)
    // 文字範圍另逐項核對，避免按鈕邊界通過卻仍有內部裁切。
    assert.equal(result.texts.every((entry) => entry.fits), true, `${name} text clipping ${width}`)
    assert.ok(
      result.shipment
      && result.shipment.left >= 0
      && result.shipment.right <= width
    )
    measurements.push({ name, ...result })
  }
}

try {
  // 先驗真正的容器、schema、公開資料不變及 backend 來源，再接觸 Chrome 或讀取帳密。
  assert.equal(process.cwd(), join(root, 'frontend'), 'cwd guard')
  const state = await privateJson(statePath)
  assert.match(state.schema, /^shipment_http_[0-9a-f]{12}$/)
  assert.equal(dirname(statePath), state.directory)
  assert.equal(await realpath(dirname(dirname(statePath))), await realpath(tmpdir()))
  assert.equal(state.origin, origin)
  assert.equal(state.root, root)
  assert.equal(state.container, `store-ordering-11-${state.schema.slice(-12)}`)
  execFileSync('python3', ['-B', '-c', 'import runpy,sys; n=runpy.run_path("bin/shipment-fixture.py"); s,p=n["load_state"](sys.argv[1]); n["fixture_guard"](s); print("FIXTURE GUARD PASS")', statePath], { cwd: root, stdio: ['ignore', 'pipe', 'pipe'], timeout: 60000 })

  // 精確比對目前 dist 的內容雜湊與實際 HTTP 資產，拒絕舊映像或只驗另一份 build。
  const manifest = JSON.parse(await readFile(join(root, 'frontend/dist/manifest.json'), 'utf8'))
  // 只取目前 manifest 的 entry；每個資產仍逐 bytes 雜湊與實際 HTTP 比對。
  const entry = Object.values(manifest).find((value) => value.isEntry)
  const html = await (await fetch(origin)).text()
  const assetIdentity = {}
  for (const file of [entry.file, ...entry.css]) {
    assert.equal(html.includes(`/build/${file}`), true, 'HTML current manifest')
    const current = await readFile(join(root, 'frontend/dist', file))
    const actual = Buffer.from(await (await fetch(`${origin}/build/${file}`)).arrayBuffer())
    assert.equal(
      createHash('sha256')
        .update(actual)
        .digest('hex'),
      createHash('sha256')
        .update(current)
        .digest('hex'),
      'served asset source'
    )
    assetIdentity[file] = createHash('sha256')
      .update(current)
      .digest('hex')
  }
  // 目標與資產通過後才讀取本 fixture 的私有帳密，並建立本次證據目錄。
  accounts = await privateJson(join(dirname(statePath), 'accounts.json'))
  for (const email of ['hq', 'taipei', 'customer1', 'customer2']) assert.equal(typeof accounts[`${email}@example.test`], 'string')
  const evidence = join(root, '.scratch/store-ordering/evidence/11/frontend')
  const screenshots = join(tmpdir(), `shipment-ui-${state.schema.slice(-12)}`)
  await mkdir(screenshots, { recursive: true })
  await mkdir(evidence, { recursive: true })
  browser = await chromium.launch({ executablePath: process.env.CHROME_PATH ?? '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome' })

  phase = '顧客建單與精確 Stage 表單回站'
  const buyer = await actor('customer1@example.test')
  const page = buyer.page
  await page.getByRole('heading', { name: '建立訂單', exact: true }).waitFor()
  assert.equal(await page
    .locator('.order-panel')
    .getByText(marker, { exact: true })
    .count(), 1)
  await page.getByLabel('商品', { exact: true }).selectOption('1')
  await page.getByRole('button', { name: '新增品項', exact: true }).click()
  await page.getByLabel('收件姓名', { exact: true }).fill(recipient.name)
  await page.getByLabel('收件地址', { exact: true }).fill(recipient.address)
  // 先精確註冊建單 POST，取得真實原單後才用於後續配送。
  const created = page.waitForResponse((response) => response.url() === `${origin}/api/orders` && response.request().method() === 'POST')
  const stopCreate = beginReadCancellation(page, '建單後更新清單並離開商品頁')
  await page.getByRole('button', { name: '建立訂單', exact: true }).click()
  const creation = await created
  assert.equal(creation.status(), 201)
  const original = (await creation.json()).data
  assert.deepEqual(original.recipient, recipient)
  const id = original.id
  await page.getByRole('heading', { name: `訂單 #${id}`, exact: true }).waitFor()
  stopCreate()
  let forms = 0
  // 只攔截官方固定 Stage action，驗證原生 POST 後回站，不讓任何付款表單連外。
  // 只回應已攔截的官方 Stage POST，逐欄核對後提供本機回站頁。
  await page.route(stage, async (route) => {
    assert.equal(route.request().method(), 'POST')
    const fields = new URLSearchParams(route.request().postData())
    assert.equal(fields.get('MerchantID'), '3002607')
    assert.equal(fields.get('TotalAmount'), String(original.total))
    forms++
    await route.fulfill({ contentType: 'text/html; charset=utf-8', body: `<title>本機 Stage 替身</title><p>合成付款頁，未連外</p><a href="${origin}/?order=${id}">返回原訂單</a>` })
  })
  const stopStage = beginReadCancellation(page, '原生 Stage 離站及回站詳情掛載')
  await page.getByRole('button', { name: '前往綠界測試付款', exact: true }).click()
  await page.getByRole('link', { name: '返回原訂單', exact: true }).click()
  await page.getByRole('button', { name: '查詢付款結果', exact: true }).click()
  await page
    .getByRole('status')
    .filter({ hasText: '已確認付款成功' })
    .waitFor()
  stopStage()
  assert.equal(forms, 1)
  const paid = await api(buyer.context, `/api/orders/${id}`)
  assert.equal(paid.status, 'paid')
  await expectShipment(page, paid)
  assert.equal(await page.getByRole('button', { name: '模擬出貨', exact: true }).count(), 0)

  phase = '總部原單與手機桌機布局'
  const hq = await actor('hq@example.test')
  await openOrder(hq.page, id)
  await expectShipment(hq.page, paid)
  await layout(hq.page, 'hq-pending')
  await hq.page.screenshot({ path: join(screenshots, 'hq-pending-desktop.png'), fullPage: true })
  await hq.page.getByRole('button', { name: '模擬出貨', exact: true }).focus()
  // 用原生焦點比較確認出貨按鈕可取得鍵盤焦點，之後才注入回應故障。
  assert.equal(await hq.page.getByRole('button', { name: '模擬出貨', exact: true }).evaluate((button) => button === document.activeElement), true)

  phase = '已提交出貨回應遺失與讀回失敗'
  const committed = barrier()
  const respond = barrier()
  let failRead = true
  // 只安排原單 GET 的故障，關閉旗標後恢復真實詳情讀取。
  await hq.page.route(`${origin}/api/orders/${id}`, async (route) => {
    if (failRead && route.request().method() === 'GET') return route.fulfill({ status: 500, json: { code: 'INTERNAL_ERROR' } })
    return route.continue()
  })
  // 先讓真實 ship 提交，再以兩個屏障分開觀察忙碌狀態及回應遺失。
  await hq.page.route(`${origin}/api/orders/${id}/shipment/ship`, async (route) => {
    const response = await route.fetch()
    assert.equal(response.status(), 200)
    assert.equal((await response.json()).data.shipment.status, 'shipped')
    committed.release()
    await respond.promise
    await route.abort()
  })
  const beforeShip = shipmentWrites.length
  expectNetworkError(`${origin}/api/orders/${id}/shipment/ship`, 'console', /net::ERR_FAILED/)
  expectNetworkError(`${origin}/api/orders/${id}/shipment/ship`, 'requestfailed', /net::ERR_FAILED/)
  expectNetworkError(`${origin}/api/orders/${id}`, 'console', /500/)
  await hq.page.getByRole('button', { name: '模擬出貨', exact: true }).click()
  await committed.promise
  assert.equal(await hq.page.getByRole('button', { name: '模擬出貨確認中…', exact: true }).isDisabled(), true)
  assert.equal(await hq.page.getByRole('button', { name: '登出', exact: true }).isDisabled(), true)
  assert.equal(await hq.page.getByRole('button', { name: '← 返回訂單清單', exact: true }).isDisabled(), true)
  respond.release()
  await hq.page
    .getByRole('alert')
    .filter({ hasText: '無法讀取訂單詳情' })
    .waitFor()
  assert.equal(shipmentWrites.length, beforeShip + 1)
  assert.equal(await hq.page.getByRole('button', { name: '標記已送達', exact: true }).count(), 0)
  assert.equal(await hq.page
    .getByRole('status')
    .filter({ hasText: '配送操作結果尚未確認' })
    .count(), 1)
  await hq.page.unroute(`${origin}/api/orders/${id}/shipment/ship`)
  failRead = false
  await hq.page.getByRole('button', { name: '重新讀取訂單詳情', exact: true }).click()
  await hq.page.getByRole('button', { name: '標記已送達', exact: true }).waitFor()
  assert.equal(shipmentWrites.length, beforeShip + 1)
  const shipped = await api(hq.context, `/api/orders/${id}`)
  await expectShipment(hq.page, shipped)
  await layout(hq.page, 'hq-shipped')
  await hq.page.setViewportSize({ width: 390, height: 1000 })
  await hq.page.screenshot({ path: join(screenshots, 'hq-shipped-mobile.png'), fullPage: true })
  await captureShipment(hq.page, join(screenshots, 'hq-shipped-viewport.png'))
  await hq.page.getByRole('button', { name: '← 返回訂單清單', exact: true }).click()
  await hq.page.getByRole('button', { name: `查看訂單 #${id}`, exact: true }).click()
  await expectShipment(hq.page, shipped)

  phase = '送達錯綁定回應後真實讀回'
  // 送達先真實提交後只改回應單號，驗證前端拒收並安全讀回原單。
  await hq.page.route(`${origin}/api/orders/${id}/shipment/deliver`, async (route) => {
    const response = await route.fetch()
    assert.equal(response.status(), 200)
    const body = await response.json()
    body.data.id += 1000
    await route.fulfill({ response, json: body })
  })
  const beforeDeliver = shipmentWrites.length
  await hq.page.getByRole('button', { name: '標記已送達', exact: true }).click()
  await hq.page
    .getByRole('status')
    .filter({ hasText: '已回讀原訂單，目前配送狀態：已送達' })
    .waitFor()
  assert.equal(shipmentWrites.length, beforeDeliver + 1)
  const delivered = await api(hq.context, `/api/orders/${id}`)
  await expectShipment(hq.page, delivered)
  assert.deepEqual(delivered.stockLedger, paid.stockLedger)
  assert.deepEqual(delivered.history, paid.history)
  assert.deepEqual(delivered.payment, paid.payment)
  assert.equal(await hq.page.getByRole('button', { name: /^(模擬出貨|標記已送達)$/ }).count(), 0)
  const stopReload = beginReadCancellation(page, '重新載入回站原單取代初始商品 GET')
  await page.reload()
  await expectShipment(page, delivered)
  stopReload()
  await openOrder(page, id, true)
  await expectShipment(page, delivered)
  await layout(page, 'customer-delivered')
  await page.setViewportSize({ width: 390, height: 1000 })
  await page.screenshot({ path: join(screenshots, 'customer-delivered-mobile.png'), fullPage: true })
  await captureShipment(page, join(screenshots, 'customer-delivered-viewport.png'))

  phase = '店員無配送控制'
  const staff = await actor('taipei@example.test')
  await openOrder(staff.page, id)
  await expectShipment(staff.page, delivered)
  assert.equal(await staff.page.getByRole('button', { name: /^(模擬出貨|標記已送達)$/ }).count(), 0)

  phase = '第二原單衝突與 419 復原'
  const second = await api(buyer.context, '/api/orders', { operationKey: randomUUID(), recipient, items: [{ productId: 1, quantity: 1 }] })
  await api(buyer.context, `/api/orders/${second.id}/ecpay/checkout`, {})
  await api(buyer.context, `/api/orders/${second.id}/ecpay/query`, {})
  await openOrder(hq.page, second.id)
  const shipPath = `${origin}/api/orders/${second.id}/shipment/ship`
  expectNetworkError(shipPath, 'console', /409/)
  // 受控衝突只驗前端拒絕分流；後端真實衝突與併發由 HTTP suite 驗證。
  // 精確路由回呼只回應 409，真實讀回與畫面分流仍由既有入口進行。
  await hq.page.route(shipPath, (route) => route.fulfill({ status: 409, json: { code: 'ORDER_STATE_CONFLICT' } }))
  await hq.page.getByRole('button', { name: '模擬出貨', exact: true }).click()
  await hq.page
    .getByRole('status')
    .filter({ hasText: '配送狀態發生衝突' })
    .waitFor()
  assert.equal(await hq.page.getByRole('button', { name: '模擬出貨', exact: true }).isEnabled(), true)
  await hq.page.unroute(shipPath)
  // 真實 middleware 收到錯誤 token；回讀會話後只恢復畫面，沒有配送自動重送。
  // 只替換本次配送的 CSRF header；此回呼仍讓真實 middleware 處理請求。
  await hq.page.route(shipPath, (route) => route.continue({ headers: { ...route.request().headers(), 'x-csrf-token': 'deliberately-invalid' } }))
  const before419 = shipmentWrites.length
  expectNetworkError(shipPath, 'console', /419/)
  const rejected419 = hq.page.waitForResponse(shipPath)
  const stop419 = beginReadCancellation(hq.page, '419 重新確認會話並卸載舊工作區')
  await hq.page.getByRole('button', { name: '模擬出貨', exact: true }).click()
  assert.equal((await rejected419).status(), 419)
  await hq.page
    .getByRole('status')
    .filter({ hasText: '登入狀態已更新' })
    .waitFor()
  stop419()
  await openOrder(hq.page, second.id)
  assert.equal(shipmentWrites.length, before419 + 1)
  assert.equal((await api(hq.context, `/api/orders/${second.id}`)).shipment.status, 'pending')
  await hq.page.unroute(shipPath)

  phase = '401 真實登出後同帳號登入不補送'
  await api(hq.context, '/api/logout', {})
  const anonymous = await hq.context.request.get('/api/session')
  const anonymousToken = (await anonymous.json()).csrfToken
  // 使用登出後真實匿名 token，讓 CSRF 通過後由認證 middleware 回覆 401，而非先被舊 token 擋成 419。
  // 只替換成原登出會話的匿名 token，使拒絕由認證層真實產生。
  await hq.page.route(shipPath, (route) => route.continue({ headers: { ...route.request().headers(), 'x-csrf-token': anonymousToken } }))
  const before401 = shipmentWrites.length
  expectNetworkError(shipPath, 'console', /401/)
  const rejected401 = hq.page.waitForResponse(shipPath)
  const stop401 = beginReadCancellation(hq.page, '401 卸載舊工作區')
  await hq.page.getByRole('button', { name: '模擬出貨', exact: true }).click()
  assert.equal((await rejected401).status(), 401)
  await hq.page
    .getByRole('status')
    .filter({ hasText: '登入已失效' })
    .waitFor()
  stop401()
  await hq.page.unroute(shipPath)
  await login(hq.page, 'hq@example.test')
  await openOrder(hq.page, second.id)
  assert.equal(shipmentWrites.length, before401 + 1)
  await hq.page.getByRole('button', { name: '模擬出貨', exact: true }).click()
  await hq.page
    .getByRole('status')
    .filter({ hasText: '已確認配送狀態：已出貨' })
    .waitFor()
  await hq.page.getByRole('button', { name: '標記已送達', exact: true }).click()
  await hq.page
    .getByRole('status')
    .filter({ hasText: '已確認配送狀態：已送達' })
    .waitFor()

  phase = '舊 GET 晚到與不同顧客隔離'
  await page.getByRole('button', { name: '← 返回訂單清單', exact: true }).click()
  const captured = barrier()
  const late = barrier()
  const finished = barrier()
  expectNetworkError(`${origin}/api/orders/${id}`, 'requestfailed', /net::ERR_ABORTED/)
  let capturedOnce = false
  // 唯讀 GET 可由登出卸載；即使舊回應晚到，新帳號不得看到原收件人。
  // 只延遲第一個原單 GET，回應仍來自真實 API；新會話建立後才釋放舊結果。
  await page.route(`${origin}/api/orders/${id}`, async (route) => {
    if (capturedOnce) return route.continue()
    capturedOnce = true
    const response = await route.fetch()
    captured.release()
    await late.promise
    try { await route.fulfill({ response }) } catch { /* 舊文件已中止請求時不用重送。 */ }
    finished.release()
  })
  await page.getByRole('button', { name: `查看訂單 #${id}`, exact: true }).click()
  await captured.promise
  const stopLogout = beginReadCancellation(page, '登出卸載本人工作區')
  await page.getByRole('button', { name: '登出', exact: true }).click()
  await page.getByRole('heading', { name: '登入', exact: true }).waitFor()
  stopLogout()
  expectNetworkError(`${origin}/api/orders/${id}`, 'console', /404/)
  await login(page, 'customer2@example.test')
  late.release()
  await finished.promise
  await page
    .getByRole('alert')
    .filter({ hasText: '找不到這筆訂單' })
    .waitFor()
  assert.equal(await page.getByText(recipient.name, { exact: true }).count(), 0)
  assert.equal(await page.getByRole('list', { name: '配送歷程', exact: true }).count(), 0)
  const foreign = await buyer.context.request.get(`/api/orders/${id}`, { headers: { Accept: 'application/json' } })
  assert.equal(foreign.status(), 404)
  assert.equal((await foreign.json()).code, 'NOT_FOUND')
  await page
    .getByRole('navigation', { name: '工作區' })
    .getByRole('button', { name: '選購商品', exact: true })
    .click()
  await page.getByRole('heading', { name: '建立訂單', exact: true }).waitFor()

  phase = '結束來源與證據核對'
  // 完成時核對沒有連外或未安排錯誤，並再次驗 fixture 身分後才寫入本次證據。
  assert.deepEqual(externalRequests, [])
  assert.deepEqual(failures, [])
  execFileSync('python3', ['-B', '-c', 'import runpy,sys; n=runpy.run_path("bin/shipment-fixture.py"); s,p=n["load_state"](sys.argv[1]); n["fixture_guard"](s)', statePath], { cwd: root, stdio: ['ignore', 'pipe', 'pipe'], timeout: 60000 })
  await writeFile(join(evidence, 'shipment-browser.json'), JSON.stringify({ schema: state.schema, image: state.image, assetIdentity, orderIds: [id, second.id], shipmentWrites, measurements, domSnapshots, screenshots, cases: ['real-ui-create-stage-intercept-query', 'real-ship-lost-response-failed-read-manual-recovery', 'committed-deliver-wrong-id-successful-readback', 'hq-customer-same-history-ledger', 'staff-no-controls', 'simulated409-real-readback', 'real419-session-no-replay', 'real401-login-no-replay', 'late-read-different-customer-isolation'], failures, observedExpectedErrors, externalRequests }, null, 2))
  console.log(`PASS shipment browser: original orders #${id}, #${second.id}; ${measurements.length} viewport checks; real shipment API, 401/419 and readback; Stage intercepted, no external requests. Screenshots: ${screenshots}`)
} catch (error) {
  // 僅回報階段及訊息，不列出憑證、HTTP 標頭、付款表單或完整 subprocess 輸出。
  console.error(`FAIL shipment browser [${phase}]: ${error.message}`)
  process.exitCode = 1
} finally {
  // 即使任一斷言失敗也關閉本次 browser，不在此重設 fixture 或既有站台。
  await browser?.close()
}
