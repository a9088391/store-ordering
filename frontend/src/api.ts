type SessionUser = {
  id: number
  name: string
} & (
  { role: 'headquarters'; storeId: null }
  | { role: 'staff'; storeId: number }
  | { role: 'customer'; storeId: null; draftScope: string }
)

export interface Session {
  user: SessionUser | null
  csrfToken: string
}

export interface Credentials {
  email: string
  password: string
}

export interface Store {
  id: number
  name: string
}

export interface Product {
  id: number
  name: string
  price: number
}

export interface ProductPage {
  data: Product[]
  meta: { page: number; perPage: number; total: number }
}

export interface InventoryItem extends Product {
  onHand: number
  available: number
}

export interface InventoryPage {
  data: InventoryItem[]
  meta: { page: number; perPage: number; total: number }
}

const orderStatuses = ['awaiting_payment', 'processing', 'paid', 'failed', 'cancelled', 'expired'] as const
export type OrderStatus = typeof orderStatuses[number]

export interface OrderFilters {
  orderNumber: string
  status: OrderStatus | ''
  from: string
  to: string
}

export interface OrderItemInput {
  productId: number
  quantity: number
}

export interface Recipient {
  name: string
  address: string
}

export type OrderDraft = {
  operationKey: string
  items: OrderItemInput[]
} & ({ storeId: number; recipient?: never } | { storeId?: never; recipient: Recipient })

interface OrderSummary {
  id: number
  storeId: number
  createdBy: number
  status: OrderStatus
  total: number
  createdAt: string
  expiresAt: string
}

export interface OrderPage {
  data: OrderSummary[]
  meta: InventoryPage['meta']
}

export type PaymentStatus = 'pending' | 'paid' | 'failed'
const pendingPaymentReasons = [
  null,
  'creation_unconfirmed',
  'awaiting_result',
  'service_unavailable',
  'payment_not_found',
  'invalid_response',
  'recovery_exhausted',
  'callback_mismatch',
] as const
export type PendingPaymentReason = typeof pendingPaymentReasons[number]

export interface OrderPayment {
  id: string
  status: PaymentStatus
  pendingReason: PendingPaymentReason
  provider?: 'ecpay'
  environment?: 'stage'
  merchantTradeNo?: string
}

export interface EcpayCheckout {
  provider: 'ecpay'
  environment: 'stage'
  method: 'POST'
  action: 'https://payment-stage.ecpay.com.tw/Cashier/AioCheckOut/V5'
  fields: Record<string, string>
}

export interface PaymentAnomaly {
  reason:
    | 'invalid_response'
    | 'payment_id_mismatch'
    | 'order_id_mismatch'
    | 'amount_mismatch'
    | 'currency_mismatch'
    | 'terminal_conflict'
    | 'event_content_conflict'
    | 'callback_mismatch'
  occurredAt: string
}

export interface MockPayment {
  paymentId: string
  orderId: number
  amount: number
  currency: 'TWD'
  status: PaymentStatus
}

export interface MockPaymentPage {
  data: MockPayment[]
  meta: InventoryPage['meta']
}

export type PaymentDispatchMode = 'immediate' | 'delayed'

export interface PaymentDispatch {
  eventId: string
  mode: PaymentDispatchMode
}

export type ShipmentStatus = 'pending' | 'shipped' | 'delivered'
export interface Shipment {
  status: ShipmentStatus
  history: { status: ShipmentStatus; occurredAt: string }[]
}

export interface OrderDetail extends OrderSummary {
  recipient?: Recipient
  shipment?: Shipment | null
  items: (OrderItemInput & { name: string; unitPrice: number; subtotal: number })[]
  history: { status: OrderStatus; occurredAt: string }[]
  stockLedger: (OrderItemInput & { type: 'reserved' | 'released' | 'deducted'; occurredAt: string })[]
  payment: OrderPayment | null
  anomalies: PaymentAnomaly[]
}

