import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '../lib/api'

export type SimulatorSpeed = 'slow' | 'normal' | 'fast'

/** GET /api/simulator (OrderSimulator::status() in Laravel) */
export interface SimulatorStatus {
  running: boolean
  speed: SimulatorSpeed
  orders_per_minute: number
  started_at: string | null
  /** It switches itself off at this time */
  stops_at: string | null
  /** Since the last start */
  orders_placed: number
  /** Customers who found nothing in stock */
  lost_sales: number
}

export function useSimulator() {
  return useQuery({
    queryKey: ['simulator'],
    queryFn: () => api.get<{ data: SimulatorStatus }>('/simulator').then((res) => res.data.data),
    // While it runs, refresh the counters every 5 s. Starting and stopping
    // arrive instantly over the WebSocket (simulator.updated), so no polling when stopped.
    refetchInterval: (query) => (query.state.data?.running ? 5000 : false),
  })
}

/** Start ({ running: true, speed }), change speed, or stop ({ running: false }). */
export function useControlSimulator() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (input: { running: true; speed: SimulatorSpeed } | { running: false }) =>
      api.put<{ data: SimulatorStatus }>('/simulator', input).then((res) => res.data.data),
    // The response is the new status: put it straight in the cache, no refetch needed
    onSuccess: (status) => queryClient.setQueryData(['simulator'], status),
  })
}
