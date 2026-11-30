import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, cleanParams } from '../lib/api'
import type { Customer, Order, OrderStatus, Paginated, Resource, SalesChannel } from '../lib/types'
import { invalidateStock } from './inventory'

export interface OrderFilters {
  page?: number
  search?: string
  status?: '' | OrderStatus
  warehouse_id?: string
  channel?: '' | SalesChannel
}

/** What "New order" sends. No prices: the API copies them from the products. */
export interface OrderInput {
  customer_id: number
  warehouse_id: number
  channel: SalesChannel
  paid: boolean
  items: { product_id: number; quantity: number }[]
}

export function useOrders(filters: OrderFilters) {
  return useQuery({
    queryKey: ['orders', 'list', filters],
    queryFn: () => api.get<Paginated<Order>>('/orders', { params: cleanParams(filters) }).then((res) => res.data),
    placeholderData: keepPreviousData,
  })
}

export function useOrder(id: number) {
  return useQuery({
    queryKey: ['orders', 'detail', id],
    queryFn: () => api.get<Resource<Order>>(`/orders/${id}`).then((res) => res.data.data),
  })
}

export function useCustomers(search: string) {
  return useQuery({
    queryKey: ['customers', search],
    queryFn: () => api.get<{ data: Customer[] }>('/customers', { params: cleanParams({ search }) }).then((res) => res.data.data),
    placeholderData: keepPreviousData,
  })
}

export function usePlaceOrder() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: (data: OrderInput) => api.post<Resource<Order>>('/orders', data).then((res) => res.data.data),
    onSuccess: () => void invalidateStock(queryClient),
  })
}

/**
 * The lifecycle steps after placing: pay, fulfil, cancel, refund.
 * Only refund takes extra input (whether the goods go back on the shelf).
 */
export function useOrderStep() {
  const queryClient = useQueryClient()

  return useMutation({
    mutationFn: ({ id, step, restock }: { id: number; step: 'pay' | 'fulfil' | 'cancel' | 'refund'; restock?: boolean }) =>
      api.post<Resource<Order>>(`/orders/${id}/${step}`, step === 'refund' ? { restock } : {}).then((res) => res.data.data),
    onSuccess: () => void invalidateStock(queryClient),
  })
}