export class ApiError extends Error {
  // 保留可分流的協定資訊，避免把伺服器例外或請求內容交給畫面。
  constructor(
    readonly status: number,
    readonly code: string | undefined,
    readonly retryAfter: number,
  ) {
    super(`HTTP ${status}`)
  }
}

// Laravel 提供同來源 cookie session；遇到非 API 重新導向時停止讀取。
async function request<T>(path: string, options?: RequestInit, expectedStatuses?: number[]): Promise<T> {
  // 以同來源模式及固定 API 前綴送出，讓瀏覽器沿用目前 session。
  const response = await fetch(`/api${path}`, {
    ...options,
    mode: 'same-origin',
    redirect: 'error',
    headers: { Accept: 'application/json', ...options?.headers },
  })

  // 穩定錯誤代碼供畫面區分可修正的輸入與仍需確認的結果。
  if (!response.ok) {
    const failure = await response.json()
      // 非 JSON 的錯誤仍保留 HTTP 狀態，但不推定其業務結果。
      .catch(() => null) as { code?: string } | null
    throw new ApiError(response.status, failure?.code, Number(response.headers.get('Retry-After')))
  }

  // 寫入回應必須使用契約的成功狀態；其他狀態仍需要確認結果。
  if (expectedStatuses && !expectedStatuses.includes(response.status)) {
    throw new Error('API 成功狀態與契約不符。')
  }
  // HTTP 與成功狀態核對完成後才解析成功本文，解析失敗仍由呼叫端保留未知結果。
  return await response.json() as T
}

// 身分會控制受保護畫面，只有完整的角色、門市和帳號資訊可用來切換。
function isSessionUser(user: unknown): user is SessionUser {
  // 先排除非物件，後續欄位判斷才有可驗證的候選值。
  if (typeof user !== 'object' || user === null) return false

  const candidate = user as Partial<SessionUser>
  // 逐欄核對身分及角色專屬欄位；此檢查只保護畫面，授權仍由伺服器執行。
  return (
    typeof candidate.id === 'number'
    && Number.isSafeInteger(candidate.id)
    && typeof candidate.name === 'string'
    && (
      (
        candidate.role === 'headquarters'
        && candidate.storeId === null
      )
      || (
        candidate.role === 'customer'
        && candidate.storeId === null
        && typeof candidate.draftScope === 'string'
        && /^[0-9a-f]{64}$/.test(candidate.draftScope)
      )
      || (
        candidate.role === 'staff'
        && Number.isSafeInteger(candidate.storeId)
      )
    )
  )
}

// 會話回應若不完整，交由上層重新確認，不沿用原有身分或 CSRF token。
async function requestSession(path: string, options: RequestInit): Promise<Session> {
  // 先取得同來源會話，再確認身分與 token 都足以重建工作區。
  const session = await request<Session | null>(path, options)
  if (
    typeof session?.csrfToken !== 'string'
    || session.csrfToken.length === 0
    || (
      session.user !== null
      && !isSessionUser(session.user)
    )
  ) {
    throw new Error('會話回應不完整。')
  }

  return session
}

// 讀取目前會話與 token，供初始載入或不明結果時確認。
export function getSession(signal: AbortSignal): Promise<Session> {
  return requestSession('/session', { signal })
}

// 憑證只放在同來源 JSON 本文，以目前會話的 token 通過 CSRF 驗證。
export function login(
  credentials: Credentials,
  csrfToken: string,
  signal: AbortSignal,
): Promise<Session> {
  return requestSession('/login', {
    method: 'POST',
    body: JSON.stringify(credentials),
    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken },
    signal,
  })
}

// 登出也需 CSRF token；回傳新匿名會話供下一次登入使用。
export function logout(csrfToken: string, signal: AbortSignal): Promise<Session> {
  return requestSession('/logout', {
    method: 'POST',
    headers: { 'X-CSRF-TOKEN': csrfToken },
    signal,
  })
}

