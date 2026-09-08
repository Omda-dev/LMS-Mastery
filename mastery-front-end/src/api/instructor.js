import { apiRequest } from './http'
import { unwrapData, unwrapItems, unwrapRecord } from './unwrap'

const queryString = (filters = {}) => {
  const entries = Object.entries(filters).filter(([, value]) => value !== undefined && value !== null && value !== '')
  return entries.length ? `?${new URLSearchParams(entries)}` : ''
}

export const getGradingQueue = async () =>
  unwrapItems(await apiRequest('/api/instructor/grading-queue'))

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

export const getWeaknessMap = async (threshold = 60) =>
  unwrapItems(await apiRequest(`/api/instructor/mastery/weakness-map${queryString({ threshold })}`))

export const listSmartGroups = async () =>
  unwrapItems(await apiRequest('/api/instructor/smart-groups'))

export const createSmartGroup = async (group) =>
  unwrapRecord(await apiRequest('/api/instructor/smart-groups', {
    method: 'POST',
    body: group,
  }))

export const listScopeStudents = async () =>
  unwrapItems(await apiRequest('/api/instructor/smart-groups/students'))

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
