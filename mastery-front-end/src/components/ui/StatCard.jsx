import { Panel } from './Panel'

const TONE_CLASSES = {
  mint: 'bg-rose-50 text-rose-700',
  rose: 'bg-rose-50 text-rose-700',
  violet: 'bg-violet-50 text-violet-700',
  amber: 'bg-amber-50 text-amber-600',
  blue: 'bg-blue-50 text-blue-600',
}

export function StatCard({ icon: Icon, label, value, hint, tone = 'mint' }) {
  return (
    <Panel className="p-5">
      <div className="flex items-center justify-between gap-4">
        <div className="min-w-0 text-left">
          <p className="text-xs font-medium text-slate-500">{label}</p>
          <p className="mt-1 text-2xl font-bold tracking-tight text-ink-950">{value}</p>
          {hint && <span className="mt-2 block text-[11px] font-semibold text-emerald-600">{hint}</span>}
        </div>
        <div className={`grid h-10 w-10 shrink-0 place-items-center rounded-xl ${TONE_CLASSES[tone] || TONE_CLASSES.mint}`}><Icon size={19} /></div>
      </div>
    </Panel>
  )
}
