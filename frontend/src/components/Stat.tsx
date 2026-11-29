/** One labelled number in a row of summary boxes (inside a <dl>). */
export function Stat({ label, value, highlight, small, warn }: { label: string; value: string; highlight?: boolean; small?: boolean; warn?: boolean }) {
  return (
    <div className="rounded-xl border border-line bg-surface p-4">
      <dt className="text-xs tracking-wide text-muted uppercase">{label}</dt>
      {/* title shows the full text on hover when a long name is cut off */}
      <dd
        title={value}
        className={`mt-1 truncate font-display font-semibold ${small ? 'text-base' : 'text-2xl'} ${highlight ? 'text-accent' : ''} ${warn ? 'text-warning' : ''}`}
      >
        {value}
      </dd>
    </div>
  )
}
