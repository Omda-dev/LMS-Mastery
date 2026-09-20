import { ChevronsDown } from 'lucide-react'
import { useEffect, useMemo, useRef, useState } from 'react'
import { sendChatMessage } from '../api/chat'
import { ChatComposer, ChatHeader, ChatMessage, ConversationSidebar, TypingIndicator } from '../components/assistant'
import {
  appendStoredMessage,
  clearThreadPending,
  createId,
  createThread,
  isThreadPending,
  hasPendingChat,
  loadChatState,
  markThreadPending,
  moveThread,
  saveChatState,
  subscribePending,
  threadHasMessages,
} from '../components/assistant/chatStorage'
import { Modal, PageIntro, Panel } from '../components/ui'
import { canUseAssistant } from '../context/roleNavigation'
import { useUser } from '../context/UserContext'

const suggestions = [
  'What is photosynthesis?',
  'Explain today’s lesson in a simple way with a practical example.',
  'What programming topics should I revise based on my current progress?',
  'Help me understand the difference between two programming concepts with code examples.',
]

export default function Assistant() {
  const { profile, activeRole } = useUser()
  if (!canUseAssistant(activeRole, profile)) {
    return (
      <div className="animate-in px-4 py-6 sm:px-6 lg:px-8">
        <PageIntro
          eyebrow="Diploma Assistant"
          title="Assignment required"
          description="You need to be placed on a diploma and group before you can use the Diploma Assistant. Ask your Academic Administrator to assign you."
        />
      </div>
    )
  }
  const userKey = profile.email || profile.name || 'student'
  const initialState = useMemo(() => loadChatState(userKey, profile.firstName), [userKey, profile.firstName])
  const [threads, setThreads] = useState(initialState.threads)
  const [activeThreadId, setActiveThreadId] = useState(initialState.activeThreadId)
  const [input, setInput] = useState('')
  const [typing, setTyping] = useState(false)
  const [replyPending, setReplyPending] = useState(() => hasPendingChat())
  const [threadPendingDeletion, setThreadPendingDeletion] = useState(null)
  const [showScrollDown, setShowScrollDown] = useState(false)
  const scrollRef = useRef(null)
  const stickToBottomRef = useRef(true)
  const activeThread = threads.find((thread) => thread.id === activeThreadId) ?? threads[0]

  const scrollToBottom = (behavior = 'smooth') => {
    const el = scrollRef.current
    if (el) el.scrollTo({ top: el.scrollHeight, behavior })
  }

  const handleScroll = () => {
    const el = scrollRef.current
    if (!el) return
    const nearBottom = el.scrollHeight - el.scrollTop - el.clientHeight < 120
    stickToBottomRef.current = nearBottom
    setShowScrollDown(!nearBottom)
  }

  useEffect(() => {
    saveChatState(userKey, threads, activeThreadId)
  }, [activeThreadId, threads, userKey])

  // Coming back to a conversation whose answer arrived while the page was gone:
  // storage already holds it, so the threads are re-read once on mount. Also
  // restores the thinking indicator for a request still in flight.
  useEffect(() => {
    const restored = loadChatState(userKey, profile.firstName)
    setThreads(restored.threads)
    setTyping(isThreadPending(restored.activeThreadId))
    setReplyPending(hasPendingChat())
    // Mount only: re-running would overwrite what the student is typing into.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  useEffect(() => {
    const syncPending = () => {
      setReplyPending(hasPendingChat())
      setTyping(isThreadPending(activeThreadId))
    }
    syncPending()
    return subscribePending(syncPending)
  }, [activeThreadId])

  // Switching conversations jumps straight to the latest message.
  useEffect(() => {
    stickToBottomRef.current = true
    setShowScrollDown(false)
    const frame = requestAnimationFrame(() => scrollToBottom('auto'))
    return () => cancelAnimationFrame(frame)
  }, [activeThreadId])

  // New messages / typing only pull the view down when already at the bottom.
  useEffect(() => {
    if (stickToBottomRef.current) scrollToBottom('smooth')
  }, [activeThread?.messages, typing])

  const startConversation = () => {
    if (replyPending) return
    const emptyThread = threads.find((thread) => !threadHasMessages(thread))
    if (emptyThread) {
      setActiveThreadId(emptyThread.id)
      setInput('')
      setTyping(isThreadPending(emptyThread.id))
      return
    }

    const thread = createThread(profile.firstName)
    setThreads((items) => [thread, ...items])
    setActiveThreadId(thread.id)
    setInput('')
    setTyping(false)
  }

  const selectThread = (threadId) => {
    if (replyPending && threadId !== activeThreadId) return
    setActiveThreadId(threadId)
    setTyping(isThreadPending(threadId))
  }

  const requestDeleteThread = (threadId) => {
    const thread = threads.find((item) => item.id === threadId)
    if (thread) setThreadPendingDeletion(thread)
  }

  const deleteThread = () => {
    const threadId = threadPendingDeletion?.id
    if (!threadId) return

    const remaining = threads.filter((item) => item.id !== threadId)
    if (!remaining.length) {
      const replacement = createThread(profile.firstName)
      setThreads([replacement])
      setActiveThreadId(replacement.id)
    } else {
      setThreads(remaining)
      if (activeThreadId === threadId) setActiveThreadId(remaining[0].id)
    }
    setInput('')
    setTyping(false)
    setThreadPendingDeletion(null)
  }

  const reorderThreads = (sourceId, targetId) => {
    setThreads((items) => moveThread(items, sourceId, targetId))
  }

  // Every assistant reply is recorded in both places: component state for the
  // page that is open, and storage for the one that is not. A reply can land
  // after the student has navigated away, and then only the storage write
  // survives — it is waiting for them when they come back.
  const recordReply = (threadId, message) => {
    appendStoredMessage(userKey, threadId, message)
    setThreads((items) => items.map((thread) => thread.id === threadId ? {
      ...thread,
      updatedAt: new Date().toISOString(),
      messages: [...thread.messages, message],
    } : thread))
  }

  const appendAssistant = (threadId, text, citation) => {
    recordReply(threadId, { id: createId(), role: 'assistant', text, citation })
  }

  const sendMessage = async (value = input) => {
    const text = value.trim()
    if (!text || typing || replyPending || !activeThread) return
    stickToBottomRef.current = true

    const threadId = activeThread.id
    const userMessage = { id: createId(), role: 'user', text }
    const now = new Date().toISOString()
    setThreads((items) => items.map((thread) => thread.id === threadId ? {
      ...thread,
      title: thread.title === 'New conversation' ? text.slice(0, 34) : thread.title,
      updatedAt: now,
      messages: [...thread.messages, userMessage],
    } : thread))
    setInput('')
    setTyping(true)
    // Recorded outside the component so leaving the page does not lose the fact
    // that an answer is still on its way.
    markThreadPending(threadId)

    try {
      const reply = await sendChatMessage(text, {
        thread_id: threadId,
      })
      recordReply(threadId, { id: createId(), role: 'assistant', text: reply.text, sources: reply.sources })
    } catch (failure) {
      appendAssistant(threadId, failure.message || 'Unable to reach the assistant.', failure.status ? `HTTP ${failure.status}` : 'Request failed')
    } finally {
      clearThreadPending(threadId)
      setTyping(false)
    }
  }

  const canStartChat = !replyPending && threads.every(threadHasMessages)

  return (
    <div className="flex h-full min-h-0 flex-1 flex-col overflow-hidden">
      <Panel className="grid min-h-0 flex-1 overflow-hidden rounded-none border-0 shadow-none max-lg:grid-rows-[auto_minmax(0,1fr)] lg:grid-cols-[250px_minmax(0,1fr)]">
        <ConversationSidebar canCreate={canStartChat} waitingForReply={replyPending} threads={threads} activeThreadId={activeThreadId} onCreate={startConversation} onSelect={selectThread} onDelete={requestDeleteThread} onReorder={reorderThreads} />
        <section className="flex min-h-0 min-w-0 flex-col overflow-hidden">
          <ChatHeader title={activeThread?.title} diploma={profile.diploma} group={profile.group} onDelete={activeThread ? () => requestDeleteThread(activeThread.id) : undefined} />
          <div className="relative min-h-0 flex-1 overflow-hidden">
            <div ref={scrollRef} onScroll={handleScroll} className="absolute inset-0 overflow-y-auto overscroll-y-contain bg-slate-50/45 px-4 py-6 sm:px-7">
              <div className="mx-auto max-w-3xl space-y-6">
                {activeThread?.messages.map((message) => <ChatMessage key={message.id} message={message} />)}
                {typing && <TypingIndicator />}
                {activeThread?.messages.length === 1 && suggestions.length > 0 && !replyPending && (
                  <div className="pt-2">
                    <p className="mb-3 text-center text-[11px] font-bold uppercase tracking-[0.16em] text-slate-400">Try asking</p>
                    <div className="grid gap-2 sm:grid-cols-2">{suggestions.map((text) => <button key={text} onClick={() => sendMessage(text)} className="rounded-xl border border-slate-200 bg-white p-3 text-left text-xs font-semibold text-slate-600 transition hover:border-mint-400 hover:text-mint-500">{text}</button>)}</div>
                  </div>
                )}
              </div>
            </div>
            {showScrollDown && (
              <button type="button" onClick={() => scrollToBottom('smooth')} aria-label="Jump to latest message" title="Jump to latest message" className="absolute bottom-4 right-4 z-10 grid h-10 w-10 place-items-center rounded-full border border-slate-200 bg-white text-mint-500 shadow-lg transition hover:bg-mint-500 hover:text-white">
                <ChevronsDown size={18} />
              </button>
            )}
          </div>
          <ChatComposer value={input} disabled={typing || replyPending} onChange={setInput} onSend={() => sendMessage()} />
        </section>
      </Panel>
      {threadPendingDeletion && <Modal title="Delete conversation" onClose={() => setThreadPendingDeletion(null)}>
        <div className="space-y-4">
          <div className="rounded-xl border border-rose-100 bg-rose-50 px-3 py-3">
            <p className="text-sm font-bold text-ink-950">{threadPendingDeletion.title}</p>
            <p className="mt-1 text-xs leading-5 text-slate-600">This deletes the conversation saved on this device. It cannot be undone.</p>
          </div>
          <div className="flex justify-end gap-2">
            <button type="button" onClick={() => setThreadPendingDeletion(null)} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700">Cancel</button>
            <button type="button" onClick={deleteThread} className="rounded-xl bg-rose-700 px-4 py-2.5 text-xs font-bold text-white hover:bg-rose-800">Delete conversation</button>
          </div>
        </div>
      </Modal>}
    </div>
  )
}
