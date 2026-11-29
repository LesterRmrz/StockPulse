import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, cleanParams } from '../lib/api'
import type { Paginated, PurchaseOrder, PurchaseOrderStatus, ReorderSuggestion, Resource } from '../lib/types'
import { invalidateStock } from './inventory'

export interface PurchaseOrderFilters {
  page?: number
  search?: string
  status?: '' | 'open' | PurchaseOrderStatus
  warehouse_id?: string
  supplier_id?: string
}

/** What the purchase order form sends. Cost as a string, like the API returns money. */
export interface PurchaseOrderInput {
  supplier_id: number
  warehouse_id: number
  expected_at: string | null
  items: { product_id: number; quantity: number; unit_cost: string }[]
}

export function usePurchaseOrders(filters: PurchaseOrderFilters) {
  return useQuery({
    queryKey: ['purchase-orders', 'list', filters],
    queryFn: () => api.get<Paginated<PurchaseOrder>>('/purchase-orders', { params: cleanParams(filters) }).then((res) => res.data),
    placeholderData: keepPreviousData,
  })
}

export function usePurchaseOrder(id: number, options: { enabled?: boolean } = {}) {
  return useQuery({
    queryKey: ['purchase-orders', 'detail', id],
    queryFn: () => api.get<Resource<PurchaseOrder>>(`/purchase-orders/${id}`).then((res) => res.data.data),
    enabled: options.enabled ?? true,
  })
}

export function useReorderSuggestions(warehouseId: string, options: { enabled: boolean }) {
  return useQuery({
    queryKey: ['reorder-suggestions', warehouseId],
    queryFn: () =>
      api.get<{ data: ReorderSuggestion[] }>('/reorder-suggestions', { params: cleanParams({ warehouse_id: warehouseId }) }).then((res) => res.data.data),
    placeholderData: keepPreviousData,
    enabled: options.enabled,
  })
}

/** Create when there's no id, update the draft when there is. */
export function useSavePurchaseOrder() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: ({ id, data }: { id?: number; data: PurchaseOrderInput }) => {
      const request = id ? api.put<Resource<PurchaseOrder>>(`/purchase-orders/${id}`, data) : api.post<Resource<PurchaseOrder>>('/purchase-orders', data)
      return request.then((res) => res.data.data)
    },
    onSuccess: () => void invalidateStock(queryClient),
  })
}

/**
 * One hook for the steps that take no input: send to the supplier, or cancel.
 * Called as action.mutate({ id, step: 'submit' }).
 */
export function usePurchaseOrderStep() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: ({ id, step }: { id: number; step: 'submit' | 'cancel' }) =>
      api.post<Resource<PurchaseOrder>>(`/purchase-orders/${id}/${step}`).then((res) => res.data.data),
    onSuccess: () => void invalidateStock(queryClient),
  })
}

/** A delivery: purchase order item id => units that arrived this time. */
export function useReceivePurchaseOrder() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: ({ id, items }: { id: number; items: { id: number; quantity: number }[] }) =>
      api.post<Resource<PurchaseOrder>>(`/purchase-orders/${id}/receive`, { items }).then((res) => res.data.data),
    onSuccess: () => void invalidateStock(queryClient),
  })
}
