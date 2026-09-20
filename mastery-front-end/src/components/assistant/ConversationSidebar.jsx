import { GripVertical, MessageSquareText, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { formatThreadTime } from './chatStorage'

export function ConversationSidebar({ threads, activeThreadId, canCreate = true, waitingForReply = false, onCreate, onSelect, onDelete, onReorder }) {
  const [draggedId, setDraggedId] = useState(null)

  const dropThread = (event, targetId) => {
    event.preventDefault()
    onReorder(draggedId, targetId)
    setDraggedId(null)
  }

  return (
    <aside className="flex min-h-0 max-h-36 flex-col overflow-hidden border-b border-slate-200 bg-slate-50/70 p-3 lg:max-h-none lg:h-full lg:border-b-0 lg:border-r">
      <div className="mb-3 flex shrink-0 items-center justify-between px-2">
        <p className="text-[11px] font-bold uppercase tracking-[0.14em] text-slate-400">Conversations</p>
        <button type="button" disabled={!canCreate} onClick={onCreate} aria-label="New chat" title={waitingForReply ? 'Wait for the current answer before starting a new chat' : canCreate ? 'New chat' : 'Send a message in the empty chat first'} className="grid h-8 w-8 place-items-center rounded-lg text-mint-500 transition hover:bg-rose-50 disabled:cursor-not-allowed disabled:opacity-40"><Plus size={17} /></button>
      </div>
      <div className="flex gap-2 overflow-x-auto pb-1 lg:block lg:flex-1 lg:space-y-1 lg:overflow-y-auto">
        {threads.map((thread) => {
          const active = thread.id === activeThreadId
          return (
            <div
              key={thread.id}
              draggable
              onDragStart={() => setDraggedId(thread.id)}
              onDragEnd={() => setDraggedId(null)}
              onDragOver={(event) => event.preventDefault()}
              onDrop={(event) => dropThread(event, thread.id)}
              className={`group flex min-w-60 items-stretch rounded-xl transition lg:w-full lg:min-w-0 ${active ? 'bg-white text-mint-500 shadow-sm ring-1 ring-slate-200' : 'text-slate-600 hover:bg-white'} ${draggedId === thread.id ? 'opacity-50' : ''}`}
            >
              <span title="Drag to reorder" className="grid w-7 shrink-0 cursor-grab place-items-center text-slate-300 active:cursor-grabbing"><GripVertical size={14} /></span>
              <button type="button" disabled={waitingForReply && !active} onClick={() => onSelect(thread.id)} className="min-w-0 flex-1 py-3 text-left disabled:cursor-not-allowed disabled:opacity-60">
                <span className="flex items-start gap-2.5">
                  <MessageSquareText size={15} className="mt-0.5 shrink-0" />
                  <span className="min-w-0">
                    <span className="block truncate text-xs font-bold">{thread.title}</span>
                    <span className="mt-1 block text-[10px] font-medium text-slate-400">{formatThreadTime(thread.updatedAt)}</span>
                  </span>
                </span>
              </button>
              <button type="button" onClick={() => onDelete(thread.id)} aria-label={`Delete ${thread.title}`} title="Delete conversation" className="mr-1 grid w-8 shrink-0 place-items-center rounded-lg text-slate-300 transition hover:bg-rose-50 hover:text-rose-700"><Trash2 size={14} /></button>
            </div>
          )
        })}
      </div>
    </aside>
  )
}
