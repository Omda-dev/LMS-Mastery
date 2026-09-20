const STORAGE_PREFIX = 'mastery.assistant.chats'

const storageKey = (userKey) => `${STORAGE_PREFIX}.${String(userKey || 'guest').toLowerCase()}`

export const createId = () => globalThis.crypto?.randomUUID?.() || `${Date.now()}-${Math.random().toString(16).slice(2)}`

export function createWelcomeMessage(firstName = '') {
  return {
    id: createId(),
    role: 'assistant',
    text: firstName
      ? `Hi ${firstName}! Ask about your released course material or your study plan.`
      : 'Ask about your released course material or your study plan.',
  }
}

export function createThread(firstName = '') {
  const now = new Date().toISOString()
  return {
    id: createId(),
    title: 'New conversation',
    updatedAt: now,
    messages: [createWelcomeMessage(firstName)],
  }
}

export function threadHasMessages(thread) {
  return Boolean(thread?.messages?.some((message) => message.role === 'user' && String(message.text || '').trim()))
}

export function loadChatState(userKey, firstName) {
  try {
    const parsed = JSON.parse(localStorage.getItem(storageKey(userKey)) || 'null')
    const threads = Array.isArray(parsed?.threads)
      ? parsed.threads.filter((thread) => thread?.id && Array.isArray(thread.messages))
      : []
    let keptEmpty = false
    const limited = threads.filter((thread) => {
      if (threadHasMessages(thread)) return true
      if (keptEmpty) return false
      keptEmpty = true
      return true
    })
    if (limited.length) {
      const activeThreadId = limited.some((thread) => thread.id === parsed.activeThreadId)
        ? parsed.activeThreadId
        : limited[0].id
      return { threads: limited, activeThreadId }
    }
  } catch {
    // A corrupt local value is replaced with a safe new conversation.
  }

  const thread = createThread(firstName)
  return { threads: [thread], activeThreadId: thread.id }
}

export function saveChatState(userKey, threads, activeThreadId) {
  try {
    localStorage.setItem(storageKey(userKey), JSON.stringify({ threads, activeThreadId }))
  } catch {
    // The chat remains usable in memory if browser storage is unavailable.
  }
}

export function moveThread(threads, sourceId, targetId) {
  if (!sourceId || !targetId || sourceId === targetId) return threads
  const sourceIndex = threads.findIndex((thread) => thread.id === sourceId)
  const targetIndex = threads.findIndex((thread) => thread.id === targetId)
  if (sourceIndex < 0 || targetIndex < 0) return threads

  const reordered = [...threads]
  const [source] = reordered.splice(sourceIndex, 1)
  reordered.splice(targetIndex, 0, source)
  return reordered
}

export function formatThreadTime(value) {
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return 'Saved locally'
  const elapsedMinutes = Math.floor((Date.now() - date.getTime()) / 60000)
  if (elapsedMinutes < 1) return 'Just now'
  if (elapsedMinutes < 60) return `${elapsedMinutes} min ago`
  if (elapsedMinutes < 1440) return `${Math.floor(elapsedMinutes / 60)} hr ago`
  return date.toLocaleDateString(undefined, { month: 'short', day: 'numeric' })
}

/**
 * Appends a message straight into stored state, without going through React.
 *
 * A reply can arrive after the student has left the assistant page. The page is
 * gone by then, so setting component state does nothing and the answer is lost.
 * Writing through to storage means it is simply there when they come back.
 *
 * Returns true when the thread was found and written.
 */
export function appendStoredMessage(userKey, threadId, message) {
  try {
    const parsed = JSON.parse(localStorage.getItem(storageKey(userKey)) || 'null')
    if (!Array.isArray(parsed?.threads)) return false

    let found = false
    const threads = parsed.threads.map((thread) => {
      if (thread?.id !== threadId) return thread
      found = true
      return {
        ...thread,
        updatedAt: new Date().toISOString(),
        messages: [...(thread.messages || []), message],
      }
    })

    if (!found) return false
    localStorage.setItem(storageKey(userKey), JSON.stringify({ ...parsed, threads }))
    return true
  } catch {
    // Storage being unavailable is not worth failing a reply over.
    return false
  }
}

// Threads with a request still in flight. Module-level so it outlives the page:
// leaving and coming back should still show the assistant as thinking.
const pendingThreads = new Set()
const pendingListeners = new Set()

const notifyPending = () => pendingListeners.forEach((listener) => listener())

export const markThreadPending = (threadId) => { pendingThreads.add(threadId); notifyPending() }
export const clearThreadPending = (threadId) => { pendingThreads.delete(threadId); notifyPending() }
export const isThreadPending = (threadId) => pendingThreads.has(threadId)
export const hasPendingChat = () => pendingThreads.size > 0

export function subscribePending(listener) {
  pendingListeners.add(listener)
  return () => pendingListeners.delete(listener)
}
