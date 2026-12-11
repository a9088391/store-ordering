import { ref, shallowRef, watch, type Ref } from 'vue'
import { getProducts, type ProductPage } from './api'
import { needsSession } from './workspace'

// 商品目錄只屬於目前客戶工作區；離開或換頁時取消舊查詢。
export function useProducts(sessionExpired: () => void, active: Ref<boolean>) {
  // 商品結果及分頁各屬目前顧客工作區，重試版本只用來觸發 GET。
  const data = shallowRef<ProductPage | null>(null)
  const failed = ref(false)
  const page = ref(1)
  const lastPage = ref(1)
  const attempt = ref(0)

  // 僅由仍顯示的商品頁接收結果，保留其他頁已加入的草稿。
  watch([active, page, attempt], async ([enabled, currentPage], _previous, onCleanup) => {
    // 只在商品頁可見時清掉舊結果並建立本次查詢生命週期。
    if (!enabled) return
    data.value = null
    failed.value = false
    const controller = new AbortController()
    // watch 換頁、停用或卸載時中止查詢，避免晚到結果回填。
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
      // 通過頁碼校正後才顯示完整結果，不影響其他頁保存的草稿。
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
