import { Link } from 'react-router-dom'
import type { Kpis } from '../../api/analytics'
import { KpiTile } from '../../components/charts/KpiTile'
import { formatMoneyCompact, percentChange } from '../../components/charts/chartFormat'
import { formatMoney, formatNumber } from '../../lib/format'

/**
 * The headline numbers. Sales is the hero (the one number the page leads with);
 * the rest compare with the previous period of the same length.
 */
export function KpiRow({ kpis, days }: { kpis: Kpis; days: number }) {
  const { sales, gross_profit, margin, orders, average_order, stock_value, turnover, needs_attention } = kpis
  const attention = needs_attention.low + needs_attention.critical + needs_attention.out

  return (
    <dl className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
      <KpiTile
        hero
        label={`Sales, last ${days} days`}
        value={formatMoney(sales.value)}
        change={percentChange(Number(sales.value), Number(sales.previous))}
        hint="Item sales, without shipping. Cancelled and refunded orders are left out."
      />
      <KpiTile
        label="Gross profit"
        value={formatMoneyCompact(gross_profit.value)}
        change={percentChange(Number(gross_profit.value), Number(gross_profit.previous))}
        hint={margin.value !== null ? `${margin.value}% margin` : undefined}
      />
      <KpiTile
        label="Orders"
        value={formatNumber(orders.value)}
        change={percentChange(orders.value, orders.previous)}
        hint={average_order.value ? `${formatMoney(average_order.value)} per order` : undefined}
      />
      <KpiTile
        label="Stock value"
        value={formatMoneyCompact(stock_value.value)}
        hint={turnover.value !== null ? `Turns over ${turnover.value}× a year` : 'At cost price'}
      />
      <KpiTile
        label="Needs reordering"
        value={formatNumber(attention)}
        hint={
          <Link to="/inventory?status=attention" className="hover:text-ink hover:underline">
            {needs_attention.out} out · {needs_attention.critical} critical · {needs_attention.low} low
          </Link>
        }
      />
    </dl>
  )
}
