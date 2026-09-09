import { ChevronsDown, Plus } from 'lucide-react'
import { useEffect, useMemo, useRef, useState } from 'react'
import { sendChatMessage } from '../api/chat'
import { ChatComposer, ChatHeader, ChatMessage, ConversationSidebar, TypingIndicator } from '../components/assistant'
import { createId, createThread, loadChatState, moveThread, saveChatState, threadHasMessages } from '../components/assistant/chatStorage'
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
      <div className="animate-in">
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
    const emptyThread = threads.find((thread) => !threadHasMessages(thread))
    if (emptyThread) {
      setActiveThreadId(emptyThread.id)
      setInput('')
      setTyping(false)
      return
    }

    const thread = createThread(profile.firstName)
    setThreads((items) => [thread, ...items])
    setActiveThreadId(thread.id)
    setInput('')
    setTyping(false)
  }

  const selectThread = (threadId) => {
    setActiveThreadId(threadId)
    setTyping(false)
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

  const appendAssistant = (threadId, text, citation) => {
    setThreads((items) => items.map((thread) => thread.id === threadId ? {
      ...thread,
      updatedAt: new Date().toISOString(),
      messages: [...thread.messages, { id: createId(), role: 'assistant', text, citation }],
    } : thread))
  }

  const sendMessage = async (value = input) => {
    const text = value.trim()
    if (!text || typing || !activeThread) return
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

    try {
      const reply = await sendChatMessage(text, {
        thread_id: threadId,
        diploma_id: profile.diplomaId || undefined,
        group_id: profile.groupId || undefined,
        diploma: profile.diploma || undefined,
        group: profile.group || undefined,
      })
      setThreads((items) => items.map((thread) => thread.id === threadId ? {
        ...thread,
        updatedAt: new Date().toISOString(),
        messages: [...thread.messages, { id: createId(), role: 'assistant', text: reply.text, sources: reply.sources }],
      } : thread))
    } catch (failure) {
      appendAssistant(threadId, failure.message || 'Unable to reach the assistant.', failure.status ? `HTTP ${failure.status}` : 'Request failed')
    } finally {
      setTyping(false)
    }
  }

  const canStartChat = threads.every(threadHasMessages)

  return (
    <div className="animate-in flex h-[calc(100vh-136px)] flex-col overflow-hidden">
      <PageIntro eyebrow="Grounded learning support" title="Diploma Assistant" description={profile.diploma || profile.group ? `Answers stay inside ${[profile.diploma, profile.group].filter(Boolean).join(' · ')}.` : 'Ask questions about released learning materials for your assigned diploma and group.'} action={<button type="button" disabled={!canStartChat} onClick={startConversation} title={canStartChat ? 'Start a new chat' : 'Send a message in the empty chat first'} className="flex items-center gap-2 rounded-xl bg-mint-500 px-4 py-2.5 text-xs font-bold text-white transition hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50"><Plus size={15} />New chat</button>} />
      <Panel className="grid min-h-0 flex-1 overflow-hidden lg:grid-cols-[250px_minmax(0,1fr)]">
        <ConversationSidebar canCreate={canStartChat} threads={threads} activeThreadId={activeThreadId} onCreate={startConversation} onSelect={selectThread} onDelete={requestDeleteThread} onReorder={reorderThreads} />
        <section className="flex min-h-0 min-w-0 flex-col">
          <ChatHeader title={activeThread?.title} diploma={profile.diploma} group={profile.group} onDelete={activeThread ? () => requestDeleteThread(activeThread.id) : undefined} />
          <div className="relative min-h-0 flex-1">
            <div ref={scrollRef} onScroll={handleScroll} className="h-full overflow-y-auto bg-slate-50/45 px-4 py-6 sm:px-7">
              <div className="mx-auto max-w-3xl space-y-6">
                {activeThread?.messages.map((message) => <ChatMessage key={message.id} message={message} />)}
                {typing && <TypingIndicator />}
                {activeThread?.messages.length === 1 && suggestions.length > 0 && (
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
          <ChatComposer value={input} disabled={typing} onChange={setInput} onSend={() => sendMessage()} />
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
