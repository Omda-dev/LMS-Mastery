import { apiRequest, apiUpload } from './http'
import { unwrapData, unwrapItems } from './unwrap'

export function unwrapList(payload) {
  return unwrapItems(payload)
}

function formatPlanDate(value) {
  if (!value) return 'Revision activity'
  const date = new Date(`${value}T00:00:00`)
  if (Number.isNaN(date.getTime())) return value
  return `Scheduled ${date.toLocaleDateString(undefined, { day: 'numeric', month: 'short' })}`
}

function normalizePlanItem(item) {
  const status = String(item?.status || 'pending').toLowerCase()
  const topicName = typeof item?.topic === 'string' ? item.topic : item?.topic?.name

  return {
    ...item,
    topic_id: item?.topic_id || item?.topic?.id,
    title: topicName || item?.title || 'Revision activity',
    topic: topicName || 'Revision activity',
    meta: formatPlanDate(item?.scheduled_date),
    reason: status.replaceAll('_', ' '),
    type: 'practice',
    action: status === 'in_progress' ? 'Continue' : status === 'completed' ? 'Review' : 'Start',
    done: status === 'completed',
  }
}

export async function fetchCollection(path, options = {}) {
  const payload = await apiRequest(path, options)
  const items = unwrapList(payload)
  return path === portalPaths.plan ? items.map(normalizePlanItem) : items
}

export const portalPaths = {
  plan: '/api/student/revision-plan',
  revision: '/api/student/revision-plan',
  mastery: '/api/student/mastery',
  practice: '/api/student/practice/questions',
  exam: '/api/exam/questions',
  assessments: '/api/student/assessments',
  attempts: '/api/student/attempts',
  profile: '/api/student/profile',
  courses: '/api/courses',
  catalog: '/api/catalog',
  assignments: '/api/student/assignments',
  schedule: '/api/schedule',
  notifications: '/api/notifications',
  calendar: '/api/calendar',
  results: '/api/student/results',
  instructorMaterials: '/api/instructor/materials',
  materials: '/api/materials',
  instructorScope: '/api/instructor/scope',
  reviewerQueue: '/api/question-reviews',
  academicStructure: '/api/academic/structure',
  academicUsers: '/api/admin/users?per_page=200',
  systemHealth: '/api/system/health',
  platformSettings: '/api/platform/settings',
  materialsUpload: '/api/materials',
  structureCreate: '/api/academic/structure',
  usersImport: '/api/admin/users/import',
}

export const notifyAcademicStructureChanged = () => {
  window.dispatchEvent(new CustomEvent('mastery:academic-structure'))
}

export const MATERIAL_INDEX_TIMEOUT_MS = 600000

export const uploadMaterial = (formData, options = {}) => apiUpload(portalPaths.materialsUpload, formData, { timeoutMs: MATERIAL_INDEX_TIMEOUT_MS, ...options })

export const listAcademicGroups = async (diplomaId) => {
  const query = diplomaId ? `?diploma_id=${encodeURIComponent(diplomaId)}` : ''
  return unwrapItems(await apiRequest(`/api/academic/groups${query}`))
}

export const updateMaterial = (id, body) => apiRequest(`${portalPaths.materials}/${id}`, { method: 'PATCH', body })

export const replaceMaterialFile = (id, fields, file) => {
  const formData = new FormData()
  formData.append('_method', 'PATCH')
  formData.append('file', file)
  Object.entries(fields).forEach(([key, value]) => {
    if (value !== undefined && value !== null && value !== '') formData.append(key, String(value))
  })

  return apiUpload(`${portalPaths.materials}/${id}`, formData, { timeoutMs: MATERIAL_INDEX_TIMEOUT_MS })
}

export const setMaterialProcessingStatus = (id, status, error = '') => apiRequest(
  `${portalPaths.materials}/${id}/processing-status`,
  { method: 'PATCH', body: error ? { status, error } : { status }, timeoutMs: MATERIAL_INDEX_TIMEOUT_MS },
)

export const deleteMaterial = (id) => apiRequest(`${portalPaths.materials}/${id}`, { method: 'DELETE' })


export const bulkDeleteMaterials = (materialIds) => apiRequest(`${portalPaths.materials}/bulk-delete`, {
  method: 'POST',
  body: { material_ids: materialIds },
})

export const requestMaterialDeletion = (id) => apiRequest(`${portalPaths.materials}/${id}/deletion-request`, { method: 'POST' })

export const reviewMaterialDeletion = (id, decision) => apiRequest(`${portalPaths.materials}/${id}/deletion-review`, { method: 'POST', body: { decision } })

export const createAcademicStructure = (body) => apiRequest(portalPaths.structureCreate, { method: 'POST', body })

export const createAcademicGroup = (body) => apiRequest('/api/academic/groups', { method: 'POST', body })