// 門市清單直接使用後端授權結果。
export async function getStores(signal: AbortSignal): Promise<Store[]> {
  const result = await request<{ data: Store[] }>('/stores', { signal })
  return result.data
}

// 以門市及頁碼讀取庫存，讓畫面切換時可取消已不需要的查詢。
export function getInventory(
  storeId: number,
  page: number,
  signal: AbortSignal,
): Promise<InventoryPage> {
  return request<InventoryPage>(`/stores/${storeId}/inventory?page=${page}`, { signal })
}

// 只接受可無損傳給後端、或從後端顯示的正整數。
export function isPositiveSafeInteger(value: unknown): value is number {
  return (
    typeof value === 'number'
    && Number.isSafeInteger(value)
    && value > 0
  )
}

// 核對保存的操作本文仍符合目前門市及品項限制，避免重送不完整資料。
export function readOrderDraft(body: string, storeId: number | null): OrderDraft {
  // 先解析保存的原始字串並檢查操作外形，拒絕缺少身分範圍或品項的本文。
  const draft = JSON.parse(body) as OrderDraft | null
  if (
    !draft
    || (storeId === null
      ? Object.hasOwn(draft, 'storeId') || !isRecipient(draft.recipient)
      : draft.storeId !== storeId)
    || typeof draft.operationKey !== 'string'
    || draft.operationKey.length === 0
    || !Array.isArray(draft.items)
    || draft.items.length === 0
    || draft.items.length > 100
  ) throw new Error('待確認訂單資料不完整。')

  // 商品不可重複；使用原始本文重送，保留相同操作鍵與內容。
  const products = new Set<number>()
  for (const item of draft.items) {
    if (
      !isPositiveSafeInteger(item?.productId)
      || !isPositiveSafeInteger(item.quantity)
      || products.has(item.productId)
    ) throw new Error('待確認訂單品項不完整。')
    products.add(item.productId)
  }
  return draft
}

// 收件資料保留原值；依 Unicode 字元數限制，拒絕控制字元、格式字元及純空白。
export function isRecipient(value: unknown): value is Recipient {
  // 先確認物件外形，再由逐欄回呼核對原始收件文字。
  if (typeof value !== 'object' || value === null) return false
  const recipient = value as Partial<Recipient>
  // 逐欄驗證原值，不能把截短或清理後的文字當作相同操作本文。
  return Object.keys(value).length === 2 && ([['name', 100], ['address', 500]] as const).every(([field, limit]) => {
    // 與後端採相同字元邊界，避免儲存無法再次送出的本文。
    const text = recipient[field]
    return typeof text === 'string'
      && [...text].length >= 1
      && [...text].length <= limit
      && !/[\p{Cc}\p{Cf}]/u.test(text)
      && /[^\p{Z}\s]/u.test(text)
  })
}

// 顧客商品目錄不提供門市庫存；只接受可顯示的價格及完整分頁。
export async function getProducts(page: number, signal: AbortSignal): Promise<ProductPage> {
  const result = await request<ProductPage | null>(`/products?page=${page}`, { signal })
  // 讀取指定頁後逐筆核對商品、價格與分頁，防止不完整成功資料進入畫面。
  if (
    !Array.isArray(result?.data)
    || result.meta?.page !== page
    || !isPositiveSafeInteger(result.meta.perPage)
    || result.meta.perPage > 100
    || (
      result.meta.total !== 0
      && !isPositiveSafeInteger(result.meta.total)
    )
    // 每筆商品都核對識別、名稱與價格，不只驗證回應外形。
    || !result.data.every((product) => (
      isPositiveSafeInteger(product?.id)
      && typeof product.name === 'string'
      && isPositiveSafeInteger(product.price)
    ))
  ) throw new Error('商品目錄回應不完整。')
  return result
}

