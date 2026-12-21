import { api } from './client'

export interface StockIssue {
  id: number
  stock_item_id: number
  quantity: number
  issued_on: string
  client_id: number | null
  client_name: string | null
  note: string | null
  created_at: string
}

export interface StockItem {
  id: number
  purchase_invoice_id: number | null
  source_order_index: number | null
  purchase_invoice_number: string | null
  purchase_invoice_varsymbol: string | null
  vendor_name: string | null
  code: string | null
  name: string
  unit: string
  quantity: number
  used_quantity: number
  remaining_quantity: number
  unit_price_without_vat: number | null
  currency_code: string | null
  received_on: string
  last_issued_on: string | null
  note: string | null
  created_at: string
  /** Jen v detailu (GET /stock/{id}). */
  issues?: StockIssue[]
}

export interface StockItemPayload {
  code?: string | null
  name: string
  unit: string
  quantity: number
  unit_price_without_vat?: number | null
  currency_code?: string | null
  received_on: string
  note?: string | null
}

export interface StockIssuePayload {
  quantity: number
  issued_on: string
  client_id?: number | null
  note?: string | null
}

export interface StockPurchaseLine {
  order_index: number
  description: string
  quantity: number
  unit: string
  unit_price_without_vat: number
  stocked_quantity: number
}

export interface StockPurchaseInvoiceData {
  invoice: {
    id: number
    vendor_invoice_number: string | null
    varsymbol: string | null
    issue_date: string | null
    received_at: string | null
    currency: string
  }
  lines: StockPurchaseLine[]
  stock_items: StockItem[]
}

export interface StockReceivePayload {
  received_on?: string | null
  lines: { order_index: number; quantity: number; code?: string | null; name?: string | null }[]
}

export interface StockListParams {
  q?: string
  only_available?: boolean
}

function listParams(p: StockListParams): Record<string, string | number> {
  const out: Record<string, string | number> = {}
  if (p.q) out.q = p.q
  if (p.only_available) out.only_available = 1
  return out
}

export const stockApi = {
  list: (p: StockListParams = {}) => api.get<StockItem[]>('/stock', { params: listParams(p) }).then(r => r.data),
  get: (id: number) => api.get<StockItem>(`/stock/${id}`).then(r => r.data),
  create: (data: StockItemPayload) => api.post<StockItem>('/stock', data).then(r => r.data),
  update: (id: number, data: StockItemPayload) => api.put<StockItem>(`/stock/${id}`, data).then(r => r.data),
  remove: (id: number) => api.delete<{ deleted: boolean }>(`/stock/${id}`).then(r => r.data),
  addIssue: (id: number, data: StockIssuePayload) => api.post<StockItem>(`/stock/${id}/issues`, data).then(r => r.data),
  removeIssue: (id: number, issueId: number) => api.delete<StockItem>(`/stock/${id}/issues/${issueId}`).then(r => r.data),
  exportCsv: (p: StockListParams = {}) => api.get('/stock/export', { params: listParams(p), responseType: 'blob' }),
  purchaseInvoice: (purchaseInvoiceId: number) =>
    api.get<StockPurchaseInvoiceData>(`/stock/purchase-invoices/${purchaseInvoiceId}`).then(r => r.data),
  receiveFromPurchaseInvoice: (purchaseInvoiceId: number, data: StockReceivePayload) =>
    api.post<StockPurchaseInvoiceData>(`/stock/purchase-invoices/${purchaseInvoiceId}`, data).then(r => r.data),
}
