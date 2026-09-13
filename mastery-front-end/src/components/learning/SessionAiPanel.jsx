import { Bot, Loader2, Send, UserRound } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { askSessionAi, sessionAiErrorMessage } from '../../api/learningPath'
import { htmlToText } from './htmlToText'

const MAX_MESSAGE_LENGTH = 1000

const newThreadId = () => (
  globalThis.crypto?.randomUUID?.() ?? `thread-${Date.now()}-${Math.random().toString(16).slice(2)}`
)

function Bubble({ role, text }) {
  const isUser = role === 'user'
  return (
    <div className={`flex gap-2 ${isUser ? 'justify-end' : ''}`}>
      {!isUser && (
        <div className="grid h-7 w-7 shrink-0 place-items-center rounded-lg bg-teal-50 text-teal-600">
          <Bot size={14} />
        </div>
      )}
      {/* Rendered as text, never as HTML: an assistant answer is untrusted
          content and must not be able to inject markup. */}
      <p
        dir="auto"
        className={`max-w-[80%] whitespace-pre-wrap rounded-xl px-3 py-2 text-xs leading-5 ${
          isUser ? 'bg-ink-900 text-white' : 'bg-slate-50 text-slate-700'
        }`}
      >
        {text}
      </p>
      {isUser && (
        <div className="grid h-7 w-7 shrink-0 place-items-center rounded-lg bg-slate-100 text-slate-500">
          <UserRound size={14} />
        </div>
      )}
    </div>
  )
}

/**
 * The session-scoped assistant. Every question carries the group and session in
 * its route, and the backend authorises membership, release state and
 * checkpoint before the model is reached — this panel enforces nothing itself.
 */
export function SessionAiPanel({ groupId, session }) {
  const [messages, setMessages] = useState([])
  const [draft, setDraft] = useState('')
  const [asking, setAsking] = useState(false)
  const [error, setError] = useState('')
  // The response never echoes a thread id, so the conversation only keeps its
  // memory if the same one is sent each time.
  const threadId = useRef(newThreadId())
  const inFlight = useRef(false)
  const endRef = useRef(null)

  useEffect(() => { endRef.current?.scrollIntoView({ block: 'nearest' }) }, [messages, asking])

  const ask = async (event) => {
    event.preventDefault()
    const message = draft.trim()
    if (!message || inFlight.current) return

    inFlight.current = true
    setMessages((current) => [...current, { role: 'user', text: message }])
    setDraft('')
    setAsking(true)
    setError('')

    try {
      const result = await askSessionAi(groupId, session.id, { message, threadId: threadId.current })
      // The assistant replies in HTML; only its text is shown.
      setMessages((current) => [...current, {
        role: 'assistant',
        text: htmlToText(result.answer) || (result.refused
          ? 'That question is outside this session’s material.'
          : 'No answer came back for that question.'),
      }])
    } catch (failure) {
      setError(sessionAiErrorMessage(failure))
    } finally {
      inFlight.current = false
      setAsking(false)
    }
  }

  return (
    <div className="rounded-xl border border-slate-200">
      <div className="flex items-center gap-2 border-b border-slate-100 px-4 py-2.5">
        <Bot size={14} className="text-teal-600" />
        <p className="text-xs font-bold text-ink-950">Ask about this session</p>
      </div>

      <div className="max-h-56 space-y-3 overflow-y-auto px-4 py-3">
        {messages.length === 0 && !asking && (
          <p className="py-4 text-center text-[11px] font-semibold text-slate-400">
            Ask anything about this session&apos;s material.
          </p>
        )}
        {messages.map((message, index) => <Bubble key={index} role={message.role} text={message.text} />)}
        {asking && (
          <div className="flex items-center gap-2 text-[11px] font-semibold text-slate-400">
            <Loader2 size={13} className="animate-spin" /> Thinking…
          </div>
        )}
        <div ref={endRef} />
      </div>

      {error && (
        <p className="mx-4 mb-3 rounded-lg bg-rose-50 px-3 py-2 text-[11px] font-semibold text-rose-700">{error}</p>
      )}

      <form onSubmit={ask} className="flex gap-2 border-t border-slate-100 p-3">
        <input
          value={draft}
          maxLength={MAX_MESSAGE_LENGTH}
          disabled={asking}
          onChange={(event) => { setDraft(event.target.value); setError('') }}
          placeholder="Ask a question…"
          className="h-9 flex-1 rounded-lg border border-slate-200 bg-white px-3 text-xs outline-none focus:border-slate-400 disabled:opacity-60"
        />
        <button
          type="submit"
          disabled={asking || !draft.trim()}
          className="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-ink-900 text-white disabled:opacity-40"
          aria-label="Send question"
        >
          {asking ? <Loader2 size={14} className="animate-spin" /> : <Send size={14} />}
        </button>
      </form>
    </div>
  )
}