// 驗證日期可顯示為台北時間，且 API 保持 UTC 時間格式。
function isUtcTimestamp(value: unknown): boolean {
  return (
    typeof value === 'string'
    && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?Z$/.test(value)
    && Number.isFinite(Date.parse(value))
  )
}

// 門市範圍及摘要欄位相符，才可顯示訂單或進行後續操作。
function isOrderSummary(order: OrderSummary | null | undefined, storeId: number | null, actorId?: number): order is OrderSummary {
  return (
    order !== null
    && order !== undefined
    && (storeId === null ? order.createdBy === actorId : order.storeId === storeId)
    && isPositiveSafeInteger(order.storeId)
    && isPositiveSafeInteger(order.id)
    && isPositiveSafeInteger(order.createdBy)
    && isPositiveSafeInteger(order.total)
    && orderStatuses.includes(order.status)
    && isUtcTimestamp(order.createdAt)
    && isUtcTimestamp(order.expiresAt)
  )
}

// 付款終局須與訂單狀態、保留及庫存異動相符，避免誤確認遠端結果。
function hasCompleteStockLedger(order: OrderDetail): boolean {
  // 建立各類異動應包含的品項，並先排除重複品項或筆數不符的回應。
  const reserved = new Map(order.items.map(({ productId, quantity }) => [productId, quantity]))
  const releasesStock = ['paid', 'failed', 'cancelled', 'expired'].includes(order.status)
  const released = new Map(releasesStock ? reserved : undefined)
  const deducted = new Map(order.status === 'paid' ? reserved : undefined)
  if (
    reserved.size !== order.items.length
    || !Array.isArray(order.stockLedger)
    || order.stockLedger.length !== reserved.size + released.size + deducted.size
  ) return false

  // 每個符合數量與時間格式的異動只能用掉一筆預期紀錄。
  const remaining = { reserved, released, deducted }
  for (const entry of order.stockLedger) {
    if (
      entry?.type !== 'reserved'
      && entry?.type !== 'released'
      && entry?.type !== 'deducted'
    ) return false
    const expected = remaining[entry.type]
    if (
      !expected.has(entry.productId)
      || expected.get(entry.productId) !== entry.quantity
      || !isUtcTimestamp(entry.occurredAt)
    ) return false
    expected.delete(entry.productId)
  }
  return true
}

// 付款識別及狀態必須與訂單狀態一致；未付款及未發起的訂單沒有付款資料。
function hasCoherentPayment(order: OrderDetail): boolean {
  const payment = order.payment
  // 尚未發起或已在付款前取消、到期的訂單，不得帶有付款資料。
  if (
    order.status === 'awaiting_payment'
    || order.status === 'cancelled'
    || order.status === 'expired'
  ) {
    return payment === null
  }

  // 其餘狀態須保有合法付款識別、狀態及待確認原因。
  if (
    !payment
    || !isUuid(payment.id)
    || !['pending', 'paid', 'failed'].includes(payment.status)
    || !pendingPaymentReasons.includes(payment.pendingReason)
  ) return false

  // 顧客付款只接受 Stage 交易；門市原有模擬付款維持原回應形狀。
  if (order.recipient) {
    if (
      payment.provider !== 'ecpay'
      || payment.environment !== 'stage'
      || typeof payment.merchantTradeNo !== 'string'
      || !/^[a-f0-9]{20}$/.test(payment.merchantTradeNo)
    ) return false
  } else if (
    payment.provider !== undefined
    || payment.environment !== undefined
    || payment.merchantTradeNo !== undefined
  ) {
    return false
  }

  // 最後依訂單終局核對付款終局；只有處理中允許保留待確認原因。
  if (order.status === 'processing') return payment.status === 'pending'
  if (order.status === 'paid') return payment.status === 'paid' && payment.pendingReason === null
  return payment.status === 'failed' && payment.pendingReason === null
}

