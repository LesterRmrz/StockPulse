import { useRealtime } from './realtime-context'

const labels = { connected: 'Live', connecting: 'Connecting…', offline: 'Offline' } as const

/** Whether real-time updates are flowing. Yellow = live (a brand "live indicator", docs/PLAN.md). */
export function LiveIndicator() {
  const { connection } = useRealtime()

  return (
    <span
      className={`inline-flex items-center gap-2 rounded-full border px-2.5 py-1 text-xs font-medium ${
        connection === 'offline' ? 'border-danger/40 text-danger' : 'border-line-strong text-muted'
      }`}
      title={connection === 'connected' ? 'Real-time updates are on' : undefined}
    >
      <span
        className={`size-2 rounded-full ${
          connection === 'connected' ? 'animate-pulse bg-accent' : connection === 'offline' ? 'bg-danger' : 'bg-line-strong'
        }`}
        aria-hidden="true"
      />
      {labels[connection]}
    </span>
  )
}
