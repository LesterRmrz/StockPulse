import { useState } from 'react'
import { Play, Square } from 'lucide-react'
import { useAuth } from '../../auth/auth-context'
import { useControlSimulator, useSimulator, type SimulatorSpeed, type SimulatorStatus } from '../../api/simulator'
import { Button } from '../../components/Button'
import { PageHeader } from '../../components/PageHeader'
import { Stat } from '../../components/Stat'
import { EmptyState, ErrorState, Loading } from '../../components/States'
import { errorMessage } from '../../lib/api'
import { formatNumber } from '../../lib/format'
import { useRealtime } from '../../realtime/realtime-context'
import { LiveIndicator } from '../../realtime/LiveIndicator'
import { ActivityFeed } from './ActivityFeed'

const SPEEDS: { value: SimulatorSpeed; label: string; perMinute: number }[] = [
  { value: 'slow', label: 'Slow', perMinute: 6 },
  { value: 'normal', label: 'Normal', perMinute: 20 },
  { value: 'fast', label: 'Fast', perMinute: 60 },
]

const clock = new Intl.DateTimeFormat(undefined, { hour: '2-digit', minute: '2-digit' })

/**
 * /simulator: start and stop pretend customers, and watch everything that
 * happens in the shop as it happens (orders, deliveries, stock moves, alerts),
 * whoever caused it.
 */
export function SimulatorPage() {
  const { data: status, isPending, isError, error, refetch } = useSimulator()
  const { activity, connection } = useRealtime()

  return (
    <>
      <PageHeader
        title="Order simulator"
        subtitle="Pretend customers placing orders through the same code a person uses. Stock, orders and alerts update live."
      />

      {isPending ? <Loading /> : isError ? <ErrorState error={error} onRetry={() => void refetch()} /> : <Controls status={status} />}

      <div className="mt-10 mb-3 flex flex-wrap items-center justify-between gap-3">
        <h2 className="font-display text-xl font-semibold">Live activity</h2>
        <LiveIndicator />
      </div>
      {connection === 'offline' && (
        <p role="alert" className="mb-3 rounded-lg border border-danger/40 bg-danger/10 px-4 py-3 text-sm text-danger">
          Can't reach the real-time server, so this list isn't updating. Is the <code>reverb</code> container running?
        </p>
      )}
      {activity.length > 0 ? (
        <ActivityFeed items={activity} />
      ) : (
        <div className="rounded-xl border border-line bg-surface">
          <EmptyState title="Nothing yet">
            Start the simulator, or place an order, receive a delivery or adjust stock in another tab: it shows up here the moment it happens.
          </EmptyState>
        </div>
      )}
    </>
  )
}

function Controls({ status }: { status: SimulatorStatus }) {
  const { user } = useAuth()
  const control = useControlSimulator()
  // The speed picked in the buttons. Starts as the server's current speed.
  const [speed, setSpeed] = useState<SimulatorSpeed>(status.speed)
  const canControl = user?.can.control_simulator ?? false

  const start = (newSpeed: SimulatorSpeed) => control.mutate({ running: true, speed: newSpeed })

  function pickSpeed(newSpeed: SimulatorSpeed) {
    setSpeed(newSpeed)
    // Already running: switch speed right away (this restarts its 30-minute timer)
    if (status.running && newSpeed !== status.speed) start(newSpeed)
  }

  return (
    <section aria-label="Simulator controls" className="rounded-2xl border border-line bg-surface p-5">
      <div className="flex flex-wrap items-center gap-x-6 gap-y-4">
        <div className="flex items-center gap-3">
          <span
            className={`size-3 rounded-full ${status.running ? 'animate-pulse bg-accent' : 'bg-line-strong'}`}
            aria-hidden="true"
          />
          <div>
            <p className="font-display text-lg font-semibold">{status.running ? 'Running' : 'Stopped'}</p>
            <p className="text-xs text-muted">
              {status.running && status.stops_at
                ? `Stops by itself at ${clock.format(new Date(status.stops_at))}`
                : 'Runs for up to 30 minutes once started'}
            </p>
          </div>
        </div>

        {canControl ? (
          <div className="ml-auto flex flex-wrap items-center gap-3">
            <div role="radiogroup" aria-label="Speed" className="flex rounded-lg border border-line-strong p-1">
              {SPEEDS.map((option) => (
                <button
                  key={option.value}
                  type="button"
                  role="radio"
                  aria-checked={speed === option.value}
                  disabled={control.isPending}
                  onClick={() => pickSpeed(option.value)}
                  className={`rounded-md px-3 py-1.5 text-sm transition-colors ${
                    speed === option.value ? 'bg-surface-2 font-semibold text-ink' : 'text-muted hover:text-ink'
                  }`}
                >
                  {option.label} <span className="text-xs text-muted">{option.perMinute}/min</span>
                </button>
              ))}
            </div>
            {status.running ? (
              <Button variant="danger" disabled={control.isPending} onClick={() => control.mutate({ running: false })}>
                <Square size={16} aria-hidden="true" />
                Stop
              </Button>
            ) : (
              <Button variant="primary" disabled={control.isPending} onClick={() => start(speed)}>
                <Play size={16} aria-hidden="true" />
                {control.isPending ? 'Starting…' : 'Start'}
              </Button>
            )}
          </div>
        ) : (
          <p className="ml-auto text-sm text-muted">Managers and admins can start and stop the simulator.</p>
        )}
      </div>

      {control.isError && (
        <p role="alert" className="mt-4 text-sm text-danger">
          {errorMessage(control.error)}
        </p>
      )}

      <dl className="mt-5 grid grid-cols-2 gap-3 md:grid-cols-4">
        <Stat label="Orders placed" value={formatNumber(status.orders_placed)} highlight={status.running} />
        <Stat label="Lost sales" value={formatNumber(status.lost_sales)} warn={status.lost_sales > 0} />
        <Stat label="Speed" value={`${status.orders_per_minute} / min`} />
        <Stat label="Started" value={status.started_at ? clock.format(new Date(status.started_at)) : '—'} />
      </dl>
      <p className="mt-3 text-xs text-muted">
        Since the last start. A lost sale is a customer who found nothing they wanted in stock: restock with a purchase order.
      </p>
    </section>
  )
}
