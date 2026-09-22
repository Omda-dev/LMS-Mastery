import { apiRequest } from './http'
import { collectionFrom, unwrapData, unwrapItems, unwrapRecord } from './unwrap'

const queryString = (filters = {}) => {
  const entries = Object.entries(filters).filter(([, value]) => value !== undefined && value !== null && value !== '')
  return entries.length ? `?${new URLSearchParams(entries)}` : ''
}

export const getGradingQueue = async () =>
  unwrapItems(await apiRequest('/api/instructor/grading-queue'))

export const getStudentAttempts = async (studentId) =>
  unwrapItems(await apiRequest(`/api/instructor/students/${studentId}/attempts`))

export const getGradeProposals = async () =>
  unwrapItems(await apiRequest('/api/instructor/grade-proposals'))

export const acceptGradeProposal = async (proposalId, reason) =>
  unwrapRecord(await apiRequest(`/api/instructor/grade-proposals/${proposalId}/accept`, {
    method: 'POST',
    body: { reason },
  }))

export const adjustGradeProposal = async (proposalId, { final_marks, reason }) =>
  unwrapRecord(await apiRequest(`/api/instructor/grade-proposals/${proposalId}/adjust`, {
    method: 'POST',
    body: { final_marks, reason },
  }))

export const rejectGradeProposal = async (proposalId, { reason, manual_marks }) =>
  unwrapRecord(await apiRequest(`/api/instructor/grade-proposals/${proposalId}/reject`, {
    method: 'POST',
    body: { reason, manual_marks },
  }))

export const requestAiGradeProposal = async (answerId) =>
  unwrapRecord(await apiRequest(`/api/instructor/attempt-answers/${answerId}/request-ai-proposal`, {
    method: 'POST',
  }))

export const getWeaknessMap = async (threshold = 60) =>
  unwrapItems(await apiRequest(`/api/instructor/mastery/weakness-map${queryString({ threshold })}`))

// Returns { items, meta } rather than a bare array: this endpoint paginates at
// 15 by default, and without meta.total the page cannot tell a complete list
// from a truncated one.
export const listSmartGroups = async (params = {}) =>
  collectionFrom(await apiRequest(`/api/instructor/smart-groups${queryString(params)}`))

export const createSmartGroup = async (group) =>
  unwrapRecord(await apiRequest('/api/instructor/smart-groups', {
    method: 'POST',
    body: group,
  }))

export const listScopeStudents = async () =>
  unwrapItems(await apiRequest('/api/instructor/smart-groups/students'))

// The list endpoint loads rules but not evaluations; this one loads both, so it
// is what the run history asks for when a card is expanded.
export const getSmartGroup = async (groupId) =>
  unwrapRecord(await apiRequest(`/api/instructor/smart-groups/${groupId}`))

export const updateSmartGroup = async (groupId, body) =>
  unwrapRecord(await apiRequest(`/api/instructor/smart-groups/${groupId}`, {
    method: 'PATCH',
    body,
  }))

export const deleteSmartGroup = async (groupId) =>
  apiRequest(`/api/instructor/smart-groups/${groupId}`, { method: 'DELETE' })

export const mutateSmartGroupMember = async (groupId, studentId, action = 'add') =>
  unwrapRecord(await apiRequest(`/api/instructor/smart-groups/${groupId}/members`, {
    method: 'POST',
    body: { student_id: studentId, action },
  }))

export const previewSmartGroup = async (body) =>
  unwrapData(await apiRequest('/api/instructor/smart-groups/preview', {
    method: 'POST',
    body,
  }))

export const evaluateSmartGroup = async (groupId) =>
  unwrapData(await apiRequest(`/api/instructor/smart-groups/${groupId}/evaluate`, {
    method: 'POST',
  }))

// Asks the AI for a practice paper on the group's focus topic and assigns it to
// the group. The questions land as drafts, which the members read through the
// smart-group practice routes rather than the general practice endpoints.
export const generateSmartGroupPracticeExam = async (groupId) =>
  unwrapData(await apiRequest(`/api/instructor/smart-groups/${groupId}/generate-practice-exam`, {
    method: 'POST',
  }))

export const releaseAssessmentResults = async (assessmentId) =>
  unwrapData(await apiRequest(`/api/instructor/assessments/${assessmentId}/release-results`, {
    method: 'POST',
  }))

export const gradeAttempt = async (answerId, { score, feedback, marks_awarded, criteria } = {}) => {
  const body = {
    marks_awarded: Number(marks_awarded ?? score),
    feedback: feedback || undefined,
  }
  if (Array.isArray(criteria) && criteria.length) body.criteria = criteria
  return unwrapRecord(await apiRequest(`/api/instructor/attempt-answers/${answerId}/grade`, {
    method: 'POST',
    body,
  }))
}

// --- Group-isolated session release -----------------------------------------
// Each group releases sessions at its own pace, so every path below carries the
// group id. That id is also the SWR cache key, which is what keeps group A's
// sessions from ever being shown as group B's.

export const groupSessionsPath = (groupId) =>
  groupId ? `/api/instructor/groups/${groupId}/sessions` : null

export const getInstructorGroups = async () =>
  unwrapItems(await apiRequest('/api/instructor/groups'))

export const getGroupStudents = async (groupId) => {
  const data = unwrapData(await apiRequest(`/api/instructor/groups/${groupId}/students`))
  const items = Array.isArray(data?.items) ? data.items : unwrapItems(data)
  return {
    group: data?.group || null,
    count: Number(data?.count ?? items.length),
    items,
  }
}

// The endpoint answers { group_id, sessions: [...] }; callers already know the
// group, so only the list is handed back.
export const getGroupSessions = async (groupId) => {
  const data = unwrapData(await apiRequest(groupSessionsPath(groupId)))
  return Array.isArray(data?.sessions) ? data.sessions : []
}

// Releases one session for one group. Idempotent server-side: pressing it twice
// returns 200 without moving the original ended_at.
export const endGroupSession = async (groupId, sessionId) =>
  unwrapData(await apiRequest(
    `/api/instructor/groups/${groupId}/sessions/${sessionId}/end`,
    { method: 'POST' },
  ))

// What a session teaches. Mastery is measured per topic and the planner picks
// work by topic, so a session with none is invisible to both: it can hold a
// video and a full set of materials and still never appear in a study plan.
export const listTopics = async () =>
  unwrapItems(await apiRequest('/api/topics'))

export const setSessionTopics = async (sessionId, topicIds) =>
  unwrapRecord(await apiRequest(`/api/instructor/sessions/${sessionId}/topics`, {
    method: 'PUT',
    body: { topics: topicIds.map((id) => ({ topic_id: id, weight: 1 })) },
  }))
