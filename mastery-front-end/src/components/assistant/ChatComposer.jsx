import { Send } from 'lucide-react'

export function ChatComposer({ value, disabled, onChange, onSend }) {
  const handleKeyDown = (event) => {
    if (event.key === 'Enter' && !event.shiftKey) {
      event.preventDefault()
      onSend()
    }
  }

  return (
    <div className="shrink-0 border-t border-slate-100 bg-white p-4 sm:p-5">
      <div className="mx-auto max-w-3xl">
        <div className="flex items-end gap-2 rounded-2xl border border-slate-200 bg-white p-2 shadow-sm transition focus-within:border-mint-400 focus-within:ring-4 focus-within:ring-rose-500/5">
          <textarea rows={1} value={value} onChange={(event) => onChange(event.target.value)} onKeyDown={handleKeyDown} placeholder="Ask anything about your learning..." className="max-h-28 min-h-10 flex-1 resize-none px-3 py-2 text-sm outline-none placeholder:text-slate-400" />
          <button onClick={onSend} disabled={!value.trim() || disabled} className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-mint-500 text-white transition hover:opacity-90 disabled:cursor-not-allowed disabled:bg-slate-200"><Send size={17} /></button>
        </div>
      </div>
    </div>
  )
}
