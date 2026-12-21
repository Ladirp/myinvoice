<script setup lang="ts">
import { ref, reactive, computed, onMounted, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import Modal from '@/components/ui/Modal.vue'
import { stockApi, type StockPurchaseInvoiceData } from '@/api/stock'
import { apiErrorMessage } from '@/api/errors'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'

/**
 * Panel na detailu přijaté faktury: které položky šly do zásoby dílů a tlačítko
 * pro naskladnění dalších. Nezaškrtnuté položky = spotřebované hned (nic se neeviduje).
 */
const props = defineProps<{ purchaseInvoiceId: number }>()

const { t } = useI18n()
const toast = useToast()
const auth = useAuthStore()

const data = ref<StockPurchaseInvoiceData | null>(null)
const loading = ref(false)

async function load() {
  loading.value = true
  try {
    data.value = await stockApi.purchaseInvoice(props.purchaseInvoiceId)
  } catch {
    data.value = null
  } finally {
    loading.value = false
  }
}
onMounted(load)
watch(() => props.purchaseInvoiceId, load)

function fmtQty(n: number): string {
  return n.toLocaleString('cs-CZ', { maximumFractionDigits: 3 })
}

function available(line: { quantity: number; stocked_quantity: number }): number {
  return Math.max(0, Math.round((line.quantity - line.stocked_quantity) * 1000) / 1000)
}

const stockableLines = computed(() => (data.value?.lines ?? []).filter(l => available(l) > 0))

// ── Modal naskladnění ──
const open = ref(false)
const saving = ref(false)
const receivedOn = ref('')
const rows = reactive<Record<number, { checked: boolean; quantity: number; name: string; code: string }>>({})

function openModal() {
  if (!data.value) return
  for (const key of Object.keys(rows)) delete rows[Number(key)]
  for (const l of stockableLines.value) {
    rows[l.order_index] = {
      checked: false,
      quantity: available(l),
      name: l.description.replace(/\s+/g, ' ').trim().slice(0, 255),
      code: '',
    }
  }
  receivedOn.value = data.value.invoice.issue_date ?? data.value.invoice.received_at ?? ''
  open.value = true
}

async function save() {
  const lines = stockableLines.value
    .filter(l => rows[l.order_index]?.checked)
    .map(l => ({
      order_index: l.order_index,
      quantity: Number(rows[l.order_index].quantity),
      name: rows[l.order_index].name.trim() || null,
      code: rows[l.order_index].code.trim() || null,
    }))
  if (lines.length === 0) { toast.error(t('stock.pi_nothing_selected')); return }
  saving.value = true
  try {
    data.value = await stockApi.receiveFromPurchaseInvoice(props.purchaseInvoiceId, { received_on: receivedOn.value || null, lines })
    open.value = false
    toast.success(t('stock.pi_saved'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div v-if="data && data.lines.length > 0" class="bg-surface border border-neutral-200 rounded-lg shadow-sm overflow-hidden">
    <div class="px-5 py-3 border-b border-neutral-100 flex items-center justify-between gap-3">
      <h3 class="text-sm font-medium text-neutral-700">{{ t('stock.pi_title') }}</h3>
      <div class="flex items-center gap-3">
        <RouterLink to="/stock" class="text-xs text-primary-600 hover:underline">{{ t('stock.pi_open_stock') }}</RouterLink>
        <button v-if="auth.canWrite && stockableLines.length > 0" @click="openModal"
          class="cursor-pointer px-3 h-8 text-sm border border-primary-500/40 text-primary-700 hover:bg-primary-50 rounded-md inline-flex items-center gap-1.5">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
          {{ t('stock.pi_button') }}
        </button>
      </div>
    </div>
    <div v-if="data.stock_items.length === 0" class="px-5 py-3 text-sm text-neutral-500">{{ t('stock.pi_none') }}</div>
    <table v-else class="w-full text-sm">
      <thead class="bg-neutral-50 text-neutral-500 text-xs uppercase tracking-wide">
        <tr>
          <th class="text-left py-2 px-5 font-medium">{{ t('stock.col_part') }}</th>
          <th class="text-right py-2 px-2 font-medium">{{ t('stock.col_bought') }}</th>
          <th class="text-right py-2 px-2 font-medium">{{ t('stock.col_used') }}</th>
          <th class="text-right py-2 px-5 font-medium">{{ t('stock.col_remaining') }}</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-neutral-100">
        <tr v-for="s in data.stock_items" :key="s.id">
          <td class="py-2 px-5">
            {{ s.name }}
            <span v-if="s.code" class="text-xs text-neutral-500 font-mono ml-1">{{ s.code }}</span>
          </td>
          <td class="py-2 px-2 text-right font-mono whitespace-nowrap">{{ fmtQty(s.quantity) }} {{ s.unit }}</td>
          <td class="py-2 px-2 text-right font-mono">{{ fmtQty(s.used_quantity) }}</td>
          <td class="py-2 px-5 text-right font-mono whitespace-nowrap">
            {{ s.remaining_quantity > 0 ? `${fmtQty(s.remaining_quantity)} ${s.unit}` : t('stock.used_up') }}
          </td>
        </tr>
      </tbody>
    </table>

    <Modal v-if="open" :title="t('stock.pi_modal_title')" width-class="max-w-3xl" @close="open = false">
      <p class="text-sm text-neutral-600 mb-3">{{ t('stock.pi_hint') }}</p>
      <div class="mb-3 max-w-xs">
        <label class="block text-sm font-medium text-neutral-700 mb-1">{{ t('stock.received_on') }}</label>
        <input v-model="receivedOn" type="date" class="w-full h-9 px-3 border border-neutral-300 rounded-md text-sm" />
      </div>
      <div class="border border-neutral-200 rounded-md divide-y divide-neutral-100">
        <div v-for="l in stockableLines" :key="l.order_index" class="p-3"
          :class="rows[l.order_index]?.checked ? 'bg-primary-50/50' : ''">
          <label class="flex items-start gap-3 cursor-pointer">
            <input v-model="rows[l.order_index].checked" type="checkbox" class="mt-1 rounded border-neutral-300 text-primary-600" />
            <span class="flex-1 min-w-0">
              <span class="block text-sm text-neutral-900">{{ l.description }}</span>
              <span class="block text-xs text-neutral-500">
                {{ t('stock.pi_col_on_invoice') }}: {{ fmtQty(l.quantity) }} {{ l.unit }}
                <template v-if="l.stocked_quantity > 0"> · {{ t('stock.pi_col_in_stock') }}: {{ fmtQty(l.stocked_quantity) }}</template>
              </span>
            </span>
          </label>
          <div v-if="rows[l.order_index]?.checked" class="grid grid-cols-1 sm:grid-cols-[1fr_8rem_8rem] gap-2 mt-2 ml-7">
            <input v-model="rows[l.order_index].name" type="text" maxlength="255" :placeholder="t('stock.name')"
              class="h-9 px-3 border border-neutral-300 rounded-md text-sm" />
            <input v-model="rows[l.order_index].code" type="text" maxlength="50" :placeholder="t('stock.code')"
              class="h-9 px-3 border border-neutral-300 rounded-md text-sm font-mono" />
            <div class="flex items-center gap-1">
              <input v-model.number="rows[l.order_index].quantity" type="number" min="0.001" :max="available(l)" step="any"
                :aria-label="t('stock.pi_col_to_stock')"
                class="w-full h-9 px-2 border border-neutral-300 rounded-md text-sm font-mono text-right" />
              <span class="text-xs text-neutral-500">{{ l.unit }}</span>
            </div>
          </div>
        </div>
        <div v-if="stockableLines.length === 0" class="p-3 text-sm text-neutral-500">{{ t('stock.pi_all_stocked') }}</div>
      </div>
      <template #footer>
        <button type="button" @click="open = false" class="cursor-pointer h-9 px-4 text-sm border border-neutral-300 rounded-md hover:bg-neutral-50">{{ t('common.cancel') }}</button>
        <button type="button" @click="save" :disabled="saving" class="cursor-pointer h-9 px-4 text-sm bg-primary-600 hover:bg-primary-700 text-white rounded-md disabled:opacity-50">{{ t('stock.pi_button') }}</button>
      </template>
    </Modal>
  </div>
</template>
