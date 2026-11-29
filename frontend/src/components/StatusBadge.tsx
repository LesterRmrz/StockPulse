import { ORDER_STATUS_LABELS, PO_STATUS_LABELS } from '../lib/orderLabels'
import { STATUS_LABELS } from '../lib/stockStatus'
import type { OrderStatus, PurchaseOrderStatus, StockStatus } from '../lib/types'

const badge = 'inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap'

// "Waiting on someone" is orange, "done" is green, "stopped" is grey.
const poStyles: Record<PurchaseOrderStatus, string> = {
  draft: 'border border-line-strong text-muted',
  ordered: 'bg-warning/10 text-warning',
  partially_received: 'bg-warning/10 text-warning',
  received: 'bg-success/10 text-success',
  cancelled: 'bg-surface-2 text-muted',
}

const orderStyles: Record<OrderStatus, string> = {
  pending: 'border border-line-strong text-muted',
  paid: 'bg-warning/10 text-warning', // paid, still to be shipped
  fulfilled: 'bg-success/10 text-success',
  cancelled: 'bg-surface-2 text-muted',
  refunded: 'bg-danger/10 text-danger',
}

export function PurchaseOrderStatusBadge({ status }: { status: PurchaseOrderStatus }) {
  return <span className={`${badge} ${poStyles[status]}`}>{PO_STATUS_LABELS[status]}</span>
}

export function OrderStatusBadge({ status }: { status: OrderStatus }) {
  return <span className={`${badge} ${orderStyles[status]}`}>{ORDER_STATUS_LABELS[status]}</span>
}

// Warnings are orange, never yellow, so they don't blend with the brand colour.
const styles: Record<StockStatus, string> = {
  ok: 'bg-success/10 text-success',
  low: 'bg-warning/10 text-warning',
  critical: 'bg-danger/10 text-danger',
  out: 'bg-danger text-canvas',
}

/** For products (or anything) switched off with is_active. Grey on purpose: paused, not a problem. */
export function InactiveBadge() {
  return <span className="inline-flex rounded-full border border-line-strong px-2 py-0.5 text-xs font-semibold whitespace-nowrap text-muted">Inactive</span>
}

export function StatusBadge({ status }: { status: StockStatus }) {
  return <span className={`${badge} ${styles[status]}`}>{STATUS_LABELS[status]}</span>
}
