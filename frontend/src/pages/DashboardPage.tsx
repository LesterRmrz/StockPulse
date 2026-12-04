import { Link } from 'react-router-dom'
import { ArrowRight } from 'lucide-react'
import { useDashboard, type RangeDays, type RunningOut } from '../api/analytics'
import { useAuth } from '../auth/auth-context'
import { BarList } from '../components/charts/BarList'
import { TrendChart } from '../components/charts/TrendChart'
import { formatMoneyCompact } from '../components/charts/chartFormat'
import { PageHeader } from '../components/PageHeader'
import { EmptyState, ErrorState, Loading } from '../components/States'
import { StatusBadge } from '../components/StatusBadge'
import { table, td, th, tr } from '../components/Table'
import { formatDate, formatMoney, formatNumber } from '../lib/format'
import { useUrlFilters } from '../lib/useUrlFilters'
import { useRealtime } from '../realtime/realtime-context'
import { LiveIndicator } from '../realtime/LiveIndicator'
import { ActivityFeed } from './simulator/ActivityFeed'
import { KpiRow } from './analytics/KpiRow'
import { ReportFiltersBar } from './analytics/ReportFiltersBar'

const card = 'rounded-2xl border border-line bg-surface p-5'

/**
 * / : the shop at a glance. Everything comes from one request
 * (GET /api/dashboard) and refreshes itself when a sale or stock change
 * arrives over the WebSocket (invalidateStock includes 'dashboard').
 */
export function DashboardPage() {
  const { user } = useAuth()
  const [filters, setFilters] = useUrlFilters({ days: '30' as RangeDays, warehouse_id: '' })
  const { data, isPending, isError, error, refetch, isFetching } = useDashboard(filters)

  return (
    <>
      <PageHeader
        title="Dashboard"
        subtitle={
          data
            ? `Welcome back, ${user?.name}. ${formatDate(data.period.from)} to ${formatDate(data.period.to)}, days in ${data.period.timezone.replace('_', ' ')} time.`
            : `Welcome back, ${user?.name}.`
        }
      />
      <ReportFiltersBar filters={filters} onChange={setFilters}>
        <Link to="/analytics" className="flex items-center gap-1.5 text-sm text-muted hover:text-ink">
          More in Analytics <ArrowRight size={16} aria-hidden="true" />
        </Link>
      </ReportFiltersBar>

      {isPending ? (
        <Loading />
      ) : isError ? (
        <ErrorState error={error} onRetry={() => void refetch()} />
      ) : (
        // While new filters load, the old numbers stay on screen, dimmed (no jump, no flash)
        <div className={`flex flex-col gap-6 transition-opacity ${isFetching && !isPending ? 'opacity-70' : ''}`}>
          <KpiRow kpis={data.kpis} days={data.period.days} />

          <section className={card} aria-labelledby="trend-title">
            <h2 id="trend-title" className="mb-1 font-display text-lg font-semibold">
              Sales and gross profit per day
            </h2>
            <TrendChart points={data.trend} />
          </section>

          <div className="grid gap-6 lg:grid-cols-2">
            <section className={card} aria-labelledby="top-title">
              <h2 id="top-title" className="mb-4 font-display text-lg font-semibold">
                Best sellers
              </h2>
              <BarList
                color="var(--color-chart-sales)"
                rows={data.top_products.map((p) => ({
                  key: p.id,
                  label: p.name,
                  sub: `${p.sku} · ${formatNumber(p.units)} sold`,
                  to: `/products/${p.id}`,
                  amount: Number(p.sales),
                  value: formatMoney(p.sales),
                }))}
              />
            </section>

            <section className={card} aria-labelledby="stock-title">
              <h2 id="stock-title" className="mb-4 font-display text-lg font-semibold">
                Stock value by warehouse
              </h2>
              <BarList
                color="var(--color-chart-stock)"
                rows={data.stock_by_warehouse.map((w) => ({
                  key: w.id,
                  label: `${w.code} · ${w.name}`,
                  sub: `${formatNumber(w.units)} units, at cost price`,
                  amount: Number(w.value),
                  value: formatMoneyCompact(w.value),
                }))}
              />
            </section>
          </div>

          <div className="grid gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
            <RunningOutTable rows={data.running_out} />
            <RecentActivity />
          </div>
        </div>
      )}
    </>
  )
}

/** Stock still on the shelf that runs out soonest at the last 30 days' selling speed. */
function RunningOutTable({ rows }: { rows: RunningOut[] }) {
  return (
    <section className="rounded-2xl border border-line bg-surface" aria-labelledby="out-title">
      <div className="flex flex-wrap items-center justify-between gap-3 p-5 pb-3">
        <div>
          <h2 id="out-title" className="font-display text-lg font-semibold">
            Running out next
          </h2>
          <p className="text-sm text-muted">Stock now ÷ average sold per day over the last 30 days</p>
        </div>
        <Link to="/purchase-orders/suggestions" className="flex items-center gap-1.5 text-sm text-muted hover:text-ink">
          Reorder suggestions <ArrowRight size={16} aria-hidden="true" />
        </Link>
      </div>
      {rows.length === 0 ? (
        <EmptyState title="Nothing on the shelf is selling fast enough to run out soon" />
      ) : (
        <div className="overflow-x-auto">
          <table className={table}>
            <thead>
              <tr>
                <th className={th}>Product</th>
                <th className={th}>Warehouse</th>
                <th className={`${th} text-right`}>In stock</th>
                <th className={`${th} text-right`}>Sold / day</th>
                <th className={`${th} text-right`}>Days left</th>
              </tr>
            </thead>
            <tbody>
              {rows.map((row) => (
                <tr key={`${row.product.id}-${row.warehouse.id}`} className={tr}>
                  <td className={td}>
                    <Link to={`/products/${row.product.id}`} className="font-medium hover:underline">
                      {row.product.name}
                    </Link>
                    <div className="text-xs text-muted">{row.product.sku}</div>
                  </td>
                  <td className={td}>{row.warehouse.code}</td>
                  <td className={`${td} text-right tabular-nums`}>{formatNumber(row.quantity)}</td>
                  <td className={`${td} text-right tabular-nums`}>{row.per_day.toFixed(1)}</td>
                  <td className={`${td} text-right`}>
                    {row.quantity === 0 ? (
                      <StatusBadge status="out" />
                    ) : (
                      <span className="inline-flex items-center gap-2">
                        <span className="font-semibold tabular-nums">{row.days_left}</span>
                        {row.status !== 'ok' && <StatusBadge status={row.status} />}
                      </span>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  )
}

/** The last few live events (the full list is on the Simulator page). */
function RecentActivity() {
  const { activity } = useRealtime()

  return (
    <section className="flex flex-col gap-3" aria-labelledby="live-title">
      <div className="flex items-center justify-between gap-3">
        <h2 id="live-title" className="font-display text-lg font-semibold">
          Live activity
        </h2>
        <LiveIndicator />
      </div>
      {activity.length > 0 ? (
        <ActivityFeed items={activity.slice(0, 6)} />
      ) : (
        <div className="rounded-2xl border border-line bg-surface">
          <EmptyState title="Waiting for something to happen">
            New orders and stock changes appear here as they happen. Start the{' '}
            <Link to="/simulator" className="text-ink underline">
              simulator
            </Link>{' '}
            to see it move.
          </EmptyState>
        </div>
      )}
    </section>
  )
}
