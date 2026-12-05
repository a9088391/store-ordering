import { ref, shallowRef, watch, type Ref } from 'vue'
import { getProducts, type ProductPage } from './api'
import { needsSession } from './workspace'

// 商品目錄只屬於目前客戶工作區；離開或換頁時取消舊查詢。
export function useProducts(sessionExpired: () => void, active: Ref<boolean>) {
  const data = shallowRef<ProductPage | null>(null)
  const failed = ref(false)
  const page = ref(1)
  const lastPage = ref(1)
  const attempt = ref(0)

  // 僅由仍顯示的商品頁接收結果，保留其他頁已加入的草稿。
  watch([active, page, attempt], async ([enabled, currentPage], _previous, onCleanup) => {
    if (!enabled) return
    data.value = null
    failed.value = false
    const controller = new AbortController()
    onCleanup(() => controller.abort())

    try {
      // 依目前回應校正頁數，避免刪減後的空頁遮蔽可選商品。
      const result = await getProducts(currentPage, controller.signal)
      if (controller.signal.aborted) return
      lastPage.value = Math.max(1, Math.ceil(result.meta.total / result.meta.perPage))
      if (currentPage > lastPage.value) {
        page.value = lastPage.value
        return
      }
      data.value = result
    } catch (error) {
      // 舊帳號或頁面的失敗不得影響新工作區。
      if (controller.signal.aborted) return
      if (needsSession(error)) sessionExpired()
      else failed.value = true
    }
  }, { immediate: true })

  // 手動重讀商品不會重送任何訂單。
  function refresh(): void {
    attempt.value++
  }

  return { data, failed, page, lastPage, refresh }
}
