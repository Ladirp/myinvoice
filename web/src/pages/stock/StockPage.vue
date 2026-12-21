<script setup lang="ts">
import { ref, reactive, computed, onMounted, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter, RouterLink } from 'vue-router'
import Modal from '@/components/ui/Modal.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { stockApi, type StockItem, type StockItemPayload } from '@/api/stock'
import { clientsApi, type Client } from '@/api/clients'
import { apiErrorMessage } from '@/api/errors'
import { formatMoney, formatDate } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'

const { t } = useI18n()
const toast = useToast()
const auth = useAuthStore()
const route = useRoute()
const router = useRouter()

const items = ref<StockItem[]>([])
const loading = ref(false)
const q = ref('')
const onlyAvailable = ref(route.query.all !== '1')
let searchTimer: ReturnType<typeof setTimeout> | undefined

function today(): string {
  const d = new Date()
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

function fmtQty(n: number): string {
  return n.toLocaleString('cs-CZ', { maximumFractionDigits: 3 })
}

async function load() {
  loading.value = true
  try {
    items.value = await stockApi.list({ q: q.value.trim() || undefined, only_available: onlyAvailable.value })
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    loading.value = false
  }
}
onMounted(async () => {
  await load()
  if (route.query.new === '1' && auth.canWrite) {
    const query = { ...route.query }; delete query.new
    await router.replace({ query })
    newItem()
  }
})
watch(q, () => {
  if (searchTimer) clearTimeout(searchTimer)
  searchTimer = setTimeout(load, 300)
})
watch(onlyAvailable, load)

const hasFilter = computed(() => q.value.trim() !== '' || onlyAvailable.value)

function remainingClass(it: StockItem): string {
  if (it.remaining_quantity <= 0) return 'bg-neutral-100 text-neutral-500'
  if (it.remaining_quantity < it.quantity * 0.25) return 'bg-warning-50 text-warning-700'
  return 'bg-success-50 text-success-700'
}

// ── Karta dílu (nový / úprava) ──
const formOpen = ref(false)
const saving = ref(false)
const draft = reactive<StockItemPayload & { id: number }>({
  id: 0, code: '', name: '', unit: 'ks', quantity: 1, unit_price_without_vat: null,
  currency_code: null, received_on: today(), note: '',
})

function newItem() {
  Object.assign(draft, {
    id: 0, code: '', name: '', unit: 'ks', quantity: 1, unit_price_without_vat: null,
    currency_code: null, received_on: today(), note: '',
  })
  formOpen.value = true
}

function editItem(it: StockItem) {
  Object.assign(draft, {
    id: it.id, code: it.code ?? '', name: it.name, unit: it.unit, quantity: it.quantity,
    unit_price_without_vat: it.unit_price_without_vat, currency_code: it.currency_code,
    received_on: it.received_on, note: it.note ?? '',
  })
  formOpen.value = true
}

async function saveItem() {
  saving.value = true
  try {
    const payload: StockItemPayload = {
      code: draft.code || null, name: draft.name.trim(), unit: draft.unit.trim() || 'ks',
      quantity: Number(draft.quantity),
      unit_price_without_vat: draft.unit_price_without_vat === null || (draft.unit_price_without_vat as unknown) === ''
        ? null : Number(draft.unit_price_without_vat),
      currency_code: draft.currency_code || null,
      received_on: draft.received_on, note: draft.note || null,
    }
    if (draft.id) await stockApi.update(draft.id, payload)
    else await stockApi.create(payload)
    formOpen.value = false
    toast.success(t('common.saved'))
    await load()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    saving.value = false
  }
}

async function removeItem(it: StockItem) {
  if (it.used_quantity > 0) { toast.error(t('stock.delete_blocked')); return }
  if (!confirm(t('stock.confirm_delete', { name: it.name }))) return
  try {
    await stockApi.remove(it.id)
    toast.success(t('common.deleted'))
    await load()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

// ── Použití dílu ──
const useOpen = ref(false)
const useItem = ref<StockItem | null>(null)
const useForm = reactive({ quantity: 1, issued_on: today(), client_id: null as number | null, note: '' })
const clientOptions = ref<{ value: number; label: string; secondary?: string }[]>([])
const clientsLoading = ref(false)

function openUse(it: StockItem) {
  useItem.value = it
  Object.assign(useForm, {
    quantity: Math.min(1, it.remaining_quantity) || it.remaining_quantity,
    issued_on: today(), client_id: null, note: '',
  })
  useOpen.value = true
  onClientSearch('')
}

async function onClientSearch(value: string) {
  clientsLoading.value = true
  try {
    const result = await clientsApi.list({ q: value || undefined, role: 'customers', per_page: 50 })
    clientOptions.value = result.data.map((c: Client) => ({ value: c.id, label: c.company_name, secondary: c.ic ?? undefined }))
  } catch {
    clientOptions.value = []
  } finally {
    clientsLoading.value = false
  }
}

async function saveUse() {
  if (!useItem.value) return
  saving.value = true
  try {
    await stockApi.addIssue(useItem.value.id, {
      quantity: Number(useForm.quantity), issued_on: useForm.issued_on,
      client_id: useForm.client_id, note: useForm.note || null,
    })
    useOpen.value = false
    toast.success(t('stock.issue_saved'))
    await load()
    if (historyItem.value?.id === useItem.value.id) await openHistory(useItem.value)
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    saving.value = false
  }
}

// ── Historie dílu ──
const historyItem = ref<StockItem | null>(null)
const historyLoading = ref(false)

async function openHistory(it: StockItem) {
  historyLoading.value = true
  historyItem.value = it
  try {
    historyItem.value = await stockApi.get(it.id)
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    historyLoading.value = false
  }
}

async function undoIssue(issueId: number) {
  if (!historyItem.value || !confirm(t('stock.confirm_undo_issue'))) return
  try {
    historyItem.value = await stockApi.removeIssue(historyItem.value.id, issueId)
    await load()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  }
}

// ── Export ──
const exporting = ref(false)
async function exportCsv() {
  exporting.value = true
  try {
    const r = await stockApi.exportCsv({ q: q.value.trim() || undefined, only_available: onlyAvailable.value })
    const cd = (r.headers['content-disposition'] as string) || ''
    const m = /filename="?([^"]+)"?/.exec(cd)
    const url = URL.createObjectURL(r.data as Blob)
    const a = document.createElement('a')
    a.href = url
    a.download = m ? m[1] : 'zasoba-dilu.csv'
    a.click()
    URL.revokeObjectURL(url)
  } catch {
    toast.error(t('stock.export_failed'))
  } finally {
    exporting.value = false
  }
}
</script>

<template>
  <div>
    <div class="mb-4 flex flex-col md:flex-row md:items-end md:justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold">{{ t('stock.title') }}</h1>
        <p class="text-sm text-neutral-500 mt-0.5">{{ t('stock.subtitle') }}</p>
      </div>
      <div class="flex gap-2">
        <button @click="exportCsv" :disabled="exporting"
          class="cursor-pointer h-9 px-3 text-sm border border-neutral-300 text-neutral-700 hover:bg-neutral-50 rounded-md inline-flex items-center gap-1.5 disabled:opacity-50">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
          {{ t('stock.export_csv') }}
        </button>
        <button v-if="auth.canWrite" @click="newItem"
          class="cursor-pointer h-9 px-3 bg-primary-600 hover:bg-primary-700 text-white text-sm font-medium rounded-md inline-flex items-center gap-1.5">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 6v12m6-6H6"/></svg>
          {{ t('stock.new_item') }}
        </button>
      </div>
    </div>

    <div class="flex flex-col sm:flex-row sm:items-center gap-3 mb-3">
      <input v-model="q" type="search" :placeholder="t('stock.search_placeholder')"
        class="h-9 px-3 border border-neutral-300 rounded-md text-sm w-full sm:max-w-sm bg-surface" />
      <label class="flex items-center gap-2 text-sm text-neutral-600">
        <input v-model="onlyAvailable" type="checkbox" class="rounded border-neutral-300 text-primary-600" />
        {{ t('stock.only_available') }}
      </label>
    </div>

    <div v-if="loading && items.length === 0" class="text-center text-neutral-500 py-12 text-sm">{{ t('common.loading') }}</div>
    <div v-else-if="items.length === 0" class="text-center text-neutral-500 py-12 text-sm">
      {{ hasFilter ? t('stock.empty_filtered') : t('stock.empty') }}
    </div>

    <template v-else>
      <!-- Desktop -->
      <div class="hidden md:block bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
        <table class="w-full text-sm">
          <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
            <tr>
              <th class="px-3 py-2 text-left font-medium">{{ t('stock.col_part') }}</th>
              <th class="px-3 py-2 text-left font-medium">{{ t('stock.col_source') }}</th>
              <th class="px-3 py-2 text-right font-medium">{{ t('stock.col_bought') }}</th>
              <th class="px-3 py-2 text-right font-medium">{{ t('stock.col_used') }}</th>
              <th class="px-3 py-2 text-right font-medium">{{ t('stock.col_remaining') }}</th>
              <th class="px-3 py-2 text-right font-medium">{{ t('stock.col_unit_price') }}</th>
              <th class="px-3 py-2 w-48"></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <tr v-for="it in items" :key="it.id" class="hover:bg-neutral-50">
              <td class="px-3 py-2">
                <div class="font-medium text-neutral-900">{{ it.name }}</div>
                <div v-if="it.code || it.note" class="text-xs text-neutral-500">
                  <span v-if="it.code" class="font-mono">{{ it.code }}</span>
                  <span v-if="it.code && it.note"> · </span>
                  <span v-if="it.note">{{ it.note }}</span>
                </div>
              </td>
              <td class="px-3 py-2 text-xs">
                <div>{{ formatDate(it.received_on) }}</div>
                <RouterLink v-if="it.purchase_invoice_id" :to="`/purchase-invoices/${it.purchase_invoice_id}`" class="text-primary-600 hover:underline">
                  {{ t('stock.from_invoice', { number: it.purchase_invoice_number ?? it.purchase_invoice_varsymbol ?? it.purchase_invoice_id }) }}
                </RouterLink>
                <span v-else class="text-neutral-500">{{ t('stock.manual_source') }}</span>
                <div v-if="it.vendor_name" class="text-neutral-500 truncate max-w-[14rem]">{{ it.vendor_name }}</div>
              </td>
              <td class="px-3 py-2 text-right font-mono whitespace-nowrap">{{ fmtQty(it.quantity) }} {{ it.unit }}</td>
              <td class="px-3 py-2 text-right font-mono whitespace-nowrap">{{ fmtQty(it.used_quantity) }}</td>
              <td class="px-3 py-2 text-right whitespace-nowrap">
                <span class="inline-block px-2 py-0.5 rounded text-xs font-medium font-mono" :class="remainingClass(it)">
                  {{ it.remaining_quantity > 0 ? `${fmtQty(it.remaining_quantity)} ${it.unit}` : t('stock.used_up') }}
                </span>
              </td>
              <td class="px-3 py-2 text-right font-mono whitespace-nowrap">
                {{ it.unit_price_without_vat !== null ? formatMoney(it.unit_price_without_vat, it.currency_code ?? 'CZK') : '—' }}
              </td>
              <td class="px-3 py-2 text-right text-xs whitespace-nowrap">
                <button v-if="auth.canWrite && it.remaining_quantity > 0" @click="openUse(it)"
                  class="cursor-pointer px-2 h-7 bg-primary-600 hover:bg-primary-700 text-white rounded-md mr-2">{{ t('stock.use') }}</button>
                <button @click="openHistory(it)" class="cursor-pointer text-primary-600 hover:text-primary-700 mr-3">{{ t('stock.history') }}</button>
                <template v-if="auth.canWrite">
                  <button @click="editItem(it)" class="cursor-pointer text-primary-600 hover:text-primary-700 mr-3">{{ t('common.edit') }}</button>
                  <button @click="removeItem(it)" :disabled="it.used_quantity > 0" :title="it.used_quantity > 0 ? t('stock.delete_blocked') : ''"
                    class="cursor-pointer text-danger-500 hover:text-danger-600 disabled:opacity-40 disabled:cursor-not-allowed">{{ t('common.delete') }}</button>
                </template>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- Mobile karty -->
      <div class="md:hidden bg-surface border border-neutral-200 rounded-lg shadow-sm divide-y divide-neutral-100 overflow-hidden">
        <div v-for="it in items" :key="`m-${it.id}`" class="px-4 py-3">
          <div class="flex items-baseline justify-between gap-2">
            <div class="font-medium text-neutral-900 truncate">{{ it.name }}</div>
            <span class="shrink-0 px-2 py-0.5 rounded text-xs font-medium font-mono" :class="remainingClass(it)">
              {{ it.remaining_quantity > 0 ? `${fmtQty(it.remaining_quantity)} ${it.unit}` : t('stock.used_up') }}
            </span>
          </div>
          <div class="text-xs text-neutral-500 mt-0.5">
            {{ formatDate(it.received_on) }} ·
            <RouterLink v-if="it.purchase_invoice_id" :to="`/purchase-invoices/${it.purchase_invoice_id}`" class="text-primary-600">
              {{ t('stock.from_invoice', { number: it.purchase_invoice_number ?? it.purchase_invoice_id }) }}
            </RouterLink>
            <span v-else>{{ t('stock.manual_source') }}</span>
          </div>
          <div class="text-xs text-neutral-500 mt-0.5">
            {{ t('stock.col_bought') }}: {{ fmtQty(it.quantity) }} · {{ t('stock.col_used') }}: {{ fmtQty(it.used_quantity) }}
          </div>
          <div class="flex gap-4 mt-2 text-xs items-center">
            <button v-if="auth.canWrite && it.remaining_quantity > 0" @click="openUse(it)"
              class="cursor-pointer px-3 h-8 bg-primary-600 hover:bg-primary-700 text-white rounded-md">{{ t('stock.use') }}</button>
            <button @click="openHistory(it)" class="cursor-pointer text-primary-600">{{ t('stock.history') }}</button>
            <button v-if="auth.canWrite" @click="editItem(it)" class="cursor-pointer text-primary-600 ml-auto">{{ t('common.edit') }}</button>
          </div>
        </div>
      </div>
    </template>

    <!-- Karta dílu -->
    <Modal v-if="formOpen" :title="draft.id ? t('stock.edit_item') : t('stock.new_item')" width-class="max-w-lg" @close="formOpen = false">
      <form id="stock-item-form" @submit.prevent="saveItem" class="grid grid-cols-2 gap-3">
        <div class="col-span-2">
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.name') }} *</label>
          <input v-model="draft.name" type="text" maxlength="255" required class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
        </div>
        <div>
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.code') }}</label>
          <input v-model="draft.code" type="text" maxlength="50" class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono" />
        </div>
        <div>
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.received_on') }}</label>
          <input v-model="draft.received_on" type="date" required class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
        </div>
        <div>
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.quantity') }} *</label>
          <input v-model.number="draft.quantity" type="number" min="0.001" step="any" required class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono" />
        </div>
        <div>
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.unit') }}</label>
          <input v-model="draft.unit" type="text" maxlength="20" class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
        </div>
        <div class="col-span-2">
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.unit_price') }}</label>
          <input v-model.number="draft.unit_price_without_vat" type="number" step="0.01" class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono" />
        </div>
        <div class="col-span-2">
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.note') }}</label>
          <textarea v-model="draft.note" rows="2" maxlength="500" class="w-full px-3 py-2 border border-neutral-300 rounded-md text-sm"></textarea>
        </div>
      </form>
      <template #footer>
        <button type="button" @click="formOpen = false" class="cursor-pointer h-9 px-4 text-sm border border-neutral-300 rounded-md hover:bg-neutral-50">{{ t('common.cancel') }}</button>
        <button type="submit" form="stock-item-form" :disabled="saving" class="cursor-pointer h-9 px-4 text-sm bg-primary-600 hover:bg-primary-700 text-white rounded-md disabled:opacity-50">{{ t('common.save') }}</button>
      </template>
    </Modal>

    <!-- Použití dílu -->
    <Modal v-if="useOpen && useItem" :title="t('stock.use_title', { name: useItem.name })" width-class="max-w-lg" @close="useOpen = false">
      <form id="stock-use-form" @submit.prevent="saveUse" class="space-y-3">
        <p class="text-sm text-neutral-600">{{ t('stock.use_remaining', { qty: fmtQty(useItem.remaining_quantity), unit: useItem.unit }) }}</p>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.use_quantity') }} *</label>
            <input v-model.number="useForm.quantity" type="number" min="0.001" :max="useItem.remaining_quantity" step="any" required
              class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm font-mono" />
          </div>
          <div>
            <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.issued_on') }}</label>
            <input v-model="useForm.issued_on" type="date" required class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
          </div>
        </div>
        <div>
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.customer') }}</label>
          <SearchableSelect v-model="useForm.client_id" :options="clientOptions" :placeholder="t('stock.customer_placeholder')"
            :loading="clientsLoading" remote @search="onClientSearch" />
        </div>
        <div>
          <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.note') }}</label>
          <input v-model="useForm.note" type="text" maxlength="500" :placeholder="t('stock.use_note_placeholder')"
            class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm" />
        </div>
      </form>
      <template #footer>
        <button type="button" @click="useOpen = false" class="cursor-pointer h-9 px-4 text-sm border border-neutral-300 rounded-md hover:bg-neutral-50">{{ t('common.cancel') }}</button>
        <button type="submit" form="stock-use-form" :disabled="saving" class="cursor-pointer h-9 px-4 text-sm bg-primary-600 hover:bg-primary-700 text-white rounded-md disabled:opacity-50">{{ t('stock.use') }}</button>
      </template>
    </Modal>

    <!-- Historie dílu -->
    <Modal v-if="historyItem" :title="t('stock.history_title', { name: historyItem.name })" width-class="max-w-2xl" @close="historyItem = null">
      <div v-if="historyLoading" class="text-center text-neutral-500 py-6 text-sm">{{ t('common.loading') }}</div>
      <div v-else class="space-y-3 text-sm">
        <div class="flex justify-between gap-3 p-3 bg-neutral-50 rounded-md">
          <div>
            <div class="font-medium">{{ t('stock.history_bought') }} · {{ formatDate(historyItem.received_on) }}</div>
            <div class="text-xs text-neutral-500">
              <RouterLink v-if="historyItem.purchase_invoice_id" :to="`/purchase-invoices/${historyItem.purchase_invoice_id}`" class="text-primary-600 hover:underline">
                {{ t('stock.from_invoice', { number: historyItem.purchase_invoice_number ?? historyItem.purchase_invoice_id }) }}
              </RouterLink>
              <span v-else>{{ t('stock.manual_source') }}</span>
              <span v-if="historyItem.vendor_name"> · {{ historyItem.vendor_name }}</span>
            </div>
          </div>
          <div class="font-mono whitespace-nowrap">+{{ fmtQty(historyItem.quantity) }} {{ historyItem.unit }}</div>
        </div>
        <div v-if="!historyItem.issues || historyItem.issues.length === 0" class="text-neutral-500 text-center py-3">{{ t('stock.history_empty') }}</div>
        <div v-for="is in historyItem.issues ?? []" :key="is.id" class="flex justify-between gap-3 p-3 border border-neutral-200 rounded-md">
          <div class="min-w-0">
            <div class="font-medium">{{ t('stock.history_used') }} · {{ formatDate(is.issued_on) }}</div>
            <div class="text-xs text-neutral-500">
              <RouterLink v-if="is.client_id" :to="`/clients/${is.client_id}`" class="text-primary-600 hover:underline">{{ is.client_name }}</RouterLink>
              <span v-if="is.client_id && is.note"> · </span>
              <span v-if="is.note">{{ is.note }}</span>
            </div>
          </div>
          <div class="flex items-center gap-3 shrink-0">
            <span class="font-mono whitespace-nowrap">−{{ fmtQty(is.quantity) }} {{ historyItem.unit }}</span>
            <button v-if="auth.canWrite" @click="undoIssue(is.id)" class="cursor-pointer text-xs text-danger-500 hover:text-danger-600">{{ t('stock.undo_issue') }}</button>
          </div>
        </div>
        <div class="flex justify-between pt-2 border-t border-neutral-200 font-medium">
          <span>{{ t('stock.col_remaining') }}</span>
          <span class="font-mono">{{ fmtQty(historyItem.remaining_quantity) }} {{ historyItem.unit }}</span>
        </div>
      </div>
    </Modal>
  </div>
</template>
