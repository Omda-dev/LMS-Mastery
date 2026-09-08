const TONE_CLASSES = {
  slate: 'bg-slate-100 text-slate-600',
  mint: 'bg-emerald-50 text-emerald-700',
  violet: 'bg-violet-50 text-violet-700',
  amber: 'bg-amber-50 text-amber-700',
  rose: 'bg-rose-50 text-rose-700',
  blue: 'bg-blue-50 text-blue-700',
}

export function Pill({ children, tone = 'slate' }) {
  return (
    <span className={`inline-flex items-center rounded-full px-2.5 py-1 text-[10px] font-bold ${TONE_CLASSES[tone] || TONE_CLASSES.slate}`}>
      {children}
    </span>
  )
}
