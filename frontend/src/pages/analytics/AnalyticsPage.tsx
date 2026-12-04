import { useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { ArrowDown, ArrowUp, Download } from 'lucide-react'
import { reportUrl, useAnalytics, type ProductPerformance, type RangeDays } from '../../api/analytics'
import { useAuth } from '../../auth/auth-context'
import { buttonClass } from '../../components/buttonClass'
import { BarList } from '../../components/charts/BarList'
import { PageHeader } from '../../components/PageHeader'
import { SearchInput } from '../../components/SearchInput'
import { ErrorState, Loading } from '../../components/States'
import { InactiveBadge } from '../../components/StatusBadge'
import { table, td, th, tr } from '../../components/Table'
import { formatDate, formatMoney, formatNumber } from '../../lib/format'
import { CHANNEL_LABELS } from '../../lib/orderLabels'
import { useUrlFilters } from '../../lib/useUrlFilters'
import { KpiRow } from './KpiRow'
import { ReportFiltersBar } from './ReportFiltersBar'

const card = 'rounded-2xl border border-line bg-surface p-5'

/** /analytics: where the sales come from, and how each product is doing. */
export function AnalyticsPage() {
  const { user } = useAuth()
  const [filters, setFilters] = useUrlFilters({ days: '30' as RangeDays, warehouse_id: '' })
  const { data, isPending, isError, error, refetch, isFetching } = useAnalytics(filters)

  return (
    <>
      <PageHeader
        title="Analytics"
        subtitle={data ? `${formatDate(data.period.from)} to ${formatDate(data.period.to)}` : undefined}
      />
      <ReportFiltersBar filters={filters} onChange={setFilters}>
        {/* Plain links: the browser downloads the file with the session cookie */}
        {user?.can.export_reports && (
          <>
            <a href={reportUrl('sales', filters)} className={buttonClass('secondary')}>
              <Download size={16} aria-hidden="true" />
              Daily sales CSV
            </a>
            <a href={reportUrl('products', filters)} className={buttonClass('secondary')}>
              <Download size={16} aria-hidden="true" />
              Products CSV
            </a>
          </>
        )}
      </ReportFiltersBar>

      {isPending ? (
        <Loading />
      ) : isError ? (
        <ErrorState error={error} onRetry={() => void refetch()} />
      ) : (
        <div className={`flex flex-col gap-6 transition-opacity ${isFetching && !isPending ? 'opacity-70' : ''}`}>
          <KpiRow kpis={data.kpis} days={data.period.days} />

          <div className="grid gap-6 lg:grid-cols-2">
            <section className={card} aria-labelledby="channel-title">
              <h2 id="channel-title" className="mb-4 font-display text-lg font-semibold">
                Sales by channel
              </h2>
              <BarList
                color="var(--color-chart-sales)"
                rows={data.channels.map((c) => ({
                  key: c.channel,
                  label: CHANNEL_LABELS[c.channel],
                  sub: `${formatNumber(c.orders)} orders`,
                  amount: Number(c.sales),
                  value: formatMoney(c.sales),
                }))}
              />
            </section>
            <section className={card} aria-labelledby="category-title">
              <h2 id="category-title" className="mb-4 font-display text-lg font-semibold">
                Sales by category
              </h2>
              <BarList
                color="var(--color-chart-sales)"
                rows={data.categories.map((c) => ({
                  key: c.id,
                  label: c.name,
                  sub: `${formatNumber(c.units)} units · ${formatMoney(c.gross_profit)} profit`,
                  amount: Number(c.sales),
                  value: formatMoney(c.sales),
                }))}
              />
            </section>
          </div>

          <ProductTable products={data.products} days={data.period.days} />
        </div>
      )}
    </>
  )
}

type SortKey = 'name' | 'units' | 'sales' | 'gross_profit' | 'stock' | 'days_left' | 'turnover'

const COLUMNS: { key: SortKey; label: string; numeric: boolean }[] = [
  { key: 'name', label: 'Product', numeric: false },
  { key: 'units', label: 'Units sold', numeric: true },
  { key: 'sales', label: 'Sales', numeric: true },
  { key: 'gross_profit', label: 'Gross profit', numeric: true },
  { key: 'stock', label: 'In stock', numeric: true },
  { key: 'days_left', label: 'Days left', numeric: true },
  { key: 'turnover', label: 'Turnover / yr', numeric: true },
]

/**
 * Every product, searchable and sortable in the browser: the API sends all
 * ~150 rows at once, so sorting needs no new request.
 */
function ProductTable({ products, days }: { products: ProductPerformance[]; days: number }) {
  const [search, setSearch] = useState('')
  const [sort, setSort] = useState<{ key: SortKey; desc: boolean }>({ key: 'sales', desc: true })

  const rows = useMemo(() => {
    const term = search.trim().toLowerCase()
    const value = (p: ProductPerformance) => {
      const v = p[sort.key]
      return typeof v === 'string' && sort.key !== 'name' ? Number(v) : v
    }
    return products
      .filter((p) => !term || p.name.toLowerCase().includes(term) || p.sku.toLowerCase().includes(term))
      .sort((a, b) => {
        const [x, y] = [value(a), value(b)]
        // Empty values (no sales, so no "days left") always go last
        if (x === null) return 1
        if (y === null) return -1
        const order = typeof x === 'string' ? x.localeCompare(String(y)) : x - (y as number)
        return sort.desc ? -order : order
      })
  }, [products, search, sort])

  function sortBy(key: SortKey) {
    // Same column: flip the direction. New column: biggest first (A→Z for names; fewest days left first)
    setSort((current) => (current.key === key ? { key, desc: !current.desc } : { key, desc: key !== 'name' && key !== 'days_left' }))
  }

  return (
    <section className="rounded-2xl border border-line bg-surface" aria-labelledby="products-title">
      <div className="flex flex-wrap items-end justify-between gap-3 p-5 pb-4">
        <div>
          <h2 id="products-title" className="font-display text-lg font-semibold">
            Products
          </h2>
          <p className="text-sm text-muted">
            Sales over the last {days} days. Days left and turnover use the last 30 days' selling speed.
          </p>
        </div>
        <SearchInput value={search} onChange={setSearch} placeholder="Search by name or SKU" label="Search products" />
      </div>
      <div className="overflow-x-auto">
        <table className={table}>
          <thead>
            <tr>
              {COLUMNS.map((column) => (
                <th
                  key={column.key}
                  className={`${th} ${column.numeric ? 'text-right' : ''}`}
                  aria-sort={sort.key === column.key ? (sort.desc ? 'descending' : 'ascending') : 'none'}
                >
                  <button type="button" onClick={() => sortBy(column.key)} className="inline-flex items-center gap-1 uppercase hover:text-ink">
                    {column.label}
                    {sort.key === column.key &&
                      (sort.desc ? <ArrowDown size={14} aria-hidden="true" /> : <ArrowUp size={14} aria-hidden="true" />)}
                  </button>
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {rows.map((p) => (
              <tr key={p.id} className={`${tr} ${p.is_active ? '' : 'opacity-60'}`}>
                <td className={td}>
                  <span className="inline-flex flex-wrap items-center gap-2">
                    <Link to={`/products/${p.id}`} className="font-medium hover:underline">
                      {p.name}
                    </Link>
                    {!p.is_active && <InactiveBadge />}
                  </span>
                  <div className="text-xs text-muted">{p.sku}</div>
                </td>
                <td className={`${td} text-right tabular-nums`}>{formatNumber(p.units)}</td>
                <td className={`${td} text-right tabular-nums`}>{formatMoney(p.sales)}</td>
                <td className={`${td} text-right tabular-nums`}>{formatMoney(p.gross_profit)}</td>
                <td className={`${td} text-right tabular-nums`}>{formatNumber(p.stock)}</td>
                <td className={`${td} text-right tabular-nums ${p.days_left !== null && p.days_left < 7 ? 'font-semibold text-warning' : ''}`}>
                  {p.days_left ?? '—'}
                </td>
                <td className={`${td} text-right tabular-nums`}>{p.turnover !== null ? `${p.turnover}×` : '—'}</td>
              </tr>
            ))}
          </tbody>
        </table>
        {rows.length === 0 && <p className="p-5 text-sm text-muted">No product matches “{search}”.</p>}
      </div>
    </section>
  )
}
