import { Link } from 'react-router-dom'
import { AlertTriangle, ArrowRightLeft, Package, ShoppingCart } from 'lucide-react'
import { OrderStatusBadge, StatusBadge } from '../../components/StatusBadge'
import { formatChange, formatMoney, formatNumber } from '../../lib/format'
import { MOVEMENT_LABELS } from '../../lib/movements'
import { CHANNEL_LABELS, ORDER_STATUS_LABELS } from '../../lib/orderLabels'
import type { ActivityItem } from '../../realtime/realtime-context'

const time = new Intl.DateTimeFormat(undefined, { hour: '2-digit', minute: '2-digit', second: '2-digit' })

/** The live list: newest at the top, one row per event. */
export function ActivityFeed({ items }: { items: ActivityItem[] }) {
  return (
    // aria-live: screen readers announce new rows as they arrive
    <ol aria-live="polite" className="divide-y divide-line overflow-hidden rounded-xl border border-line bg-surface">
      {items.map((item) => (
        <li key={item.key} className="flex items-start gap-3 px-4 py-3 text-sm">
          <Icon item={item} />
          <div className="min-w-0 flex-1">
            <Row item={item} />
          </div>
          <time className="shrink-0 text-xs text-muted tabular-nums" dateTime={item.receivedAt.toISOString()}>
            {time.format(item.receivedAt)}
          </time>
        </li>
      ))}
    </ol>
  )
}

function Icon({ item }: { item: ActivityItem }) {
  const box = 'grid size-8 shrink-0 place-items-center rounded-lg'

  switch (item.kind) {
    case 'order.placed':
    case 'order.updated':
      return (
        <span className={`${box} bg-surface-2`}>
          <ShoppingCart size={16} aria-hidden="true" />
        </span>
      )
    case 'stock.changed':
      return (
        <span className={`${box} bg-surface-2`}>
          {item.movement.type.startsWith('transfer') ? <ArrowRightLeft size={16} aria-hidden="true" /> : <Package size={16} aria-hidden="true" />}
        </span>
      )
    case 'stock.low':
      return (
        <span className={`${box} ${item.alert.status === 'low' ? 'bg-warning/10 text-warning' : 'bg-danger/10 text-danger'}`}>
          <AlertTriangle size={16} aria-hidden="true" />
        </span>
      )
  }
}

function Row({ item }: { item: ActivityItem }) {
  const sub = 'mt-0.5 truncate text-xs text-muted'

  switch (item.kind) {
    case 'order.placed': {
      const { order } = item
      return (
        <>
          <p>
            <Link to={`/orders/${order.id}`} className="font-semibold hover:underline">
              {order.order_number}
            </Link>{' '}
            placed · {formatNumber(order.units)} {order.units === 1 ? 'unit' : 'units'} · {formatMoney(order.total)}
          </p>
          <p className={sub}>
            {order.customer} · {CHANNEL_LABELS[order.channel]} · {order.warehouse}
            {order.placed_by && ` · by ${order.placed_by}`}
          </p>
        </>
      )
    }
    case 'order.updated': {
      const { order } = item
      return (
        <p className="flex flex-wrap items-center gap-2">
          <Link to={`/orders/${order.id}`} className="font-semibold hover:underline">
            {order.order_number}
          </Link>
          <span className="sr-only">is now</span>
          <OrderStatusBadge status={order.status} />
          <span className="sr-only">{ORDER_STATUS_LABELS[order.status]}</span>
        </p>
      )
    }
    case 'stock.changed': {
      const { movement } = item
      return (
        <>
          <p>
            <span className={`font-semibold tabular-nums ${movement.quantity_change > 0 ? 'text-success' : ''}`}>{formatChange(movement.quantity_change)}</span>{' '}
            <Link to={`/products/${movement.product.id}`} className="hover:underline">
              {movement.product.name}
            </Link>{' '}
            at {movement.warehouse.code}
          </p>
          <p className={sub}>
            {MOVEMENT_LABELS[movement.type]}
            {movement.reference?.label && ` · ${movement.reference.label}`}
            {movement.note && ` · ${movement.note}`}
            {` · now ${formatNumber(movement.quantity_after)}`}
            {movement.user && ` · by ${movement.user}`}
          </p>
        </>
      )
    }
    case 'stock.low': {
      const { alert } = item
      return (
        <>
          <p className="flex flex-wrap items-center gap-2">
            <Link to={`/products/${alert.product.id}`} className="font-semibold hover:underline">
              {alert.product.name}
            </Link>
            <StatusBadge status={alert.status} />
          </p>
          <p className={sub}>
            {alert.warehouse.code} · {formatNumber(alert.quantity)} left · reorder point {formatNumber(alert.reorder_point)}
          </p>
        </>
      )
    }
  }
}
