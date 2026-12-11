import { computed, onBeforeUnmount, ref, shallowRef } from 'vue'
import { ApiError, cancelOrder, getOrder, queryPayment, requestEcpay, startPayment, updateShipment, type EcpayCheckout, type OrderDetail } from './api'
import { shipmentStatusLabels, statusLabels } from './orderPresentation'
import { needsSession, type OrderScope } from './workspace'

type CancelResult = 'cancelled' | 'conflict' | 'unknown' | 'not-found'
export type PaymentAction = 'start' | 'query'
export type ShipmentAction = 'ship' | 'deliver'
type PaymentResult = 'confirmed' | 'conflict' | 'unknown' | 'not-found' | 'unavailable'

// 訂單詳情負責回讀、取消、付款及配送；付款識別保留到實際換單或離開門市。
export function useOrderDetail(scope: OrderScope, focusDetail: (id: number) => Promise<void>, submitCheckout: (checkout: EcpayCheckout) => void) {
  // 詳情、操作與回饋集中在同一工作區，離開頁面不另建付款操作。
  const selectedOrder = ref<number | null>(null)
  const detail = shallowRef<OrderDetail | null>(null)
  const detailError = ref('')
  const cancelling = ref(false)
  const cancelResult = ref<CancelResult | null>(null)
  const paymentAction = ref<PaymentAction | null>(null)
  const paymentResult = ref<PaymentResult | null>(null)
  const shipmentAction = ref<ShipmentAction | null>(null)
  const shipmentResult = ref<'confirmed' | 'conflict' | 'unknown' | null>(null)
  // 僅本次詳情中尚未嘗試原生提交的 checkout，才能提供原表單的手動重試。
  const checkoutRetryAvailable = ref(false)
  let detailRead: AbortController | undefined
  // 付款識別屬於目前帳號、門市及選取的訂單，詳情讀取失敗時仍保留。
  let selectedPaymentId: string | undefined
  let selectedMerchantTradeNo: string | undefined

  // 未知配送結果只由原單讀回確認，不把網路失敗推定為未出貨。
  const shipmentFeedback = computed(() => {
    if (!shipmentResult.value) return ''
    const status = detail.value?.shipment?.status
    if (!status) return '配送操作結果尚未確認。請重新讀取原訂單詳情，再依目前狀態操作。'
    if (shipmentResult.value === 'conflict') return `配送狀態發生衝突，已重新讀取原訂單：${shipmentStatusLabels[status]}。`
    return `${shipmentResult.value === 'confirmed' ? '已確認' : '已回讀原訂單，目前'}配送狀態：${shipmentStatusLabels[status]}。`
  })

  // 讀取及付款操作共同核對原識別，避免同一訂單被換成另一筆交易。
  function acceptPaymentIdentity(order: OrderDetail): void {
    // 先拒絕與已知付款或商店交易不同的回應，再更新本工作區記住的識別。
    if (
      (
        selectedPaymentId
        && order.payment?.id !== selectedPaymentId
      )
      || (
        selectedMerchantTradeNo
        && order.payment?.merchantTradeNo !== selectedMerchantTradeNo
      )
    ) throw new Error('付款識別與先前讀取不符。')
    selectedPaymentId = order.payment?.id
    selectedMerchantTradeNo = order.payment?.merchantTradeNo
  }

  // 用回讀狀態說明原訂單的下一步，讀取失敗時維持結果待確認。
  const cancelFeedback = computed(() => {
    // 先區分明確結果與未知結果，再由回讀詳情提供後續操作提示。
    if (cancelResult.value === 'cancelled') return '已取消訂單。'
    if (cancelResult.value === 'conflict') return '訂單狀態已變更，請查看最新詳情。'
    if (cancelResult.value === 'not-found') return '找不到這筆訂單。'
    if (cancelResult.value !== 'unknown') return ''
    if (detail.value?.status === 'cancelled') return '已確認訂單取消。'
    if (detail.value?.status === 'awaiting_payment') {
      return '取消結果尚未確認。訂單目前仍為待付款，可以再次取消這筆訂單。'
    }
    return detail.value ? '已讀取訂單狀態，目前無法取消。' : '取消結果尚未確認，請確認這筆訂單的詳情。'
  })

  // 依安全回讀狀態提供下一步；處理中的付款仍可由背景補辦或手動查詢。
  const paymentFeedback = computed(() => {
    // 不同結果使用各自的回讀可信度；成功但缺少目前詳情時不顯示過期成功文字。
    if (paymentResult.value === 'unavailable') {
      const readback = detail.value ? '已重新讀取原訂單。' : '原訂單詳情尚未確認，請重新讀取。'
      return `綠界 Stage 暫時無法使用或尚未啟用，請依 README 設定測試環境後再手動操作。${readback}未自動提交付款。`
    }
    if (paymentResult.value === 'confirmed') {
      if (detail.value?.status === 'paid') return '已確認付款成功。'
      if (detail.value?.status === 'failed') return '已確認付款失敗，保留庫存已釋放。'
      // 讀取中或失敗時沒有可信的詳情，以讀取狀態與重試控制引導使用者。
      if (detail.value?.status === 'processing') return '已確認付款仍在處理中，庫存持續保留。'
      return ''
    }
    if (paymentResult.value === 'conflict') {
      return detail.value
        ? '付款狀態已變更，已重新讀取這筆訂單。'
        : '付款狀態發生衝突，詳情尚未確認，請重新讀取訂單。'
    }
    if (paymentResult.value === 'not-found') return '找不到這筆訂單，請重新讀取訂單清單。'
    if (paymentResult.value !== 'unknown') return ''
    if (detail.value?.status === 'awaiting_payment') {
      return '付款操作結果尚未確認。訂單仍待付款。請確認訂單後再手動發起。'
    }
    if (detail.value?.status === 'processing') {
      return '付款操作結果尚未確認。同一筆付款仍在處理中。可查看待處理原因或手動查詢付款結果。'
    }
    if (detail.value?.status === 'paid' || detail.value?.status === 'failed') {
      return `已回讀目前訂單狀態：${statusLabels[detail.value.status]}。可手動查詢最新付款結果。`
    }
    return '付款結果尚未確認。請重新讀取訂單詳情，再依目前狀態操作。'
  })

  // 詳情獨立取消過期讀取，並保留已知付款識別以核對同一筆交易。
  async function readDetail(id: number, recheckUnknown = false): Promise<void> {
    // 結束舊讀取，只有真正換單才清除已知付款識別。
    detailRead?.abort()
    const controller = new AbortController()
    detailRead = controller
    if (selectedOrder.value !== id) {
      selectedPaymentId = undefined
      selectedMerchantTradeNo = undefined
      checkoutRetryAvailable.value = false
    }
    selectedOrder.value = id
    detail.value = null
    detailError.value = ''

    try {
      // 切換訂單、門市或帳號會中止舊讀取，只接受仍屬於目前詳情的結果。
      const order = await getOrder(id, scope.storeId, controller.signal, scope.actorId)
      if (controller.signal.aborted) return
      acceptPaymentIdentity(order)
      detail.value = order

      // 再次讀到未知操作的訂單時，同步更新可能已結算或釋放的庫存。
      if (
        recheckUnknown
        && (
          paymentResult.value === 'unknown'
          || cancelResult.value === 'unknown'
        )
      ) {
        scope.stockChanged()
      }
    } catch (error) {
      if (controller.signal.aborted) return
      if (needsSession(error)) {
        checkoutRetryAvailable.value = false
        scope.sessionExpired()
      }
      else if (
        error instanceof ApiError
        && error.status === 404
        && error.code === 'NOT_FOUND'
      ) {
        detailError.value = '找不到這筆訂單。'
      } else {
        detailError.value = '無法讀取訂單詳情，請重試。'
      }
    }
  }

  // 重新進頁保留同單的待確認回饋，但不把先前頁面的未提交旗標當作重開證據。
  function viewOrder(id: number): void {
    // 只在可導覽時重開詳情，換單就清掉上一單的操作回饋。
    if (scope.writeBusy()) return
    checkoutRetryAvailable.value = false
    const sameOrder = selectedOrder.value === id
    if (!sameOrder) {
      cancelResult.value = null
      paymentResult.value = null
      shipmentResult.value = null
    }
    void readDetail(id, sameOrder)
  }

  // 離頁中止 GET 並移除當頁的表單重試資格，原付款識別仍保留供查詢核對。
  function leaveDetail(): void {
    detailRead?.abort()
    checkoutRetryAvailable.value = false
  }

  // 建單或重送已確認時直接採用回應；同一張訂單仍須核對已知付款。
  function acceptCreated(order: OrderDetail): void {
    // 驗證在清除待確認本文之前完成，免得異常回應遺失可重送的原內容。
    if (
      selectedOrder.value === order.id
      && (
        (
          selectedPaymentId
          && order.payment?.id !== selectedPaymentId
        )
        || (
          selectedMerchantTradeNo
          && order.payment?.merchantTradeNo !== selectedMerchantTradeNo
        )
      )
    ) throw new Error('建單重送回應與已知付款識別不符。')

    // 停止早先的唯讀請求，避免蓋掉剛確認的訂單。
    leaveDetail()
    selectedOrder.value = order.id
    selectedPaymentId = order.payment?.id
    selectedMerchantTradeNo = order.payment?.merchantTradeNo
    detail.value = order
    detailError.value = ''
    cancelResult.value = null
    paymentResult.value = null
    shipmentResult.value = null
  }

  // 總部明確點擊才送出一次配送操作；未知或衝突先回讀原單，禁止自動重送。
  async function requestShipment(action: ShipmentAction): Promise<void> {
    // 狀態與總部角色只作畫面守門；實際配送授權及狀態仍由後端判定。
    const order = detail.value
    if (
      scope.writeBusy()
      || scope.role !== 'headquarters'
      || scope.storeId === null
      || order?.status !== 'paid'
      || !order.recipient
      || order.shipment?.status !== (action === 'ship' ? 'pending' : 'shipped')
    ) return
    shipmentAction.value = action
    // 以本次動作維持畫面互斥，直到成功或必要安全回讀結束。
    shipmentResult.value = null

    try {
      try {
        // 回應需仍屬於本工作區及原單，付款識別也不可被配送回應替換。
        const updated = await updateShipment(order.id, scope.storeId, action, scope.csrfToken(), scope.signal)
        if (scope.signal.aborted || selectedOrder.value !== order.id) return
        acceptPaymentIdentity(updated)
        detail.value = updated
        detailError.value = ''
        shipmentResult.value = 'confirmed'
      } catch (error) {
        // 會話失效交由上層重新登入；不保存任何待自動補送的配送指令。
        if (scope.signal.aborted || selectedOrder.value !== order.id) return
        if (needsSession(error)) {
          scope.sessionExpired()
          return
        }
        shipmentResult.value = (
          error instanceof ApiError
          && error.status === 409
          && error.code === 'ORDER_STATE_CONFLICT'
        ) ? 'conflict' : 'unknown'
        await readDetail(order.id)
      }

      // 必要讀回期間持續鎖住導覽與寫入，失敗時 detail 保持空值供手動唯讀重試。
      if (scope.signal.aborted || selectedOrder.value !== order.id) return
      void focusDetail(order.id)
    } finally {
      // 結束這次動作後解除配送互斥，不保存任何自動重送指令。
      shipmentAction.value = null
    }
  }

  // 只有目前詳情仍為待付款才送出取消，並回讀同一筆訂單確認目前狀態。
  async function requestCancel(): Promise<void> {
    // 只接受目前選取且符合狀態契約的訂單。
    const order = detail.value
    if (scope.writeBusy() || order?.status !== 'awaiting_payment') return
    // 先清除前次取消回饋並鎖住目前操作，避免取消與付款交錯送出。
    cancelling.value = true
    cancelResult.value = null

    try {
      try {
        // 驗證取消成功與所選單號一致後，仍取得最新詳情及庫存。
        await cancelOrder(order.id, scope.storeId, scope.csrfToken(), scope.signal, scope.actorId)
        if (scope.signal.aborted) return
        cancelResult.value = 'cancelled'
      } catch (error) {
        // 會話重新確認或離開門市時，由新畫面重新取得授權資料。
        if (scope.signal.aborted) return
        if (needsSession(error)) {
          scope.sessionExpired()
          return
        }
        // 狀態衝突可能已觸發到期釋放；其他無法驗證的回應維持待確認。
        if (
          error instanceof ApiError
          && error.status === 409
          && error.code === 'ORDER_STATE_CONFLICT'
        ) {
          cancelResult.value = 'conflict'
        } else if (
          error instanceof ApiError
          && error.status === 404
          && error.code === 'NOT_FOUND'
        ) {
          cancelResult.value = 'not-found'
        } else {
          cancelResult.value = 'unknown'
        }
      }

      // 成功、狀態衝突或不明回應都用回讀更新現有清單與庫存。
      scope.stockChanged()
      void focusDetail(order.id)
      await readDetail(order.id)
    } finally {
      // 必要詳情回讀完成才解除取消等待，不讓導覽提前替換工作區。
      cancelling.value = false
    }
  }

  // 僅由明確操作發起或查詢付款；任何不明回應都回讀原訂單而不重送。
  async function requestPayment(action: PaymentAction): Promise<void> {
    // 只接受目前選取且符合狀態契約的訂單。
    const order = detail.value
    if (scope.writeBusy() || !order) return
    // 顧客與門市付款使用不同入口，先以原單建立人及收件資料核對適用方向。
    const customer = (
      scope.storeId === null
      && order.createdBy === scope.actorId
      && !!order.recipient
    )
    if (
      !customer
      && (
        order.recipient
        || scope.storeId === null
      )
    ) return
    if (
      action === 'start'
      && order.status !== 'awaiting_payment'
      && !(
        customer
        && order.status === 'processing'
        && checkoutRetryAvailable.value
      )
    ) return
    if (action === 'query' && !['processing', 'paid', 'failed'].includes(order.status)) return

    // 清掉前次付款回饋並記住這次動作，讓必要回讀期間仍維持互斥。
    paymentAction.value = action
    paymentResult.value = null
    // 查詢不構成未提交證據；只有本機明確發起、尚未原生提交的這次 checkout 可重試。
    checkoutRetryAvailable.value = customer && action === 'start'
    try {
      try {
        // 每個付款操作只送出一次；正常回應須通過 API 層的訂單及付款驗證。
        const ecpay = customer
          ? await requestEcpay(order.id, scope.actorId, action === 'start' ? 'checkout' : 'query', scope.csrfToken(), scope.signal)
          : null
        const updated = ecpay?.data ?? (action === 'start'
          ? await startPayment(order.id, scope.storeId!, scope.csrfToken(), scope.signal)
          : await queryPayment(order.id, scope.storeId!, scope.csrfToken(), scope.signal))
        if (scope.signal.aborted) return
        if (selectedOrder.value === order.id) {
          acceptPaymentIdentity(updated)
          detail.value = updated
          detailError.value = ''
          paymentResult.value = 'confirmed'
          // 只有這次明確點擊所取得且通過驗證的表單可離站；回讀絕不提交。
          if (ecpay) {
            checkoutRetryAvailable.value = false
            if (ecpay.checkout) submitCheckout(ecpay.checkout)
          }
        }
      } catch (error) {
        // 舊會話不再擁有畫面；其餘拒絕或不明結果都先安全回讀。
        if (scope.signal.aborted) return
        if (needsSession(error)) {
          checkoutRetryAvailable.value = false
          scope.sessionExpired()
          return
        }
        if (
          customer
          && error instanceof ApiError
          && error.status === 503
        ) {
          paymentResult.value = 'unavailable'
        } else if (
          error instanceof ApiError
          && error.status === 404
          && error.code === 'NOT_FOUND'
        ) {
          paymentResult.value = 'not-found'
        } else if (
          error instanceof ApiError
          && error.status === 409
          && error.code === 'ORDER_STATE_CONFLICT'
        ) {
          paymentResult.value = 'conflict'
        } else {
          paymentResult.value = 'unknown'
        }
      }

      // 先等不明回應的詳情回讀，再刷新清單與庫存，避免讀到較早的狀態。
      if (selectedOrder.value === order.id && paymentResult.value !== 'confirmed') {
        await readDetail(order.id)
      }
      // 未知結果先讀回原單，讀取結束後才更新清單及庫存。
      if (scope.signal.aborted) return
      scope.stockChanged()
      if (selectedOrder.value === order.id) void focusDetail(order.id)
    } finally {
      // 所有出口都結束這次付款等待，未知結果仍由原單詳情及回饋保留。
      paymentAction.value = null
    }
  }

  // 詳情擁有者卸載時取消唯讀請求，與共用工作區的寫入生命週期分開。
  onBeforeUnmount(leaveDetail)

  return {
    selectedOrder, detail, detailError, paymentAction, shipmentAction, cancelling, cancelFeedback, paymentFeedback, shipmentFeedback, checkoutRetryAvailable,
    viewOrder, leaveDetail, acceptCreated, readDetail, requestCancel, requestPayment, requestShipment,
  }
}
