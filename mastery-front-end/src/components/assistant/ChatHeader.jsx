import { Bot, ShieldCheck, Trash2 } from 'lucide-react'

export function ChatHeader({ title, diploma, group, onDelete }) {
  const scope = [diploma, group].filter(Boolean).join(' · ')
  return (
    <div className="flex shrink-0 items-center justify-between border-b border-slate-100 px-4 py-4 sm:px-5">
      <div className="flex min-w-0 items-center gap-3">
        <div className="relative grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-mint-500 text-white"><Bot size={20} /><span className="absolute -bottom-0.5 -right-0.5 h-3 w-3 rounded-full border-2 border-white bg-emerald-400" /></div>
        <div className="min-w-0">
          <p className="truncate text-sm font-bold text-ink-950">{title}</p>
          <p className="truncate text-[10px] font-semibold text-emerald-600">{scope || 'No diploma or group assigned yet'}</p>
        </div>
      </div>
      <div className="flex items-center gap-2">
        <div className="hidden items-center gap-1.5 rounded-lg bg-rose-50 px-2.5 py-1 text-[10px] font-bold text-mint-500 sm:flex"><ShieldCheck size={12} />Grounded mode</div>
        {onDelete && <button type="button" onClick={onDelete} aria-label="Delete current conversation" title="Delete current conversation" className="grid h-9 w-9 place-items-center rounded-lg border border-rose-100 text-rose-700 transition hover:bg-rose-50"><Trash2 size={15} /></button>}
      </div>
    </div>
  )
}
