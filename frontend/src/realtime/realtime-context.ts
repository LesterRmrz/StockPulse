import { createContext, useContext } from 'react'
import type { MovementType, OrderStatus, SalesChannel, StockStatus } from '../lib/types'

/*
 * The shapes Laravel sends with each broadcast event (broadcastWith() in
 * backend/app/Events). Event name -> payload:
 *
 *   private-dashboard        .order.placed / .order.updated   OrderEvent
 *                            .simulator.updated               SimulatorStatus (api/simulator.ts)
 *   private-warehouse.{id}   .stock.changed                   StockEvent
 *                            .stock.low                       LowStockEvent
 */

export interface OrderEvent {
  id: number
  order_number: string
  status: OrderStatus
  channel: SalesChannel
  customer: string
  warehouse: string
  units: number
  total: string
  placed_by: string | null
  updated_at: string
}

export interface StockEvent {
  id: number
  type: MovementType
  product: { id: number; sku: string; name: string }
  warehouse: { id: number; code: string }
  quantity_change: number
  quantity_after: number
  status: StockStatus
  reference: { type: 'order' | 'purchase_order' | 'stock_transfer'; id: number; label: string | null } | null
  user: string | null
  note: string | null
  created_at: string
}

export interface LowStockEvent {
  product: { id: number; sku: string; name: string }
  warehouse: { id: number; code: string }
  quantity: number
  reorder_point: number
  status: StockStatus
}

/**
 * What happened. A "discriminated union": `kind` tells TypeScript which of the
 * other fields exist, so after `if (event.kind === 'stock.low')` it knows
 * `event.alert` is there.
 */
export type ActivityEvent =
  | { kind: 'order.placed' | 'order.updated'; order: OrderEvent }
  | { kind: 'stock.changed'; movement: StockEvent }
  | { kind: 'stock.low'; alert: LowStockEvent }

/** One line in the live activity list: the event, plus a React key and when it arrived. */
export type ActivityItem = ActivityEvent & { key: number; receivedAt: Date }

/** connecting -> connected; offline when Reverb can't be reached (it keeps retrying). */
export type ConnectionState = 'connecting' | 'connected' | 'offline'

export interface RealtimeContextValue {
  connection: ConnectionState
  /** Newest first, at most 50. Kept while you move between pages. */
  activity: ActivityItem[]
}

export const RealtimeContext = createContext<RealtimeContextValue | null>(null)

export function useRealtime() {
  const value = useContext(RealtimeContext)
  if (!value) throw new Error('useRealtime must be used inside <RealtimeProvider>')
  return value
}
