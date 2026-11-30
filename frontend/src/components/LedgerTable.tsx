import { Link } from 'react-router-dom'
import { formatChange, formatDateTime, formatNumber } from '../lib/format'
import { MOVEMENT_LABELS } from '../lib/movements'
import type { StockMovement } from '../lib/types'
import { EmptyState } from './States'
import { table, TableCard, td, th, tr } from './Table'

/**
 * The stock_movements rows one order or purchase order caused, so you can see
 * exactly what it did to stock: "Sale −2", later "Return +2".
 */
export function LedgerTable({ movements, empty }: { movements: StockMovement[]; empty: string }) {
  return (
    <TableCard>
      {movements.length === 0 ? (
        <EmptyState title="No stock movements">{empty}</EmptyState>
      ) : (
        <table className={table}>
          <thead>
            <tr>
              <th className={th}>When</th>
              <th className={th}>Type</th>
              <th className={th}>Product</th>
              <th className={th}>Warehouse</th>
              <th className={`${th} text-right`}>Change</th>
              <th className={`${th} text-right`}>After</th>
              <th className={th}>By / note</th>
            </tr>
          </thead>
          <tbody>
            {movements.map((movement) => (
              <tr key={movement.id} className={tr}>
                <td className={`${td} whitespace-nowrap text-muted`}>{formatDateTime(movement.created_at)}</td>
                <td className={td}>{MOVEMENT_LABELS[movement.type]}</td>
                <td className={td}>
                  {movement.product && (
                    <Link to={`/products/${movement.product.id}`} className="hover:text-accent">
                      {movement.product.name}
                    </Link>
                  )}
                </td>
                <td className={td}>{movement.warehouse?.code}</td>
                <td className={`${td} text-right font-medium ${movement.quantity_change > 0 ? 'text-success' : 'text-danger'}`}>
                  {formatChange(movement.quantity_change)}
                </td>
                <td className={`${td} text-right`}>{formatNumber(movement.quantity_after)}</td>
                <td className={`${td} text-muted`}>{[movement.user, movement.note].filter(Boolean).join(' · ') || '—'}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </TableCard>
  )
}