// 異常只能列出契約允許的原因與 UTC 時間。
function hasValidAnomalies(anomalies: unknown): anomalies is PaymentAnomaly[] {
  const reasons: PaymentAnomaly['reason'][] = [
    'invalid_response', 'payment_id_mismatch', 'order_id_mismatch',
    'amount_mismatch', 'currency_mismatch', 'terminal_conflict', 'event_content_conflict', 'callback_mismatch',
  ]
  // 逐筆原因查詢共用允許清單，時間也必須通過相同 UTC 驗證。
  return Array.isArray(anomalies) && anomalies.every((anomaly) => (
    reasons.includes(anomaly?.reason)
    && isUtcTimestamp(anomaly.occurredAt)
  ))
}

// 配送歷程只能是固定節點的前綴；微秒 UTC 字串補齊後比較，避免毫秒截斷漏掉倒序。
function hasCoherentShipment(order: OrderDetail): boolean {
  // 先依是否為顧客單及付款終局，區分未提供、未建立與已存在的配送。
  if (!order.recipient) return order.shipment === undefined
  if (order.status !== 'paid') return order.shipment === null
  const shipment = order.shipment
  // 已付款顧客單的配送必須是固定節點前綴，不能缺漏既有歷程。
  const statuses: ShipmentStatus[] = ['pending', 'shipped', 'delivered']
  if (
    !shipment
    || !statuses.includes(shipment.status)
    || !Array.isArray(shipment.history)
    || shipment.history.length !== statuses.indexOf(shipment.status) + 1
  ) return false

  // 不接受重複、跳步、非 UTC 或比前一個節點更早的時間。
  let previous = ''
  return shipment.history.every((event, index) => {
    if (
      event?.status !== statuses[index]
      || !isUtcTimestamp(event.occurredAt)
      || !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$/.test(event.occurredAt)
    ) return false
    // 將最多六位的小數補齊後按原 UTC 字串比較，避免毫秒轉型丟掉順序精度。
    const current = event.occurredAt.replace(/(?:\.(\d+))?Z$/, (_match, fraction: string | undefined) => `.${(fraction ?? '').padEnd(6, '0')}Z`)
    if (current < previous) return false
    previous = current
    return true
  })
}

// 一併檢查明細及歷程結構，避免把不完整的成功回應當成已確認的寫入。
function isOrderDetail(order: OrderDetail | null | undefined, storeId: number | null, actorId?: number): order is OrderDetail {
  return (
    isOrderSummary(order, storeId, actorId)
    && (order.recipient === undefined ? storeId !== null : isRecipient(order.recipient))
    && hasCoherentShipment(order)
    && Array.isArray(order.items)
    && order.items.length > 0
    && order.items.length <= 100
    // 品項只接受後端保存的整數快照。
    && order.items.every((item) => (
      isPositiveSafeInteger(item?.productId)
      && isPositiveSafeInteger(item.quantity)
      && typeof item.name === 'string'
      && isPositiveSafeInteger(item.unitPrice)
      && isPositiveSafeInteger(item.subtotal)
    ))
    // 歷程沿用狀態與時間契約，庫存異動逐筆核對品項。
    && Array.isArray(order.history)
    && order.history.length > 0
    && order.history.every((event) => orderStatuses.includes(event?.status) && isUtcTimestamp(event.occurredAt))
    && hasCompleteStockLedger(order)
    && hasCoherentPayment(order)
    && hasValidAnomalies(order.anomalies)
  )
}

// 付款與事件識別固定為 UUID，避免用不完整或過長值建立操作路徑。
function isUuid(value: unknown): value is string {
  return typeof value === 'string' && /^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i.test(value)
}

// HQ 清單及決定回應共用欄位驗證，避免接受部分或錯誤綁定資料。
function isMockPayment(payment: MockPayment | null | undefined): payment is MockPayment {
  return (
    isUuid(payment?.paymentId)
    && isPositiveSafeInteger(payment.orderId)
    && isPositiveSafeInteger(payment.amount)
    && payment.currency === 'TWD'
    && ['pending', 'paid', 'failed'].includes(payment.status)
  )
}

