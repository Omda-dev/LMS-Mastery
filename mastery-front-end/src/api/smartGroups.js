import { apiRequest } from './http'
import { unwrapData, unwrapItems, unwrapRecord } from './unwrap'

export const listAcademicSmartGroups = async (options = {}) =>
  unwrapItems(await apiRequest('/api/academic/smart-groups', options))

export const reviewAcademicSmartGroup = async (groupId, decision, note = '') =>
  unwrapRecord(await apiRequest(`/api/academic/smart-groups/${groupId}/review`, {
    method: 'POST',
    body: { decision, note },
  }))

export const updateAcademicSmartGroup = async (groupId, changes) =>
  unwrapRecord(await apiRequest(`/api/academic/smart-groups/${groupId}`, {
    method: 'PATCH',
    body: changes,
  }))

export const deleteAcademicSmartGroup = async (groupId) =>
  apiRequest(`/api/academic/smart-groups/${groupId}`, { method: 'DELETE' })

export const listMySmartGroups = async (options = {}) =>
  unwrapItems(await apiRequest('/api/student/smart-groups', options))

export const smartGroupStatusLabel = (status) => ({
  pending_approval: 'Pending approval',
  active: 'Active',
  rejected: 'Rejected',
  archived: 'Archived',
  draft: 'Draft',
}[status] || status || 'Draft')

export const smartGroupStatusTone = (status) => ({
  pending_approval: 'amber',
  active: 'mint',
  rejected: 'rose',
  archived: 'slate',
  draft: 'blue',
}[status] || 'slate')

// The practice papers an AI proposed for a group the student belongs to. These
// are served on their own routes rather than /practice/questions, because the
// AI import leaves its questions as drafts and the general practice endpoints
// deliberately exclude those. Membership of the group is the authorisation.
export const listSmartGroupPracticeExams = async (options = {}) =>
  unwrapItems(await apiRequest('/api/student/smart-group-practice-exams', options))

export const getSmartGroupPracticeExam = async (examId, options = {}) =>
  unwrapData(await apiRequest(`/api/student/smart-group-practice-exams/${examId}`, options))

export const revealSmartGroupPracticeAnswer = async (examId, questionId) =>
  unwrapData(await apiRequest(
    `/api/student/smart-group-practice-exams/${examId}/questions/${questionId}/reveal`,
  ))

export const toggleSmartGroupSessionComplete = async (groupId, sessionId) =>
  unwrapData(await apiRequest(`/api/student/smart-groups/${groupId}/sessions/${sessionId}/complete`, {
    method: 'POST',
  }))
