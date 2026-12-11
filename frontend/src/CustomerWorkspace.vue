<script setup lang="ts">
import { ref, useTemplateRef, watch } from 'vue'
import OrderWorkspace from './OrderWorkspace.vue'
import type { WorkspacePage } from './workspace'

const props = defineProps<{ actorId: number; draftScope: string; csrfToken: string; feedback: string }>()
const emit = defineEmits<{ logout: []; sessionExpired: [] }>()
const page = ref<WorkspacePage>('create')
const busy = ref(false)
const main = useTemplateRef<HTMLElement>('main')
// 只接受單一正安全整數作為查單 context；所有權仍由本人 API 回應驗證。
const returnOrders = new URLSearchParams(window.location.search).getAll('order')
const returnValue = returnOrders[0] ?? ''
const initialOrderId = (
  returnOrders.length === 1
  && /^[1-9]\d*$/.test(returnValue)
  && Number.isSafeInteger(Number(returnValue))
) ? Number(returnValue) : undefined
const invalidReturn = returnOrders.length > 0 && initialOrderId === undefined

// 客戶只切換自己的購物及查單頁，寫入和必要回讀期間維持原操作。
function navigate(next: 'create' | 'list'): void {
  if (!busy.value) page.value = next
}

// 導覽後將鍵盤焦點移到新頁標題，沿用訂單頁的閱讀順序。
watch(page, (current) => {
  // 依目前頁面挑選標題，再移動焦點以延續鍵盤閱讀順序。
  const heading = current === 'create' ? 'create-order-heading'
    : current === 'detail' ? 'order-detail-heading' : 'order-list-heading'
  main.value?.querySelector<HTMLElement>(`#${heading}`)?.focus()
}, { flush: 'post' })

// 未完成的訂單操作不能由登出卸載；會話失效仍由 App 重新確認。
function requestLogout(): void {
  if (!busy.value) emit('logout')
}
</script>

<template>
  <div class="frame">
    <aside class="sidebar">
      <span class="brand">顧客訂購</span>
      <nav aria-label="工作區">
        <button type="button" :aria-current="page === 'create' ? 'page' : undefined" :disabled="busy" @click="navigate('create')">選購商品</button>
        <button type="button" :aria-current="page !== 'create' ? 'page' : undefined" :disabled="busy" @click="navigate('list')">我的訂單</button>
      </nav>
    </aside>
    <div class="work">
      <header class="bar">
        <span>顧客工作區</span>
        <button class="row-link logout" type="button" :disabled="busy" @click="requestLogout">登出</button>
      </header>
      <main ref="main" class="workspace-main">
        <p class="notice">綠界 ECPay 測試金流 · 模擬物流</p>
        <p v-if="invalidReturn" role="alert">找不到這筆訂單。</p>
        <p v-if="feedback" class="notice" role="status">{{ feedback }}</p>
        <OrderWorkspace
          role="customer"
          v-model:page="page"
          :actor-id="props.actorId"
          :draft-scope="props.draftScope"
          :csrf-token="props.csrfToken"
          :initial-order-id="initialOrderId"
          @busy="busy = $event"
          @session-expired="emit('sessionExpired')"
        />
      </main>
    </div>
  </div>
</template>