// 只送出已套用且有值的篩選條件，回應必須對應此次頁碼及門市。
export async function getOrders(
  storeId: number | null,
  filters: OrderFilters,
  page: number,
  signal: AbortSignal,
  actorId?: number,
): Promise<OrderPage> {
  const params = new URLSearchParams({ page: String(page) })
  if (storeId !== null) params.set('storeId', String(storeId))
  for (const [name, value] of Object.entries(filters)) {
    if (value !== '') params.set(name, value)
  }

  // 確認分頁資訊與可見門市後才交給清單渲染。
  const result = await request<OrderPage | null>(`/orders?${params}`, { signal })
  if (
    !Array.isArray(result?.data)
    || result.meta?.page !== page
    || !isPositiveSafeInteger(result.meta.perPage)
    || result.meta.perPage > 100
    || (
      result.meta.total !== 0
      && !isPositiveSafeInteger(result.meta.total)
    )
    // 清單逐列套用相同身分範圍驗證，不能只信任分頁資訊。
    || !result.data.every((order) => isOrderSummary(order, storeId, actorId))
  ) throw new Error('訂單清單回應不完整。')
  return result
}

// 詳情以所選單號與目前門市核對，避免替換成其他訂單。
export async function getOrder(id: number, storeId: number | null, signal: AbortSignal, actorId?: number): Promise<OrderDetail> {
  // 讀取後同時核對詳情外形及指定單號，才將資料交給目前工作區。
  const result = await request<{ data: OrderDetail } | null>(`/orders/${id}`, { signal })
  if (!isOrderDetail(result?.data, storeId, actorId) || result.data.id !== id) {
    throw new Error('訂單詳情回應不完整。')
  }
  return result.data
}

// 首次建立與重送共用原始本文，並核對訂單確為該帳號提交的品項。
export async function createOrder(
  body: string,
  draft: OrderDraft,
  actorId: number,
  csrfToken: string,
  signal: AbortSignal,
): Promise<OrderDetail> {
  // 只送出保存的原始本文，並限制可接受的首次建立與同鍵重送狀態。
  const result = await request<{ data: OrderDetail } | null>('/orders', {
    method: 'POST',
    body,
    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken },
    signal,
  }, [200, 201])

  // 建單回應可能依商品識別重新排序；以品項識別核對內容。
  const submitted = new Map(draft.items.map(({ productId, quantity }) => [productId, quantity]))
  if (
    !isOrderDetail(result?.data, draft.storeId ?? null, actorId)
    || (draft.recipient !== undefined && (
      result.data.recipient?.name !== draft.recipient.name
      || result.data.recipient?.address !== draft.recipient.address
    ))
    || result.data.createdBy !== actorId
    || result.data.items.length !== submitted.size
  ) throw new Error('建單回應與提交內容不符。')

  // 每個已提交的商品都必須恰好出現一次。
  for (const { productId, quantity } of result.data.items) {
    if (submitted.get(productId) !== quantity) throw new Error('建單回應與提交品項不符。')
    submitted.delete(productId)
  }
  return result.data
}

// 成功取消只接受原訂單已進入取消狀態的回應。
export async function cancelOrder(
  id: number,
  storeId: number | null,
  csrfToken: string,
  signal: AbortSignal,
  actorId?: number,
): Promise<OrderDetail> {
  // 送出一次取消後核對完整詳情及取消終局，不把任意成功回應當成已取消。
  const result = await request<{ data: OrderDetail } | null>(`/orders/${id}/cancel`, {
    method: 'POST',
    headers: { 'X-CSRF-TOKEN': csrfToken },
    signal,
  }, [200])
  if (
    !isOrderDetail(result?.data, storeId, actorId)
    || result.data.id !== id
    || result.data.status !== 'cancelled'
  ) throw new Error('取消回應與所選訂單不符。')
  return result.data
}

