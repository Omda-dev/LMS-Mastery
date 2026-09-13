import { Bot, Copy, FileText, ThumbsDown, ThumbsUp, UserRound } from 'lucide-react'
import { useState } from 'react'
import { MaterialPreview } from './MaterialPreview'

const isHtml = (str) => typeof str === 'string' && /<[a-z][\s\S]*>/i.test(str)

export function ChatMessage({ message }) {
  const isUser = message.role === 'user'
  const copyMessage = () => navigator.clipboard?.writeText(message.text || '')
  const hasHtml = !isUser && isHtml(message.text)
  const [preview, setPreview] = useState(null)

  return (
    <div className={`flex gap-3 ${isUser ? 'justify-end' : ''}`}>
      {!isUser && (
        <div className="grid h-8 w-8 shrink-0 place-items-center rounded-lg bg-mint-500 text-white">
          <Bot size={16} />
        </div>
      )}
      <div className={`max-w-[85%] ${isUser ? 'order-first' : ''}`}>
        {hasHtml ? (
          <div
            dir="auto"
            className="chat-html-content rounded-2xl rounded-tl-md border border-slate-200 bg-white p-4 text-sm text-slate-700 shadow-sm leading-relaxed"
            dangerouslySetInnerHTML={{ __html: message.text }}
          />
        ) : (
          <div
            dir="auto"
            className={`rounded-2xl px-4 py-3 text-sm leading-6 whitespace-pre-wrap ${
              isUser
                ? 'rounded-tr-md bg-ink-900 text-white'
                : 'rounded-tl-md border border-slate-200 bg-white text-slate-600 shadow-sm'
            }`}
          >
            {message.text}
          </div>
        )}

        {!!message.sources?.length && (
          <div className="mt-2 flex flex-wrap gap-2">
            {message.sources.map((source) => (
              <button
                key={source.id || source.url}
                onClick={() => setPreview(source)}
                title="Open material"
                className="flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-[10px] font-semibold text-slate-500 transition hover:border-mint-400 hover:text-mint-500"
              >
                <FileText size={12} />
                {source.title || 'Open material'}
              </button>
            ))}
          </div>
        )}
        {!isUser && (
          <div className="mt-1.5 flex items-center gap-1 text-slate-400">
            <button onClick={copyMessage} aria-label="Copy response" className="rounded p-1 hover:bg-slate-100 hover:text-slate-600">
              <Copy size={13} />
            </button>
            <button aria-label="Helpful response" className="rounded p-1 hover:bg-slate-100 hover:text-slate-600">
              <ThumbsUp size={13} />
            </button>
            <button aria-label="Unhelpful response" className="rounded p-1 hover:bg-slate-100 hover:text-slate-600">
              <ThumbsDown size={13} />
            </button>
          </div>
        )}
      </div>
      {isUser && (
        <div className="grid h-8 w-8 shrink-0 place-items-center rounded-lg bg-slate-200 text-slate-600">
          <UserRound size={15} />
        </div>
      )}
      {preview && <MaterialPreview source={preview} onClose={() => setPreview(null)} />}
    </div>
  )
}
