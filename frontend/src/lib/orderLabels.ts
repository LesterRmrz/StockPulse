import type { OrderStatus, PurchaseOrderStatus, SalesChannel } from './types'

/** Labels for App\Enums\PurchaseOrderStatus */
export const PO_STATUS_LABELS: Record<PurchaseOrderStatus, string> = {
  draft: 'Draft',
  ordered: 'Ordered',
  partially_received: 'Partly received',
  received: 'Received',
  cancelled: 'Cancelled',
}

/** Labels for App\Enums\OrderStatus */
export const ORDER_STATUS_LABELS: Record<OrderStatus, string> = {
  pending: 'Awaiting payment',
  paid: 'Paid',
  fulfilled: 'Fulfilled',
  cancelled: 'Cancelled',
  refunded: 'Refunded',
}

/** Labels for App\Enums\SalesChannel */
export const CHANNEL_LABELS: Record<SalesChannel, string> = {
  web: 'Web shop',
  marketplace: 'Marketplace',
  pos: 'In store',
}
