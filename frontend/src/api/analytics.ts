import { keepPreviousData, useQuery } from '@tanstack/react-query'
import { cleanParams, api } from '../lib/api'
import type { SalesChannel, StockStatus } from '../lib/types'

/*
 * Analytics (M5). Shapes of GET /api/dashboard and GET /api/analytics,
 * built by App\Queries\SalesAnalytics. Money is a string ("1234.50").
 */

export type RangeDays = '7' | '30' | '90'

export interface ReportFilters {
  days: RangeDays
  /** '' = all warehouses */
  warehouse_id: string
}

export interface ReportPeriod {
  from: string
  to: string
  days: number
  timezone: string
  warehouse_id: number | null
}

/** A number and the same number for the period before, for the change arrow */
export interface Compared<T> {
  value: T
  previous: T
}

export interface Kpis {
  sales: Compared<string>
  gross_profit: Compared<string>
  /** Gross margin in % (null when nothing sold) */
  margin: Compared<number | null>
  orders: Compared<number>
  average_order: Compared<string | null>
  units: Compared<number>
  stock_value: { value: string }
  /** Times a year the stock sells through (null without stock) */
  turnover: { value: number | null }
  needs_attention: { low: number; critical: number; out: number }
}

export interface TrendPoint {
  date: string
  sales: string
  profit: string
  units: number
}

export interface ProductSales {
  id: number
  sku: string
  name: string
  units: number
  sales: string
  gross_profit: string
}

export interface WarehouseStock {
  id: number
  code: string
  name: string
  units: number
  value: string
}

export interface RunningOut {
  product: { id: number; sku: string; name: string }
  warehouse: { id: number; code: string }
  quantity: number
  status: StockStatus
  per_day: number
  days_left: number | null
}

export interface Dashboard {
  period: ReportPeriod
  kpis: Kpis
  trend: TrendPoint[]
  top_products: ProductSales[]
  stock_by_warehouse: WarehouseStock[]
  running_out: RunningOut[]
}

export interface ProductPerformance extends ProductSales {
  is_active: boolean
  stock: number
  per_day: number
  days_left: number | null
  turnover: number | null
}

export interface Analytics {
  period: ReportPeriod
  kpis: Kpis
  channels: { channel: SalesChannel; orders: number; sales: string }[]
  categories: (Omit<ProductSales, 'sku'>)[]
  products: ProductPerformance[]
}

export function useDashboard(filters: ReportFilters) {
  return useQuery({
    queryKey: ['dashboard', filters],
    queryFn: () => api.get<{ data: Dashboard }>('/dashboard', { params: cleanParams(filters) }).then((res) => res.data.data),
    // Switching 7 → 30 days keeps the old charts on screen (dimmed) until the new ones arrive
    placeholderData: keepPreviousData,
  })
}

export function useAnalytics(filters: ReportFilters) {
  return useQuery({
    queryKey: ['analytics', filters],
    queryFn: () => api.get<{ data: Analytics }>('/analytics', { params: cleanParams(filters) }).then((res) => res.data.data),
    placeholderData: keepPreviousData,
  })
}

/**
 * The address of a CSV download. A normal link (not axios): the browser sends
 * the session cookie itself and saves the file.
 */
export function reportUrl(report: 'sales' | 'products', filters: ReportFilters): string {
  const query = new URLSearchParams(cleanParams(filters) as Record<string, string>).toString()
  return `/api/reports/${report}.csv${query ? `?${query}` : ''}`
}
