import { useEffect, useMemo, useState, type ReactNode } from 'react'
import { Link } from 'react-router-dom'
import { useQueryClient } from '@tanstack/react-query'
import { useWarehouses } from '../api/catalog'
import { invalidateStock } from '../api/inventory'
import type { SimulatorStatus } from '../api/simulator'
import { createEcho } from '../lib/echo'
import { useToast } from '../toast/toast-context'
import {
  RealtimeContext,
  type ActivityEvent,
  type ActivityItem,
  type ConnectionState,
  type LowStockEvent,
  type OrderEvent,
  type StockEvent,
} from './realtime-context'

const MAX_ITEMS = 50
const REFRESH_DELAY = 1500 // ms

/**
 * Listens to Laravel's broadcast events for as long as someone is signed in
 * (it lives in AppLayout, so signing out closes the connection).
 *
 * For each event it does up to three things:
 *   1. adds a line to the live activity list (Simulator page)
 *   2. refreshes the cached API data, so open lists and pages show new numbers
 *   3. low stock only: shows a toast
 */
export function RealtimeProvider({ children }: { children: ReactNode }) {
  const queryClient = useQueryClient()
  const toast = useToast()
  const { data: warehouses } = useWarehouses()
  const [connection, setConnection] = useState<ConnectionState>('connecting')
  const [activity, setActivity] = useState<ActivityItem[]>([])

  // A plain string, so the effect below only re-runs when the list of warehouses really changes.
  // undefined while the list is still loading: connect once, when we know which channels to join.
  const warehouseIds = warehouses?.map((warehouse) => warehouse.id).join(',')

  useEffect(() => {
    if (warehouseIds === undefined) return

    const echo = createEcho()
    const pusher = echo.connector.pusher
    let nextKey = 1

    // Connection state for the "Live" indicator
    const onStateChange = ({ current }: { current: string }) =>
      setConnection(current === 'connected' ? 'connected' : current === 'connecting' || current === 'initialized' ? 'connecting' : 'offline')
    pusher.connection.bind('state_change', onStateChange)

    // At the simulator's fastest, events arrive several times a second. Refetching
    // every list for each one would flood the API, so wait 1.5 s and refetch once
    // for everything that arrived in that time.
    let refreshTimer: number | undefined
    const refreshSoon = () => {
      if (refreshTimer !== undefined) return
      refreshTimer = window.setTimeout(() => {
        refreshTimer = undefined
        void invalidateStock(queryClient)
        void queryClient.invalidateQueries({ queryKey: ['simulator'] })
      }, REFRESH_DELAY)
    }

    const add = (event: ActivityEvent) =>
      setActivity((current) => [{ ...event, key: nextKey++, receivedAt: new Date() }, ...current].slice(0, MAX_ITEMS))

    // Orders and the simulator: one channel for everyone
    echo
      .private('dashboard')
      .listen('.order.placed', (order: OrderEvent) => {
        add({ kind: 'order.placed', order })
        refreshSoon()
      })
      .listen('.order.updated', (order: OrderEvent) => {
        add({ kind: 'order.updated', order })
        refreshSoon()
      })
      .listen('.simulator.updated', (status: SimulatorStatus) => queryClient.setQueryData(['simulator'], status))

    // Stock: one channel per warehouse
    const channels = warehouseIds ? warehouseIds.split(',').map((id) => `warehouse.${id}`) : []
    for (const name of channels) {
      echo
        .private(name)
        .listen('.stock.changed', (movement: StockEvent) => {
          // Sales are already in the list as "order placed"; show every other kind
          if (movement.type !== 'sale') add({ kind: 'stock.changed', movement })
          refreshSoon()
        })
        .listen('.stock.low', (alert: LowStockEvent) => {
          add({ kind: 'stock.low', alert })
          toast.show({
            tone: alert.status === 'low' ? 'warning' : 'danger',
            title: alert.status === 'out' ? `Out of stock at ${alert.warehouse.code}` : `${alert.status === 'low' ? 'Low' : 'Critical'} stock at ${alert.warehouse.code}`,
            body: (
              <>
                <Link to={`/products/${alert.product.id}`} className="font-medium text-ink underline-offset-2 hover:underline">
                  {alert.product.name}
                </Link>
                : {alert.quantity} left, reorder point {alert.reorder_point}
              </>
            ),
          })
        })
    }

    // Cleanup: runs on sign-out, or before re-subscribing when the warehouses change.
    // Closing the socket leaves every channel at once, so no echo.leave() calls needed
    // (they'd try to send on a socket that is already closing).
    return () => {
      window.clearTimeout(refreshTimer)
      pusher.connection.unbind('state_change', onStateChange)
      echo.disconnect()
    }
  }, [warehouseIds, queryClient, toast])

  const value = useMemo(() => ({ connection, activity }), [connection, activity])

  return <RealtimeContext.Provider value={value}>{children}</RealtimeContext.Provider>
}