// 配送寫入只接受原單的完整 paid 詳情；過時 ship 可以安全收到已送達的現況。
export async function updateShipment(
  id: number,
  storeId: number,
  action: 'ship' | 'deliver',
  csrfToken: string,
  signal: AbortSignal,
): Promise<OrderDetail> {
  // 送出所選配送動作後，逐項核對原單與該動作允許的配送現況。
  const result = await request<{ data: OrderDetail } | null>(`/orders/${id}/shipment/${action}`, {
    method: 'POST',
    headers: { 'X-CSRF-TOKEN': csrfToken },
    signal,
  }, [200])
  if (
    !isOrderDetail(result?.data, storeId)
    || result.data.id !== id
    || result.data.status !== 'paid'
    || !result.data.recipient
    || (action === 'ship'
      ? !['shipped', 'delivered'].includes(result.data.shipment?.status ?? '')
      : result.data.shipment?.status !== 'delivered')
  ) throw new Error('配送回應與所選訂單不符。')
  return result.data
}

// 啟動或手動查詢後，只接受同一門市、同一訂單的付款狀態回應。
async function updatePayment(
  id: number,
  storeId: number,
  action: 'payment' | 'payment/query',
  csrfToken: string,
  signal: AbortSignal,
): Promise<OrderDetail> {
  // 付款啟動與查詢共用相同傳輸入口，回應仍須通過原單與狀態檢查。
  const result = await request<{ data: OrderDetail } | null>(`/orders/${id}/${action}`, {
    method: 'POST',
    headers: { 'X-CSRF-TOKEN': csrfToken },
    signal,
  }, [200])

  if (
    !isOrderDetail(result?.data, storeId)
    || result.data.id !== id
    || !['processing', 'paid', 'failed'].includes(result.data.status)
  ) throw new Error('付款回應與所選訂單不符。')
  return result.data
}

// 付款啟動只由目前使用者明確操作；未知結果交由畫面安全回讀。
export function startPayment(
  id: number,
  storeId: number,
  csrfToken: string,
  signal: AbortSignal,
): Promise<OrderDetail> {
  return updatePayment(id, storeId, 'payment', csrfToken, signal)
}

// 手動查詢與通知共用後端結果套用規則，回應仍需核對原訂單。
export function queryPayment(
  id: number,
  storeId: number,
  csrfToken: string,
  signal: AbortSignal,
): Promise<OrderDetail> {
  return updatePayment(id, storeId, 'payment/query', csrfToken, signal)
}

// 本人付款回應須核對訂單與交易，再允許瀏覽器送出固定 Stage 表單。
export async function requestEcpay(
  id: number,
  actorId: number,
  action: 'checkout' | 'query',
  csrfToken: string,
  signal: AbortSignal,
): Promise<{ data: OrderDetail; checkout: EcpayCheckout | null }> {
  // 只送出本人原單的指定操作；結帳表單仍須在後續逐欄核對。
  const result = await request<{ data: OrderDetail; checkout?: EcpayCheckout | null } | null>(`/orders/${id}/ecpay/${action}`, {
    method: 'POST',
    headers: { 'X-CSRF-TOKEN': csrfToken },
    signal,
  }, [200])
  if (
    !isOrderDetail(result?.data, null, actorId)
    || result.data.id !== id
    || !['processing', 'paid', 'failed'].includes(result.data.status)
  ) throw new Error('綠界付款回應與所選訂單不符。')

  // 查單及終局不得附帶可提交表單；未知或錯誤表單一律交回原單安全回讀。
  const checkout = result.checkout
  if (action === 'query') return { data: result.data, checkout: null }
  if (result.data.status !== 'processing') {
    if (checkout !== null) throw new Error('付款終局不可再次結帳。')
    return { data: result.data, checkout: null }
  }
  if (
    !checkout
    || checkout.provider !== 'ecpay'
    || checkout.environment !== 'stage'
    || checkout.method !== 'POST'
    || checkout.action !== 'https://payment-stage.ecpay.com.tw/Cashier/AioCheckOut/V5'
    || !checkout.fields
    || typeof checkout.fields !== 'object'
    || Array.isArray(checkout.fields)
    // 每個供應商欄位都必須是文字值，避免不完整欄位進入原生表單。
    || !Object.values(checkout.fields).every((field) => typeof field === 'string')
    || checkout.fields.MerchantTradeNo !== result.data.payment?.merchantTradeNo
    || checkout.fields.MerchantID !== '3002607'
    || checkout.fields.TotalAmount !== String(result.data.total)
    || checkout.fields.ChoosePayment !== 'Credit'
    || !/^[A-F0-9]{64}$/.test(checkout.fields.CheckMacValue ?? '')
  ) throw new Error('綠界 Stage 結帳表單不完整。')
  return { data: result.data, checkout }
}

