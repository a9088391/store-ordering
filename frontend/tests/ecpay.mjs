import assert from 'node:assert/strict'
import { randomUUID } from 'node:crypto'

const stage = 'https://payment-stage.ecpay.com.tw/Cashier/AioCheckOut/V5'

// 真實登入及建單走呼叫端已核對的 origin；供應商與 ECPay 結果僅以限縮 route fixture 驗證前端，不連外。
export async function verifyEcpayCheckout({ page, buyer, origin, foreignOrderId, expectOrderLayout }) {
  const sessionResponse = await buyer.request.get('/api/session')
  const session = await sessionResponse.json()
  assert.equal(session.user.role, 'customer')
  const createdIds = []
  let order
  let checkoutPosts = 0
  let queryPosts = 0
  let forms = 0
  let checkoutMode = 'invalid'
  let queryMode = 'unknown'
  let failRead = false
  let tradeNo = ''
  let paymentId = ''
  const submittedTrades = []
  const errors = []
  const externalRequests = []
  const unexpectedOrderWrites = []
  // 只記錄頁面例外，不輸出會話或付款欄位。
  const onError = (error) => errors.push(error.message)
  page.on('pageerror', onError)
  // 付款恢復不得另建單或自動取消，真正 fixture 建立及清理由獨立 API context 處理。
  const onRequest = (request) => {
    const path = new URL(request.url()).pathname
    if (
      request.method() === 'POST'
      && (
        path === '/api/orders'
        || /^\/api\/orders\/\d+\/cancel$/.test(path)
      )
    ) {
      unexpectedOrderWrites.push(path)
    }
  }
  page.on('request', onRequest)

  // 每筆 fixture 由真實本人 API 建立，結束時只取消本次仍待付款的原單。
  async function createFixture() {
    const response = await buyer.request.post('/api/orders', {
      headers: { 'X-CSRF-TOKEN': session.csrfToken, Accept: 'application/json' },
      data: { operationKey: randomUUID(), recipient: { name: '合成付款顧客', address: '合成付款地址' }, items: [{ productId: 1, quantity: 1 }] },
    })
    assert.equal(response.status(), 201)
    const data = (await response.json()).data
    createdIds.push(data.id)
    // 每張合成原單有自己的模擬交易；同一張的表單不得送出第二次。
    tradeNo = randomUUID().replaceAll('-', '').slice(0, 20)
    paymentId = randomUUID()
    return data
  }

  // fixture 只呈現契約允許的交易、歷程和庫存組合，不拿它當後端付款成功證據。
  function processing(data) {
    return {
      ...data, status: 'processing', shipment: null,
      payment: { id: paymentId, status: 'pending', pendingReason: 'awaiting_result', provider: 'ecpay', environment: 'stage', merchantTradeNo: tradeNo },
      history: [...data.history, { status: 'processing', occurredAt: data.createdAt }],
    }
  }

  // 同一商店交易只追加一次終局與對應異動，供畫面驗證可信結果的顯示。
  function terminal(status) {
    return {
      ...order, status, shipment: status === 'paid'
        ? { status: 'pending', history: [{ status: 'pending', occurredAt: order.createdAt }] } : null,
      payment: { ...order.payment, status, pendingReason: null },
      history: [...order.history, { status, occurredAt: order.createdAt }],
      stockLedger: [...order.stockLedger, ...order.items.flatMap((item) => (
        (status === 'paid' ? ['released', 'deducted'] : ['released']).map((type) => ({ productId: item.productId, quantity: item.quantity, type, occurredAt: order.createdAt }))
      ))],
    }
  }

  try {
    // 禁止測試意外連外；稍後只允許精確 Stage action 由本機 fixture 回應。
    await page.route('https://**/*', async (route) => {
      externalRequests.push(route.request().url())
      await route.abort()
    })
    // 尚未啟用的真實後端須維持待付款，不能把 503 當付款失敗或自動重試。
    order = await createFixture()
    await page.goto(`/?order=${order.id}`)
    await page.getByRole('heading', { name: `訂單 #${order.id}`, exact: true }).waitFor()
    await page.getByRole('button', { name: '前往綠界測試付款', exact: true }).click()
    await page
      .getByRole('status')
      .filter({ hasText: '請依 README 設定測試環境' })
      .waitFor()
    await page.getByRole('button', { name: '取消訂單', exact: true }).waitFor()
    const actual = await buyer.request.get(`/api/orders/${order.id}`)
    assert.equal((await actual.json()).data.status, 'awaiting_payment')

    // GET 回站只讀目前授權詳情；其餘真實同源請求維持原路徑。
    await page.route(`${origin}/api/orders/*`, async (route) => {
      if (route.request().method() !== 'GET' || new URL(route.request().url()).pathname !== `/api/orders/${order.id}`) return route.continue()
      if (failRead) {
        failRead = false
        return route.fulfill({ status: 503, json: {} })
      }
      await route.fulfill({ json: { data: order } })
    })
    await page.route(`${origin}/api/orders/*/ecpay/checkout`, async (route) => {
      checkoutPosts++
      assert.equal(route.request().method(), 'POST')
      assert.equal((await route.request().allHeaders())['x-csrf-token'], session.csrfToken)
      if (checkoutMode === 'unavailable') {
        failRead = true
        return route.fulfill({ status: 503, json: {} })
      }
      order = order.status === 'awaiting_payment' ? processing(order) : order
      const fields = { MerchantID: '3002607', MerchantTradeNo: tradeNo, TotalAmount: String(order.total), ChoosePayment: 'Credit', CheckMacValue: 'A'.repeat(64) }
      await route.fulfill({ json: { data: order, checkout: { provider: 'ecpay', environment: 'stage', method: 'POST', action: checkoutMode === 'invalid' ? 'https://payment.ecpay.com.tw/Cashier/AioCheckOut/V5' : stage, fields } } })
    })
    // 完整攔截唯一官方 Stage action；原生 form 必須保留 POST 與相同交易欄位。
    await page.route(stage, async (route) => {
      forms++
      assert.equal(route.request().method(), 'POST')
      const fields = new URLSearchParams(route.request().postData())
      assert.equal(fields.get('MerchantTradeNo'), tradeNo)
      assert.equal(submittedTrades.includes(tradeNo), false, '已提交的原交易不得再送第二份表單')
      submittedTrades.push(tradeNo)
      assert.equal(fields.get('MerchantID'), '3002607')
      assert.equal(fields.get('TotalAmount'), String(order.total))
      assert.equal(fields.get('ChoosePayment'), 'Credit')
      assert.equal(fields.get('CheckMacValue'), 'A'.repeat(64))
      await route.fulfill({ contentType: 'text/html; charset=utf-8', body: `<p>Stage 訂單編號重複，請回原訂單查詢</p><a href="${origin}/?order=${order.id}">返回店舖</a>` })
    })
    // 服務不可用後回讀也失敗時，提示必須保留未確認，不能聲稱已讀取原單。
    checkoutMode = 'unavailable'
    await page.getByRole('button', { name: '前往綠界測試付款', exact: true }).click()
    await page
      .getByRole('status')
      .filter({ hasText: '原訂單詳情尚未確認，請重新讀取。' })
      .waitFor()
    assert.equal(forms, 0)
    await page.getByRole('button', { name: '重新讀取訂單詳情', exact: true }).click()
    await page.getByRole('button', { name: '前往綠界測試付款', exact: true }).waitFor()
    checkoutMode = 'invalid'
    // 錯誤 action 是未知結果；回讀原單並等使用者操作，不得送到正式金流。
    await page.getByRole('button', { name: '前往綠界測試付款', exact: true }).click()
    await page
      .getByRole('status')
      .filter({ hasText: '同一筆付款仍在處理中' })
      .waitFor()
    assert.equal(forms, 0)
    assert.equal(checkoutPosts, 2)
    assert.equal(queryPosts, 0)
    await page.getByText(tradeNo, { exact: true }).waitFor()
    await expectOrderLayout(page)

    // 未送出表單的本機失敗仍可手動重試；Stage 重複拒絕後回原單只可查詢。
    checkoutMode = 'valid'
    await page.getByRole('button', { name: '重試前往綠界測試付款', exact: true }).click()
    await page.getByText('Stage 訂單編號重複，請回原訂單查詢', { exact: true }).waitFor()
    await page.getByRole('link', { name: '返回店舖', exact: true }).click()
    await page.getByText(tradeNo, { exact: true }).waitFor()
    assert.equal(forms, 1)
    assert.equal(checkoutPosts, 3)
    assert.equal(queryPosts, 0)
    assert.equal(await page.getByRole('button', { name: /前往綠界測試付款/ }).count(), 0, '已送出 Stage 表單且回站後，只能查詢原付款，不能重新開啟已登錄交易')
    await page.getByText('請手動查詢原付款結果', { exact: false }).waitFor()
    await page.getByText(paymentId, { exact: true }).waitFor()
    const retainedLedger = await page
      .getByRole('table', { name: '庫存異動紀錄' })
      .locator('tbody tr td:first-child')
      .allTextContents()
    assert.deepEqual(retainedLedger, ['保留'])

    await page.route(`${origin}/api/orders/*/ecpay/query`, async (route) => {
      queryPosts++
      assert.equal(route.request().method(), 'POST')
      assert.equal((await route.request().allHeaders())['x-csrf-token'], session.csrfToken)
      if (queryMode === 'unknown') {
        failRead = true
        return route.abort()
      }
      if (queryMode === 'identity') return route.fulfill({ json: { data: { ...order, payment: { ...order.payment, merchantTradeNo: 'f'.repeat(20) } } } })
      if (queryMode === 'expired-session') return route.fulfill({ status: 419, json: { code: 'CSRF_MISMATCH' } })
      if (queryMode === 'missing-shipment') return route.fulfill({ json: { data: { ...terminal('paid'), shipment: null } } })
      order = terminal(queryMode)
      await route.fulfill({ json: { data: order } })
    })
    // 查單未知且回讀失敗時保留手動恢復；重新讀取不能再發 POST 或 form。
    await page.getByRole('button', { name: '查詢付款結果', exact: true }).click()
    await page
      .getByRole('alert')
      .filter({ hasText: '無法讀取訂單詳情' })
      .waitFor()
    await page.getByRole('button', { name: '重新讀取訂單詳情', exact: true }).click()
    await page.getByText(tradeNo, { exact: true }).waitFor()
    assert.equal(queryPosts, 1)
    assert.equal(forms, 1)
    assert.equal(await page.getByRole('button', { name: /前往綠界測試付款/ }).count(), 0, '查詢失敗不得重新開啟 Stage 表單')

    // 付款成功卻沒有待出貨的回應不符合原子履約契約，只能回讀原單。
    queryMode = 'missing-shipment'
    await page.getByRole('button', { name: '查詢付款結果', exact: true }).click()
    await page
      .getByRole('status')
      .filter({ hasText: '同一筆付款仍在處理中' })
      .waitFor()
    assert.equal(await page.getByText('待出貨（模擬物流）', { exact: false }).count(), 0)
    assert.equal(forms, 1)
    queryMode = 'identity'
    await page.getByRole('button', { name: '查詢付款結果', exact: true }).click()
    await page
      .getByRole('status')
      .filter({ hasText: '同一筆付款仍在處理中' })
      .waitFor()
    assert.equal(await page.getByText('f'.repeat(20), { exact: true }).count(), 0)
    queryMode = 'expired-session'
    await page.getByRole('button', { name: '查詢付款結果', exact: true }).click()
    await page
      .getByRole('status')
      .filter({ hasText: '登入狀態已更新。' })
      .waitFor()
    await page.getByText(tradeNo, { exact: true }).waitFor()
    assert.equal(queryPosts, 4)
    assert.equal(forms, 1)
    assert.equal(await page.getByRole('button', { name: /前往綠界測試付款/ }).count(), 0, '419 後重新確認身分不得恢復表單重試')

    // 付款成功顯示待出貨且不再有結帳入口；配送操作由後續功能提供。
    queryMode = 'paid'
    await page.getByRole('button', { name: '查詢付款結果', exact: true }).click()
    await page
      .getByRole('status')
      .filter({ hasText: '已確認付款成功。' })
      .waitFor()
    await page.getByText('待出貨（模擬物流）', { exact: false }).waitFor()
    assert.equal(await page.getByRole('button', { name: /前往綠界測試付款/ }).count(), 0)
    await expectOrderLayout(page)

    // 另一筆可信失敗只顯示釋放，不建立出貨，也不能重新結帳。
    order = processing(await createFixture())
    await page.goto(`/?order=${order.id}`)
    await page.getByText(tradeNo, { exact: true }).waitFor()
    queryMode = 'failed'
    await page.getByRole('button', { name: '查詢付款結果', exact: true }).click()
    await page
      .getByRole('status')
      .filter({ hasText: '已確認付款失敗，保留庫存已釋放。' })
      .waitFor()
    assert.equal(await page.getByRole('button', { name: /前往綠界測試付款/ }).count(), 0)
    await page.getByText('尚未建立出貨紀錄', { exact: false }).waitFor()

    // 尚未提交的重試資格只屬於這次頁面；離頁、換單及再次讀入皆不可帶回。
    order = await createFixture()
    await page.goto(`/?order=${order.id}`)
    checkoutMode = 'invalid'
    await page.getByRole('button', { name: '前往綠界測試付款', exact: true }).click()
    await page.getByRole('button', { name: '重試前往綠界測試付款', exact: true }).waitFor()
    await page.getByRole('button', { name: '← 返回訂單清單', exact: true }).click()
    await page.getByRole('button', { name: `查看訂單 #${order.id}`, exact: true }).click()
    await page.getByText(tradeNo, { exact: true }).waitFor()
    assert.equal(await page.getByRole('button', { name: /前往綠界測試付款/ }).count(), 0, '離頁後重新開單不能恢復本機表單重試資格')

    // 正常首次結帳仍可送出一次；換單不能取得另一張訂單的重試資格。
    order = await createFixture()
    await page.goto(`/?order=${order.id}`)
    checkoutMode = 'valid'
    await page.getByRole('button', { name: '前往綠界測試付款', exact: true }).click()
    await page.getByRole('link', { name: '返回店舖', exact: true }).click()
    await page.getByText(tradeNo, { exact: true }).waitFor()
    assert.equal(forms, 2, '正常首次結帳及尚未提交的手動重試，各僅提交一次')
    assert.equal(await page.getByRole('button', { name: /前往綠界測試付款/ }).count(), 0)
    const totalPosts = checkoutPosts + queryPosts
    await page.goto(`/?order=${foreignOrderId}`)
    await page
      .getByRole('alert')
      .filter({ hasText: '找不到這筆訂單。' })
      .waitFor()
    await page.getByRole('button', { name: '← 返回訂單清單', exact: true }).click()
    await page.getByRole('heading', { name: '我的訂單', exact: true }).waitFor()
    await page.goto('/?order=invalid')
    await page
      .getByRole('alert')
      .filter({ hasText: '找不到這筆訂單。' })
      .waitFor()
    assert.equal(checkoutPosts + queryPosts, totalPosts)
    assert.deepEqual(errors, [])
    assert.deepEqual(externalRequests, [])
    assert.deepEqual(unexpectedOrderWrites, [])
    console.log(`PASS：ECPay 真實來源 ${origin} 停用503與本人回站；首次及未提交表單重試／Stage重複拒絕回站只查原單／離頁換單及query失敗與419不重開／錯交易與缺出貨拒絕／終局與五寬。無連外、另建單或自動取消。`)
  } finally {
    // fixture 的遠端與詳情 routes 不影響真實清理 API，且不清除任何既有資料。
    for (const id of createdIds) {
      // 受控供應商畫面不能改動真實訂單、綁定、庫存或出貨。
      const actualResponse = await buyer.request.get(`/api/orders/${id}`)
      const actual = (await actualResponse.json()).data
      assert.equal(actual.status, 'awaiting_payment')
      assert.equal(actual.payment, null)
      assert.equal(actual.shipment, null)
      assert.deepEqual(actual.stockLedger.map((entry) => entry.type), ['reserved'])
      const response = await buyer.request.post(`/api/orders/${id}/cancel`, { headers: { 'X-CSRF-TOKEN': session.csrfToken, Accept: 'application/json' } })
      assert.equal(response.status(), 200)
    }
    page.off('pageerror', onError)
    page.off('request', onRequest)
  }
}
