import { apiRequest } from './http'
import { unwrapData, unwrapItems } from './unwrap'

// Student side of the group-isolated learning path.
//
// Every path carries the group id, and these helpers double as SWR cache keys:
// that is what stops one group's sessions from ever being rendered under
// another group's name. Never key this data by session id alone.

export const learningPathPath = (groupId) =>
  groupId ? `/api/student/groups/${groupId}/learning-path` : null

export const getStudentGroups = async () =>
  unwrapItems(await apiRequest('/api/student/groups'))

/**
 * Returns { group_id, total_sessions, released_sessions, completed_sessions,
 * progress_percentage, sessions: [...] }.
 *
 * Each session is flat — `availability` is the string 'available' | 'locked',
 * not a nested access object, and there is no title: course_sessions only has a
 * `sequence`. `video` is present only when the backend has authorised it.
 */
export const getLearningPath = async (groupId) => {
  const data = unwrapData(await apiRequest(learningPathPath(groupId)))
  return {
    groupId: data?.group_id ?? groupId,
    totalSessions: Number(data?.total_sessions) || 0,
    releasedSessions: Number(data?.released_sessions) || 0,
    completedSessions: Number(data?.completed_sessions) || 0,
    progressPercentage: Number(data?.progress_percentage) || 0,
    sessions: Array.isArray(data?.sessions) ? data.sessions : [],
  }
}

// Turns a rejected request into one plain sentence. A locked session is an
// ordinary state here, not a failure, so 403 reads as such.
export const learningPathErrorMessage = (failure) => {
  if (failure?.status === 403) return 'This content is not available for your group yet.'
  if (failure?.status === 401) return 'Your session expired. Sign in again to continue.'
  if (failure?.status === 404) return 'This part of the course is not available.'
  if (failure?.status >= 500) return 'The server could not load your learning path. Try again shortly.'
  return failure?.message || 'Unable to load your learning path.'
}

export const sessionPath = (groupId, sessionId) =>
  groupId && sessionId ? `/api/student/groups/${groupId}/sessions/${sessionId}` : null

// Answers { id, sequence, official_start_at, official_end_at, video } — and 403
// when the session is locked for this student's group, which the caller renders
// as a locked state rather than an error.
export const getSessionDetails = async (groupId, sessionId, { signal } = {}) =>
  unwrapData(await apiRequest(sessionPath(groupId, sessionId), { signal }))

/**
 * Saves how far the student has watched. `status` defaults server-side to
 * in_progress; position is whole seconds.
 */
export const updateSessionProgress = async (groupId, sessionId, { position, status } = {}) =>
  unwrapData(await apiRequest(`${sessionPath(groupId, sessionId)}/progress`, {
    method: 'POST',
    body: {
      last_watched_position: Math.max(0, Math.round(Number(position) || 0)),
      ...(status ? { status } : {}),
    },
  }))

/**
 * The dedicated video endpoint. Session details already carry the same object,
 * but the spec requires playback to go through this route, and it re-checks
 * access on its own — so a session that locks between listing and pressing play
 * is refused here rather than played from stale data.
 */
export const getSessionVideo = async (groupId, sessionId, { signal } = {}) =>
  unwrapData(await apiRequest(`${sessionPath(groupId, sessionId)}/video`, { signal }))

export const completeSession = async (groupId, sessionId) =>
  unwrapData(await apiRequest(`${sessionPath(groupId, sessionId)}/complete`, { method: 'POST' }))

/**
 * Asks the session-scoped assistant. Authorisation happens server-side before
 * the model is ever called: group membership, release state and checkpoint are
 * all checked, and a failure comes back as 403.
 *
 * `threadId` must be supplied by the caller and kept for the whole conversation
 * — the response does not echo it back, so a missing one makes the backend mint
 * a fresh thread on every question and the assistant forgets the exchange.
 */
export const askSessionAi = async (groupId, sessionId, { message, threadId }) => {
  const data = unwrapData(await apiRequest(`${sessionPath(groupId, sessionId)}/ai/ask`, {
    method: 'POST',
    body: { message, ...(threadId ? { thread_id: threadId } : {}) },
    timeoutMs: 60000,
  }))
  return {
    answer: typeof data?.answer === 'string' ? data.answer : '',
    citations: Array.isArray(data?.citations) ? data.citations : [],
    refused: Boolean(data?.refused),
  }
}

export const sessionAiErrorMessage = (failure) => {
  if (failure?.status === 403) return 'The assistant is not available for this session yet.'
  if (failure?.status === 422) return failure.message || 'That question could not be sent.'
  if (failure?.status === 502 || failure?.status === 504) return 'The assistant is unreachable right now. Try again shortly.'
  return learningPathErrorMessage(failure)
}
