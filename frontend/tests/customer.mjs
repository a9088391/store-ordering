import assert from 'node:assert/strict'
import { verifyEcpayCheckout } from './ecpay.mjs'

// 以既有真實 Chrome 入口驗證兩位顧客；付款僅走受控 fixture，合成原單以取消清理。
export async function verifyCustomerOrders({ context, page, origin, testCookie, accounts, submitLogin, expectLogout, expectOrderLayout }) {
  // 為兩個顧客準備各自的合成資料及計數，另開 context 避免沿用總部會話。
  const first = 'customer1@example.test'
  const second = 'customer2@example.test'
  const recipient = { name: '合成顧客' + '𠮷'.repeat(96), address: '合成地址' + '測'.repeat(496) }
  let firstId
  let secondId
  let posts = 0
  let cancels = 0
  const bodies = []
  const errors = []
  const buyer = await context.browser().newContext({ baseURL: origin })
  const customerPage = await buyer.newPage()
  customerPage.setDefaultTimeout(8000)
  // 來源限流沿用真實回應；只在明確 429 後依 Retry-After 等候並再登入一次。
  async function loginCustomer(email) {
    // 每次先觀察登入 POST 的真實結果，只在明確限流後容許一次重試。
    for (let attempt = 0; attempt < 2; attempt++) {
      // 先註冊回應觀察，避免把已點擊按鈕誤認為登入成功。
      const responsePromise = customerPage.waitForResponse((response) => (
        new URL(response.url()).pathname === '/api/login' && response.request().method() === 'POST'
      ))
      await submitLogin(customerPage, email, accounts[email])
      const response = await responsePromise
      if (response.status() !== 429) {
        assert.equal(response.status(), 200)
        return
      }
      // 核對限流代碼、等待秒數與嘗試次數，不能把未知失敗當成可自動重送。
      assert.equal((await response.json()).code, 'LOGIN_THROTTLED')
      const seconds = Number(response.headers()['retry-after'])
      assert.equal(
        Number.isInteger(seconds)
        && seconds > 0
        && seconds <= 60,
        true
      )
      assert.equal(attempt, 0)
      console.log(`INFO：顧客登入收到 429 LOGIN_THROTTLED，依 Retry-After 等待 ${seconds + 1} 秒後重試一次。`)
      // Promise 回呼只依伺服器期限安排等待，不建立額外登入或業務操作。
      await new Promise((resolve) => setTimeout(resolve, (seconds + 1) * 1000))
    }
  }

  // 頁面例外同樣列為失敗；不把 API 會話或合成本文寫進輸出。
  customerPage.on('pageerror', (error) => errors.push(error.message))

  try {
    // 先確認隔離 cookie，才從主測試已讀取的私密檔取顧客密碼。
    const initial = await buyer.request.get('/api/session')
    assert.equal(initial.status(), 200)
    // 只比對呼叫端傳入的隔離 cookie 名稱，通過後才允許輸入顧客密碼。
    assert.equal((await buyer.cookies(origin)).some((cookie) => cookie.name === testCookie), true)
    for (const email of [first, second]) assert.equal(typeof accounts[email], 'string')
    await customerPage.goto('/')
    await loginCustomer(first)
    await customerPage.getByRole('heading', { name: '建立訂單', exact: true }).waitFor()
    const navigation = customerPage.getByRole('navigation', { name: '工作區' })
    assert.deepEqual(await navigation.getByRole('button').allTextContents(), ['選購商品', '我的訂單'])
    assert.equal(await customerPage.getByLabel('門市', { exact: true }).count(), 0)
    await customerPage.getByLabel('商品', { exact: true }).selectOption('1')
    await customerPage.getByRole('button', { name: '新增品項', exact: true }).click()

    // 空白及超長收件資料不能產生 HTTP 建單；有效邊界以 Unicode 字元計算。
    customerPage.on('request', (request) => {
      if (new URL(request.url()).pathname === '/api/orders' && request.method() === 'POST') {
        posts++
        bodies.push(request.postData())
      }
    })
    await customerPage.getByLabel('收件姓名', { exact: true }).fill('　')
    await customerPage.getByLabel('收件地址', { exact: true }).fill(recipient.address)
    await customerPage.getByRole('button', { name: '建立訂單', exact: true }).click()
    await customerPage
      .getByRole('status')
      .filter({ hasText: '請填寫收件姓名' })
      .waitFor()
    assert.equal(posts, 0)
    await customerPage.getByLabel('收件姓名', { exact: true }).fill(recipient.name + '超')
    await customerPage.getByRole('button', { name: '建立訂單', exact: true }).click()
    await customerPage
      .getByRole('status')
      .filter({ hasText: '請填寫收件姓名' })
      .waitFor()
    assert.equal(posts, 0)
    await customerPage.getByLabel('收件姓名', { exact: true }).fill(recipient.name)
    await expectOrderLayout(customerPage)

    // 首次真實建單送達後丟棄回應，確保畫面保留原鍵及收件本文。
    await customerPage.route(`${origin}/api/orders`, async (route) => {
      // 只攔截建單 POST；提交至真實 API 後核對本人原單，再丟棄回應。
      if (route.request().method() !== 'POST') return route.continue()
      const response = await route.fetch()
      assert.equal(response.status(), 201)
      const { data } = await response.json()
      firstId = data.id
      assert.deepEqual(data.recipient, recipient)
      assert.equal(data.storeId, 1)
      assert.equal(data.status, 'awaiting_payment')
      assert.equal(data.payment, null)
      await route.abort()
    })
    await customerPage.getByRole('button', { name: '建立訂單', exact: true }).click()
    await customerPage
      .getByRole('status')
      .filter({ hasText: '建立結果尚未確認' })
      .waitFor()
    assert.equal(posts, 1)
    const original = bodies[0]
    assert.equal(Object.hasOwn(JSON.parse(original), 'storeId'), false)
    assert.deepEqual(JSON.parse(original).recipient, recipient)
    await customerPage.unroute(`${origin}/api/orders`)
    await customerPage.reload()
    await customerPage.getByRole('button', { name: '確認同一筆訂單', exact: true }).waitFor()
    assert.equal(posts, 1)
    assert.equal(await customerPage.getByLabel('收件姓名', { exact: true }).inputValue(), recipient.name)
    assert.equal(await customerPage.getByLabel('收件地址', { exact: true }).isDisabled(), true)

    // 模擬資料重建後同號帳號的新世代：不顯示舊本文，也不自動送出。
    await customerPage.route(`${origin}/api/session`, async (route) => {
      // 只替換會話回應的草稿世代，隔離同號帳號重建的前端恢復條件。
      const response = await route.fetch()
      const session = await response.json()
      session.user.draftScope = (session.user.draftScope[0] === '0' ? '1' : '0').repeat(64)
      await route.fulfill({ response, json: session })
    })
    await customerPage.reload()
    await customerPage.getByRole('heading', { name: '建立訂單', exact: true }).waitFor()
    assert.equal(await customerPage.getByLabel('收件姓名', { exact: true }).inputValue(), '')
    assert.equal(await customerPage.getByRole('button', { name: '確認同一筆訂單', exact: true }).count(), 0)
    assert.equal(posts, 1)
    await customerPage.unroute(`${origin}/api/session`)
    await customerPage.reload()
    await customerPage.getByRole('button', { name: '確認同一筆訂單', exact: true }).waitFor()
    assert.equal(await customerPage.getByLabel('收件姓名', { exact: true }).inputValue(), recipient.name)
    assert.equal(posts, 1)

    // 換帳號後沒有上一位顧客的草稿或訂單；直接網址及後台 API 同受授權保護。
    await expectLogout(customerPage)
    await loginCustomer(second)
    await customerPage.getByRole('heading', { name: '建立訂單', exact: true }).waitFor()
    assert.equal(await customerPage.getByLabel('收件姓名', { exact: true }).inputValue(), '')
    assert.equal(await customerPage.getByRole('button', { name: '確認同一筆訂單', exact: true }).count(), 0)
    await navigation.getByRole('button', { name: '我的訂單', exact: true }).click()
    await customerPage.getByRole('heading', { name: '我的訂單', exact: true }).waitFor()
    // 在頁面內直接比對清單標題與原生焦點，確認導覽順序已完成。
    assert.equal(await customerPage.locator('#order-list-heading').evaluate((heading) => heading === document.activeElement), true)
    await customerPage.getByLabel('訂單編號', { exact: true }).fill(String(firstId))
    await customerPage.getByRole('button', { name: '套用篩選', exact: true }).click()
    await customerPage
      .getByRole('status')
      .filter({ hasText: '找不到符合條件的訂單' })
      .waitFor()
    const forbidden = await customerPage.goto(`/api/orders/${firstId}`)
    assert.equal(forbidden.status(), 404)
    for (const path of ['/api/stores/1/inventory', '/api/mock-payments']) {
      const response = await buyer.request.get(path)
      assert.equal(response.status(), path.includes('inventory') ? 404 : 403)
    }
    await customerPage.goto('/')
    await customerPage.getByRole('heading', { name: '建立訂單', exact: true }).waitFor()
    await customerPage.getByLabel('商品', { exact: true }).selectOption('1')
    await customerPage.getByRole('button', { name: '新增品項', exact: true }).click()
    await customerPage.getByLabel('收件姓名', { exact: true }).fill('合成顧客二')
    await customerPage.getByLabel('收件地址', { exact: true }).fill('合成地址二號')
    // 精確觀察第二位顧客的建單 POST，避免後續用第一位顧客的單號判斷。
    const secondResponse = customerPage.waitForResponse((response) => (
      new URL(response.url()).pathname === '/api/orders' && response.request().method() === 'POST'
    ))
    await customerPage.getByRole('button', { name: '建立訂單', exact: true }).click()
    const createdSecond = await secondResponse
    assert.equal(createdSecond.status(), 201)
    secondId = (await createdSecond.json()).data.id
    await customerPage.getByRole('heading', { name: `訂單 #${secondId}`, exact: true }).waitFor()
    await customerPage.getByRole('button', { name: '取消訂單', exact: true }).click()
    await customerPage
      .getByRole('status')
      .filter({ hasText: '已取消訂單。' })
      .waitFor()
    await customerPage.getByRole('button', { name: '← 返回訂單清單', exact: true }).click()
    await customerPage.getByRole('button', { name: `查看訂單 #${secondId}`, exact: true }).waitFor()
    assert.equal(await customerPage.getByRole('button', { name: `查看訂單 #${firstId}`, exact: true }).count(), 0)
    await expectOrderLayout(customerPage)
    await navigation.getByRole('button', { name: '選購商品', exact: true }).click()
    // 切回選購頁後核對標題焦點，不觸發新的建單。
    assert.equal(await customerPage.locator('#create-order-heading').evaluate((heading) => heading === document.activeElement), true)

    // 同帳號恢復後仍由使用者確認；回應收件資料錯綁不可清掉原本文。
    await expectLogout(customerPage)
    await loginCustomer(first)
    await customerPage.getByRole('button', { name: '確認同一筆訂單', exact: true }).waitFor()
    assert.equal(posts, 2)
    await customerPage.route(`${origin}/api/orders`, async (route) => {
      // 真實同鍵重送後只改收件人，確認前端拒收錯綁定且仍保留原本文。
      if (route.request().method() !== 'POST') return route.continue()
      const response = await route.fetch()
      assert.equal(response.status(), 200)
      const body = await response.json()
      body.data.recipient.name = '另一位合成收件人'
      await route.fulfill({ response, json: body })
    })
    await customerPage.getByRole('button', { name: '確認同一筆訂單', exact: true }).click()
    await customerPage
      .getByRole('status')
      .filter({ hasText: '建立結果尚未確認' })
      .waitFor()
    assert.equal(bodies.at(-1), original)
    await customerPage.unroute(`${origin}/api/orders`)

    // 419 只讀會話，不自動重送；同身分的已保存本文在新工作區仍可恢復。
    await customerPage.route(`${origin}/api/orders`, async (route) => {
      // 只在建單 POST 注入會話失效回應，驗證恢復不會自動重送。
      if (route.request().method() !== 'POST') return route.continue()
      await route.fulfill({ status: 419, contentType: 'application/json', body: '{"code":"CSRF_MISMATCH"}' })
    })
    await customerPage.getByRole('button', { name: '確認同一筆訂單', exact: true }).click()
    await customerPage
      .getByRole('status')
      .filter({ hasText: '登入狀態已更新。' })
      .waitFor()
    await customerPage.getByRole('button', { name: '確認同一筆訂單', exact: true }).waitFor()
    assert.equal(posts, 4)
    assert.equal(bodies.at(-1), original)
    await customerPage.unroute(`${origin}/api/orders`)
    await customerPage.getByRole('button', { name: '確認同一筆訂單', exact: true }).click()
    await customerPage
      .getByRole('status')
      .filter({ hasText: `已確認訂單 #${firstId}。` })
      .waitFor()
    assert.equal(posts, 5)
    assert.equal(bodies.at(-1), original)
    assert.equal(await customerPage.getByRole('button', { name: '發起付款', exact: true }).count(), 0)
    await customerPage.getByText(recipient.address, { exact: true }).waitFor()
    // 原本文已確認後核對詳情標題焦點，後續長地址仍使用同一筆資料。
    assert.equal(await customerPage.locator('#order-detail-heading').evaluate((heading) => heading === document.activeElement), true)
    // 長地址在窄版與桌機皆須留在自己的欄位，並真正換行。
    for (const width of [320, 390, 480, 481, 1280]) {
      await customerPage.setViewportSize({ width, height: 900 })
      // 透過原生文字範圍核對多行地址與容器寬度，避免整頁未溢位卻局部裁切。
      const addressFits = await customerPage.getByText(recipient.address, { exact: true }).evaluate((cell) => {
        const range = document.createRange()
        range.selectNodeContents(cell)
        return cell.scrollWidth <= cell.clientWidth && range.getClientRects().length > 1
      })
      assert.equal(addressFits, true)
    }
    await customerPage.getByText('訂單已成立並保留庫存', { exact: false }).waitFor()
    await expectOrderLayout(customerPage)

    // 總部仍可查到同一張顧客單，但不能從共用明細啟動模擬付款。
    await page
      .getByRole('navigation', { name: '工作區' })
      .getByRole('button', { name: '訂單清單', exact: true })
      .click()
    await page.getByLabel('訂單編號', { exact: true }).fill(String(firstId))
    await page.getByLabel('訂單狀態', { exact: true }).selectOption('')
    await page.getByLabel('建立起日（含）', { exact: true }).fill('')
    await page.getByLabel('建立迄日（不含）', { exact: true }).fill('')
    await page.getByRole('button', { name: '套用篩選', exact: true }).click()
    await page.getByRole('button', { name: `查看訂單 #${firstId}`, exact: true }).click()
    await page.getByRole('heading', { name: `訂單 #${firstId}`, exact: true }).waitFor()
    await page.getByText(recipient.address, { exact: true }).waitFor()
    assert.equal(await page.getByRole('button', { name: '發起付款', exact: true }).count(), 0)
    assert.equal(await page.getByRole('button', { name: /前往綠界測試付款/ }).count(), 0)

    // 取消送達後回應中斷且首次回讀失敗；只能手動重讀，不能自動再取消。
    let failRead = false
    await customerPage.route(`${origin}/api/orders/${firstId}/cancel`, async (route) => {
      // 取消先由真實 API 提交，之後才安排回讀失敗與丟失取消回應。
      cancels++
      const response = await route.fetch()
      assert.equal(response.status(), 200)
      failRead = true
      await route.abort()
    })
    await customerPage.route(`${origin}/api/orders/${firstId}`, async (route) => {
      // 僅消耗一次已安排的讀取故障，其他 GET 保持原路徑。
      if (!failRead) return route.continue()
      failRead = false
      await route.fulfill({ status: 503, body: '{}' })
    })
    await customerPage.getByRole('button', { name: '取消訂單', exact: true }).click()
    await customerPage
      .getByRole('alert')
      .filter({ hasText: '無法讀取訂單詳情' })
      .waitFor()
    await customerPage
      .getByRole('status')
      .filter({ hasText: '取消結果尚未確認' })
      .waitFor()
    assert.equal(cancels, 1)
    await customerPage.getByRole('button', { name: '重新讀取訂單詳情', exact: true }).click()
    await customerPage
      .getByRole('status')
      .filter({ hasText: '已確認訂單取消。' })
      .waitFor()
    assert.equal(cancels, 1)
    assert.deepEqual(await customerPage
      .getByRole('table', { name: '庫存異動紀錄' })
      .locator('tbody tr td:first-child')
      .allTextContents(), ['保留', '釋放'])
    await customerPage.getByRole('button', { name: '← 返回訂單清單', exact: true }).click()
    const row = customerPage.getByRole('row').filter({ has: customerPage.getByRole('rowheader', { name: `#${firstId}`, exact: true }) })
    await row.getByText('已取消', { exact: true }).waitFor()
    assert.equal(await customerPage.getByRole('button', { name: `查看訂單 #${secondId}`, exact: true }).count(), 0)
    await expectOrderLayout(customerPage)
    assert.deepEqual(errors, [])
    console.log('PASS：兩顧客本人查單／直接網址隔離、Unicode 收件邊界、首次回應丟失同鍵重送、同號新世代隔離／換帳號／419 復原、取消未知結果安全回讀、總部無顧客付款入口及五寬版面。')
    // 沿用已登入顧客與既有版面檢查，不新增登入或放寬來源限流。
    await verifyEcpayCheckout({ page: customerPage, buyer, origin, foreignOrderId: secondId, expectOrderLayout })
  } catch (error) {
    // 回報失敗時只留下已知單號，例外交回上層遮蔽，不輸出顧客本文。
    console.error('顧客測試已知訂單編號', { firstId, secondId })
    throw error
  } finally {
    // 結束此顧客專用 context，既有測試站及資料由原流程持有。
    await buyer.close()
  }
}