// 總部面板只讀取有限頁數，且完整核對回傳的分頁與付款資料。
export async function getMockPayments(
  page: number,
  signal: AbortSignal,
  perPage = 50,
): Promise<MockPaymentPage> {
  // 先限制分頁輸入，再送出有限範圍查詢。
  if (
    !isPositiveSafeInteger(page)
    || !isPositiveSafeInteger(perPage)
    || perPage > 100
  ) {
    throw new Error('模擬付款分頁參數不正確。')
  }

  const result = await request<MockPaymentPage | null>(
    `/mock-payments?page=${page}&perPage=${perPage}`,
    { signal },
  )
  if (
    !Array.isArray(result?.data)
    || result.meta?.page !== page
    || result.meta.perPage !== perPage
    || result.meta.perPage > 100
    || (
      result.meta.total !== 0
      && !isPositiveSafeInteger(result.meta.total)
    )
    || !result.data.every(isMockPayment)
  ) throw new Error('模擬付款清單回應不完整。')
  return result
}

// 總部只決定待處理付款；終局衝突由後端回報並由畫面回讀。
export async function decideMockPayment(
  paymentId: string,
  status: 'paid' | 'failed',
  csrfToken: string,
  signal: AbortSignal,
): Promise<MockPayment> {
  if (!isUuid(paymentId)) throw new Error('付款識別不正確。')
  // UUID 通過後才送出一次決定，回應須維持原付款識別及明確選擇的結果。
  const result = await request<{ data: MockPayment } | null>(`/mock-payments/${paymentId}/decision`, {
    method: 'POST',
    body: JSON.stringify({ status }),
    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken },
    signal,
  }, [200])
  if (
    !isMockPayment(result?.data)
    || result.data.paymentId !== paymentId
    || result.data.status !== status
  ) {
    throw new Error('模擬付款決定回應不完整。')
  }
  return result.data
}

// 總部只派送已決定付款的既有通知事件，並核對持久化佇列回應。
export async function dispatchMockPayment(
  paymentId: string,
  mode: PaymentDispatchMode,
  csrfToken: string,
  signal: AbortSignal,
): Promise<PaymentDispatch> {
  if (!isUuid(paymentId)) throw new Error('付款識別不正確。')
  // 僅接受契約指定的 202，其他成功狀態不能當作已排入。
  const result = await request<{ data: PaymentDispatch } | null>(`/mock-payments/${paymentId}/dispatch`, {
    method: 'POST',
    body: JSON.stringify({ mode }),
    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken },
    signal,
  }, [202])
  // 事件識別及模式都需對應本次請求，避免把不完整回應報為成功。
  if (
    !isUuid(result?.data?.eventId)
    || result.data.mode !== mode
  ) throw new Error('通知派送回應不完整。')
  return result.data
}
