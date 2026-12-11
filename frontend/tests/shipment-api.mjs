import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import ts from 'typescript'

// 透過公開 API 函式驗證外部回應邊界；不暴露私有 validator 或連到任何服務。
const source = await readFile(new URL('../src/api.ts', import.meta.url), 'utf8')
const compiled = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ES2022 } }).outputText
const api = await import(`data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`)
const time = '2026-12-06T01:02:03.123456Z'
const nodes = ['pending', 'shipped', 'delivered']
const base = {
  id: 7, storeId: 1, createdBy: 4, status: 'paid', total: 45, createdAt: time, expiresAt: time,
  recipient: { name: '合成顧客', address: '合成地址' },
  items: [{ productId: 1, name: '咖啡', quantity: 1, unitPrice: 45, subtotal: 45 }],
  history: [{ status: 'paid', occurredAt: time }],
  // 逐類型產生受控異動快照，只供公開 API 回應驗證，不作資料庫證據。
  stockLedger: ['reserved', 'released', 'deducted'].map((type) => ({ productId: 1, quantity: 1, type, occurredAt: time })),
  payment: { id: '12345678-1234-1234-1234-123456789abc', status: 'paid', pendingReason: null, provider: 'ecpay', environment: 'stage', merchantTradeNo: '12345678901234567890' },
  anomalies: [],
}
let payload
let observed
const originalFetch = globalThis.fetch
// 以受控 JSON 回應記錄請求，不截斷正式函式的狀態及綁定驗證。
globalThis.fetch = async (path, options) => {
  // 記錄正式 API 實際送出的 path 與選項，再回傳目前指定的 fixture。
  observed = { path, options }
  return new Response(JSON.stringify({ data: payload }), { status: 200 })
}
const signal = new AbortController().signal

try {
  // 每個合法節點都能供總部及本人讀取，歷程恰為固定順序的前綴。
  for (const [index, status] of nodes.entries()) {
    // 以節點前綴建立歷程，內層 map 保持原時間，分別驗總部及本人讀取。
    payload = { ...base, shipment: { status, history: nodes.slice(0, index + 1).map((node) => ({ status: node, occurredAt: time })) } }
    assert.equal((await api.getOrder(7, 1, signal)).shipment.status, status)
    assert.equal((await api.getOrder(7, null, signal, 4)).shipment.status, status)
  }

  // 缺漏、重複、跳步、倒序時間、非 UTC 或終節點不符都不能成為可信詳情。
  for (const shipment of [
    { status: 'pending' },
    { status: 'pending', history: [] },
    { status: 'delivered', history: [{ status: 'pending', occurredAt: time }, { status: 'delivered', occurredAt: time }] },
    { status: 'shipped', history: [{ status: 'pending', occurredAt: time }, { status: 'pending', occurredAt: time }] },
    { status: 'pending', history: [{ status: 'pending', occurredAt: '2026-12-06T09:02:03+08:00' }] },
    { status: 'shipped', history: [{ status: 'pending', occurredAt: time }, { status: 'shipped', occurredAt: '2026-12-06T01:02:03.123455Z' }] },
    { status: 'delivered', history: [{ status: 'pending', occurredAt: time }] },
  ]) {
    payload = { ...base, shipment }
    await assert.rejects(api.getOrder(7, 1, signal))
  }

  // 過時的出貨重送可收到已送達；回應仍須綁定原單、門市及合法 action 終局。
  // 以完整節點 map 建立已送達回應，逐操作核對相同原單與 HTTP 欄位。
  payload = { ...base, shipment: { status: 'delivered', history: nodes.map((status) => ({ status, occurredAt: time })) } }
  await api.updateShipment(7, 1, 'ship', 'test-csrf', signal)
  assert.equal(observed.path, '/api/orders/7/shipment/ship')
  assert.equal(observed.options.method, 'POST')
  assert.equal(observed.options.headers['X-CSRF-TOKEN'], 'test-csrf')
  await api.updateShipment(7, 1, 'deliver', 'test-csrf', signal)
  assert.equal(observed.path, '/api/orders/7/shipment/deliver')
  await assert.rejects(api.updateShipment(8, 1, 'ship', 'test-csrf', signal))
  await assert.rejects(api.updateShipment(7, 2, 'ship', 'test-csrf', signal))
  payload = { ...base, shipment: { status: 'pending', history: [{ status: 'pending', occurredAt: time }] } }
  await assert.rejects(api.updateShipment(7, 1, 'ship', 'test-csrf', signal))
  // 改為合法已出貨前綴，確認 deliver 不接受仍停留 shipped 的回應。
  payload = { ...base, shipment: { status: 'shipped', history: nodes.slice(0, 2).map((status) => ({ status, occurredAt: time })) } }
  await assert.rejects(api.updateShipment(7, 1, 'deliver', 'test-csrf', signal))
  console.log('PASS shipment API: three states, ordered UTC history, original-order binding and action responses.')
} catch (error) {
  // 避免 data URL 堆疊輸出整份模組，保留可辨識的失敗原因與退出碼。
  console.error(`FAIL shipment API: ${error.message}`)
  process.exitCode = 1
} finally {
  // 即使斷言失敗也還原全域 fetch，不讓離線 stub 影響後續執行。
  globalThis.fetch = originalFetch
}