export const updateAcademicNode = (id, titleOrBody) => {
  const body = typeof titleOrBody === 'string'
    ? { title: titleOrBody, name: titleOrBody }
    : {
        title: titleOrBody.title ?? titleOrBody.name,
        name: titleOrBody.name ?? titleOrBody.title,
        ...(Array.isArray(titleOrBody.sessions) ? { sessions: titleOrBody.sessions } : {}),
        ...(Array.isArray(titleOrBody.courses) ? { courses: titleOrBody.courses } : {}),
      }
  return apiRequest(`${portalPaths.structureCreate}/${id}`, { method: 'PATCH', body })
}

export const updateAcademicGroup = (id, nameOrBody) => {
  const body = typeof nameOrBody === 'string'
    ? { name: nameOrBody, title: nameOrBody }
    : {
        ...(nameOrBody.name ? { name: nameOrBody.name, title: nameOrBody.name } : {}),
        ...(nameOrBody.status ? { status: nameOrBody.status } : {}),
      }
  return apiRequest(`/api/academic/groups/${id}`, { method: 'PATCH', body })
}

export const deleteAcademicGroup = (id) => apiRequest(`/api/academic/groups/${id}`, { method: 'DELETE' })

export const deleteAcademicNode = (id) => apiRequest(`${portalPaths.structureCreate}/${id}`, { method: 'DELETE' })

export const reviewAcademicNodeDeletion = (id, decision) => apiRequest(`${portalPaths.structureCreate}/${id}/deletion-review`, { method: 'POST', body: { decision } })

export const importUsersCsv = async (formData) => {
  const payload = await apiUpload(portalPaths.usersImport, formData)
  const data = unwrapData(payload) || {}
  return {
    items: unwrapItems(payload),
    imported_count: Number(data.imported_count || 0),
    updated_count: Number(data.updated_count || 0),
    skipped_count: Number(data.skipped_count || 0),
    failed_count: Number(data.failed_count || 0),
    duplicate_count: Number(data.duplicate_count || 0),
    total_rows: Number(data.total_rows || 0),
    status: data.status || '',
    errors: Array.isArray(data.errors) ? data.errors : [],
    results: Array.isArray(data.results) ? data.results : [],
    message: payload?.message || '',
  }
}

// planId or groupId is sent so the backend can add the practice set the AI generated for
// that day or Smart Group. Those questions are drafts, which the bank-wide practice rules
// refuse; being attached to the student's own plan or group is what makes them safe to
// show, so the identifier has to be named for them to appear.
export const practicePath = (topicId, planId, groupId) => {
  const query = new URLSearchParams()
  if (topicId) query.set('topic_id', topicId)
  if (planId) query.set('plan_id', planId)
  if (groupId) query.set('group_id', groupId)
  const suffix = query.toString()
  return suffix ? `${portalPaths.practice}?${suffix}` : portalPaths.practice
}


export const revealPracticeAnswer = async (questionId) =>
  unwrapData(await apiRequest(`${portalPaths.practice}/${questionId}/reveal`))

export const addRevisionPlanTopic = (topicId) => apiRequest('/api/student/revision-plan/items', {
  method: 'POST',
  body: { topic_id: topicId },
})

export const isNotificationUnread = (item) => (
  item?.unread === true
  || (item?.unread !== false && item?.read !== true && item?.is_read !== true && !item?.read_at)
)

export async function markNotificationRead(id) {
  return apiRequest(`/api/notifications/${id}/read`, { method: 'PATCH' })
}

export async function markAllNotificationsRead(items = []) {
  try {
    return await apiRequest('/api/notifications/read-all', { method: 'PATCH' })
  } catch (error) {
    if (![404, 405].includes(error.status)) throw error
    await Promise.all(items.filter(isNotificationUnread).map((item) => markNotificationRead(item.id)))
  }
}

export async function clearNotifications() {
  return apiRequest('/api/notifications', { method: 'DELETE' })
}

export const getNotificationPreferences = () => apiRequest('/api/notification-preferences')

export const updateNotificationPreferences = (body) => apiRequest('/api/notification-preferences', { method: 'PUT', body })

export const updatePlatformSettings = (settings) => apiRequest('/api/platform/settings', {
  method: 'PUT',
  body: { settings },
})

export async function submitAssignment(assignmentId, formData, onProgress) {
  return apiUpload(`/api/student/assignments/${assignmentId}/submit`, formData, { onProgress })
}

export async function reviewMaterial(id, decision, reason = '') {
  const action = String(decision || '').toLowerCase() === 'reject' ? 'reject' : 'approve'
  return apiRequest(`${portalPaths.materials}/${id}/deletion-review`, {
    method: 'POST',
    body: { decision: action, reason },
  })
}

// Which courses an instructor teaches. Read wherever scope is enforced — their
// own sessions, Smart Group previews, the weakness map — and until now written
// only by a seeder, so an instructor the CRM has not delivered is refused
// everywhere with nothing in the app able to correct it.
export const getInstructorScopes = async () =>
  unwrapData(await apiRequest('/api/admin/instructor-scopes'))

export const assignInstructorScope = async (body) =>
  unwrapData(await apiRequest('/api/admin/instructor-scopes', { method: 'POST', body }))

export const removeInstructorScope = async (scopeId) =>
  apiRequest(`/api/admin/instructor-scopes/${scopeId}`, { method: 'DELETE' })
