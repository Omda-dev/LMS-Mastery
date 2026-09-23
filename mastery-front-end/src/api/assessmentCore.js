import { apiRequest } from './http'
import api from './axios'
import { AI_GENERATION_TIMEOUT_MS, normalizeGenerationResult } from './questionBank'
import { collectionFrom, unwrapData, unwrapItems, unwrapRecord } from './unwrap'

const queryString = (filters = {}) => {
  const entries = Object.entries(filters).filter(([, value]) => value !== undefined && value !== null && value !== '')
  return entries.length ? `?${new URLSearchParams(entries)}` : ''
}

// Performance fix #3: in-flight request de-duplication for bank/readiness
// and assessment coverage. Both are read from several independent,
// uncoordinated lifecycle triggers across Assessment Builder and Form
// Assembly (mount, window focus/visibilitychange, AI-task poll ticks, the
// "Generate with AI" modal, post-save/post-assemble refreshes), so the
// identical request can currently fire twice at once. This only coalesces
// requests that are ALREADY in flight for the same resource into one
// network call, sharing its result/error with every caller that asked
// while it was pending — it never caches a resolved value. The moment a
// request settles, the map entry is cleared, so the next call (a later
// focus event, or a deliberate refresh) always goes back to the network.
// No stale data is ever served and no legitimate refresh is ever blocked.
const inFlightRequests = new Map()

function dedupeInFlight(key, load) {
  const existing = inFlightRequests.get(key)
  if (existing) return existing

  const promise = load().finally(() => {
    if (inFlightRequests.get(key) === promise) inFlightRequests.delete(key)
  })
  inFlightRequests.set(key, promise)
  return promise
}

const asCollection = async (path) => collectionFrom(await apiRequest(path))

const asRecord = async (path, options) => unwrapRecord(await apiRequest(path, options))

export const listQuestions = async (filters = {}) =>
  asCollection(`/api/questions${queryString(filters)}`)

export const createQuestion = async (question) =>
  asRecord('/api/questions', { method: 'POST', body: question })

export const updateQuestion = async (questionId, question) =>
  asRecord(`/api/questions/${questionId}`, { method: 'PUT', body: question })

export const listTopics = async (filters = {}) =>
  unwrapItems(await apiRequest(`/api/topics${queryString(filters)}`))

export const listTopicSessions = async (topicId) =>
  unwrapItems(await apiRequest(`/api/topics/${topicId}/sessions`))

export const listAcademicModules = async (filters = {}) =>
  unwrapItems(await apiRequest(`/api/academic/modules${queryString(filters)}`))

export const submitQuestionForReview = async (questionId) =>
  asRecord(`/api/questions/${questionId}/submit-review`, { method: 'POST' })

// Generation acceptance — NOT governance approval (QuestionReviewController's
// decideQuestionReview() above is the separate, unchanged approve/reject
// path). This is GenerateWithAiModal's per-item "Approve": the generating
// Instructor/Academic accepts their own AI-generated draft, moving it
// draft -> in_review so it enters the existing review queue. A 409 means the
// question is no longer awaiting acceptance (already accepted elsewhere, or
// a double click/retry) — callers should treat that as "already accepted",
// never as a hard failure.
export const acceptGeneratedQuestion = async (questionId) =>
  asRecord(`/api/questions/${questionId}/accept-generated`, { method: 'POST' })

async function requestWithFallback(paths, options) {
  let lastError
  for (const path of paths) {
    try {
      return await apiRequest(path, options)
    } catch (error) {
      lastError = error
      if (![404, 405].includes(error.status)) throw error
    }
  }
  throw lastError
}

export const decideQuestionReview = async (questionId, decision, reason = '') => {
  const action = String(decision || '').toLowerCase() === 'reject' ? 'reject' : 'approve'
  const body = { decision: action, reason, feedback: reason }
  return asRecord(`/api/questions/${questionId}/review`, { method: 'POST', body })
}

// Integration-audit Step 9: server-side pagination, same `page`/`per_page`
// convention listQuestions() (Question Bank) already uses.
export const listReviewQuestions = async (status = 'in_review', { page = 1, perPage = 20 } = {}) => {
  return collectionFrom(await apiRequest(`/api/question-reviews${queryString({ status, page, per_page: perPage })}`))
}

// Integration-audit Step 8: one shared decision + reason for the whole
// selected batch — mirrors decideQuestionReview()'s single-item contract.
// Returns { succeeded: [ids], skipped: [{id, reason, status?}], counts }.
export const bulkDecideQuestionReview = async (questionIds, decision, reason = '') => {
  const action = String(decision || '').toLowerCase() === 'reject' ? 'reject' : 'approve'
  return unwrapData(await apiRequest('/api/question-reviews/bulk-decide', {
    method: 'POST',
    body: { question_ids: questionIds, decision: action, reason },
  }))
}

export const reopenQuestion = async (questionId) =>
  asRecord(`/api/questions/${questionId}/reopen`, { method: 'POST' })

export const archiveQuestion = async (questionId) =>
  asRecord(`/api/questions/${questionId}`, { method: 'DELETE' })

// Phase QB-UX-1/2: the real user-facing "delete" — status = retired, never a
// hard delete. Distinct from archiveQuestion() above (destroy()/archived),
// which stays in place for the Review queue's existing "Archive" action.
export const retireQuestion = async (questionId) =>
  asRecord(`/api/questions/${questionId}/retire`, { method: 'POST' })

export const bulkRetireQuestions = async (questionIds) =>
  unwrapData(await apiRequest('/api/questions/bulk-retire', {
    method: 'POST',
    body: { question_ids: questionIds },
  }))

// Incremental-load fix (Assessment Builder): same `page`/`per_page`
// convention listReviewQuestions() above already uses. Optional — calling
// this with no arguments keeps sending a bare `/api/assessments` request
// (queryString() drops undefined entries), so every existing caller stays
// backward compatible; the backend itself defaults page=1/per_page=20 when
// neither is sent.
export const listManagedAssessments = async ({ page, perPage } = {}) =>
  asCollection(`/api/assessments${queryString({ page, per_page: perPage })}`)

export const createManagedAssessment = async (assessment) =>
  asRecord('/api/assessments', { method: 'POST', body: assessment })

export const updateManagedAssessment = async (assessmentId, assessment) =>
  asRecord(`/api/assessments/${assessmentId}`, { method: 'PUT', body: assessment })

export const publishManagedAssessment = async (assessmentId) =>
  asRecord(`/api/assessments/${assessmentId}/publish`, { method: 'POST' })

export const submitAssessmentForReview = async (assessmentId) =>
  asRecord(`/api/assessments/${assessmentId}/submit-review`, { method: 'POST' })

export const decideAssessmentReview = async (assessmentId, decision, reason = '') =>
  asRecord(`/api/assessments/${assessmentId}/review`, { method: 'POST', body: { decision, reason } })

// Form Assembly readiness/helper-text feature: the response now also
// carries a read-only, additive `pending_ai` array alongside `items`
// (APPROVED-only, unchanged) — grouped the same way, but counting
// AI-generated questions that are DRAFT/IN_REVIEW. collectionFrom() already
// spreads the whole `data` object before overwriting `items`, so
// `pending_ai` flows through here with no change to this function itself;
// callers pass it to computePoolCoverage()'s `pendingAiCells` option.
export const getBankReadiness = async () =>
  dedupeInFlight('bank-readiness', () => asCollection('/api/bank/readiness'))

// Assessment-driven AI generation. The assessment's SAVED, complete blueprint is
// the sole generation input — no request body is sent. Backend imports the result
// as source=ai, status=in_review; QuestionReview still owns approval. Shares the
// Question Bank normalization + long timeout so both flows behave identically.
export const generateAssessmentQuestions = async (assessmentId, { signal } = {}) => {
  const payload = await apiRequest(`/api/assessments/${assessmentId}/generate-questions`, {
    method: 'POST',
    timeoutMs: AI_GENERATION_TIMEOUT_MS,
    signal,
  })

  return normalizeGenerationResult(payload)
}

// `data` plus the envelope's own `message` — the background-generation
// endpoints put user-facing copy there (e.g. "No AI generation needed…",
// "AI generation started…") that `unwrapData` alone would discard.
const withMessage = (payload) => ({
  message: typeof payload?.message === 'string' ? payload.message : '',
  ...unwrapData(payload),
})

// Background, click-once batched AI generation (AssessmentAiGenerationController).
// Unlike generateAssessmentQuestions() above, this returns almost
// immediately — Laravel only creates/dispatches a background task, it never
// waits for a single question to be generated. Each call resolves to
// `{ message, task: {...} | null }` — `task` is null only when start() found
// the blueprint already fully covered (a safe no-op, not an error) or when
// no task exists yet for show(). Default axios timeout is fine here (no
// AI_GENERATION_TIMEOUT_MS override needed — nothing here waits on the AI).
export const startAssessmentAiGeneration = async (assessmentId, payload = {}) =>
  withMessage(await apiRequest(`/api/assessments/${assessmentId}/ai-generation`, {
    method: 'POST',
    body: payload,
  }))

// `{ message, task: {...} | null, quota: {...} }` — `task.remaining` is
// always the server's live recompute (never `initial_required - generated`),
// and `quota` is the same shape AiGenerationQuotaService/aiGenerationQuota.js
// already use for the Question Bank "Generate with AI" flow.
export const fetchAssessmentAiGeneration = async (assessmentId) =>
  withMessage(await apiRequest(`/api/assessments/${assessmentId}/ai-generation`))

export const cancelAssessmentAiGeneration = async (assessmentId) =>
  withMessage(await apiRequest(`/api/assessments/${assessmentId}/ai-generation/cancel`, { method: 'POST' }))

export const getAssessmentCoverage = async (assessmentId) =>
  dedupeInFlight(`assessment-coverage:${assessmentId}`, async () =>
    unwrapData(await apiRequest(`/api/assessments/${assessmentId}/coverage`)))

// Integration-audit Step 6: proxies the AI Question Bank's own deterministic
// mark-allocation algorithm (POST /api/questions/allocate-marks -> AI's
// POST /api/question-bank/allocate-marks). Laravel/frontend never
// reimplement the algorithm — this is advisory only: it suggests a
// per-difficulty mark breakdown for NEW question authoring, distinct from
// DeterministicAssemblyService, which independently selects existing
// approved questions (by their own already-set marks) to hit a form's exact
// total. Calling this never writes to the blueprint or any question.
export const allocateMarks = async (totalMarks, difficultyCounts) =>
  unwrapData(await apiRequest('/api/questions/allocate-marks', {
    method: 'POST',
    body: { total_marks: totalMarks, difficulty_counts: difficultyCounts },
  }))

export const getBlueprint = async (assessmentId) =>
  unwrapData(await apiRequest(`/api/assessments/${assessmentId}/blueprint`))

export const saveBlueprint = async (assessmentId, blueprint) =>
  unwrapData(await apiRequest(`/api/assessments/${assessmentId}/blueprint`, {
    method: 'PUT',
    body: blueprint,
  }))

export const assembleForms = async (assessmentId, options = {}) => {
  try {
    return unwrapData(await apiRequest(`/api/assessments/${assessmentId}/assemble`, {
      method: 'POST',
      body: options,
    }))
  } catch (error) {
    if (error.status !== 404) throw error
    return unwrapData(await apiRequest(`/api/assessments/${assessmentId}/forms/assemble`, {
      method: 'POST',
      body: options,
    }))
  }
}

export const listForms = async (assessmentId) =>
  asCollection(`/api/assessments/${assessmentId}/forms`)

// Manual Override of AI-Allocated Question Marks (Form Assembly is the
// chosen editing surface — see the completed audit). `items` is
// [{ id: <assessment_form_question_id>, points: number }, ...] covering
// EVERY question currently on this one form; the response is the updated
// AssessmentFormResource for that form only — sibling forms, the blueprint's
// own AI allocation arrays, and the Question Bank's default marks are never
// touched by this call.
export const updateFormMarks = async (assessmentId, formId, items) =>
  asRecord(`/api/assessments/${assessmentId}/forms/${formId}/marks`, {
    method: 'PATCH',
    body: { items },
  })

// Group -> Form assignment (assessment_group_forms). `{ groups: [{group_id,
// group_name, assessment_form_id}], mappings: [{group_id, assessment_form_id}] }`
// — `groups` already carries every assigned group's current mapping (or
// null) so the frontend can "clearly show unmapped groups" without a second
// round trip.
export const getGroupForms = async (assessmentId) =>
  unwrapData(await apiRequest(`/api/assessments/${assessmentId}/group-forms`))

// `mappings` is a FULL REPLACE of this assessment's group-form assignments —
// [{ group_id, assessment_form_id }, ...]. Never mutates an already-started
// attempt's own form (AttemptLifecycleService only reads this mapping when
// creating a brand-new attempt).
export const updateGroupForms = async (assessmentId, mappings) =>
  unwrapData(await apiRequest(`/api/assessments/${assessmentId}/group-forms`, {
    method: 'PUT',
    body: { mappings },
  }))

export const startAttempt = async (assessmentId) =>
  asRecord(`/api/student/assessments/${assessmentId}/attempts`, { method: 'POST' })

export const listStudentAssessments = async () =>
  unwrapItems(await apiRequest('/api/student/assessments'))

export const getStudentAssessment = async (assessmentId) =>
  asRecord(`/api/student/assessments/${assessmentId}`)

export const listStudentAttempts = async () =>
  unwrapItems(await apiRequest('/api/student/attempts'))

export const listStudentResults = async () =>
  unwrapItems(await apiRequest('/api/student/results'))

export const getAttempt = async (attemptId) =>
  asRecord(`/api/student/attempts/${attemptId}`)

function asIdentifier(value) {
  if (value == null || value === '') return undefined
  const numeric = Number(value)
  return Number.isInteger(numeric) && String(numeric) === String(value).trim() ? numeric : value
}

function serializeAttemptAnswer(answer) {
  if (Array.isArray(answer)) {
    const values = answer.map(String).filter((item) => item !== '')
    if (values.length <= 1) return values[0] ?? ''
    return values
  }
  if (answer == null) return ''
  return typeof answer === 'string' || typeof answer === 'number' ? answer : String(answer)
}

export function buildAttemptAnswerBody(questionOrId, answer, extras = {}) {
  const object = questionOrId && typeof questionOrId === 'object' ? questionOrId : null
  const assessmentFormQuestionId = asIdentifier(
    extras.assessment_form_question_id
    ?? object?.assessment_form_question_id,
  )
  const formItemId = asIdentifier(
    extras.form_item_id
    ?? object?.form_item_id
    ?? (!assessmentFormQuestionId ? (object?.id ?? (!object ? questionOrId : undefined)) : undefined),
  )

  const body = {
    answer: serializeAttemptAnswer(answer),
  }

  if (formItemId != null) body.form_item_id = formItemId
  if (assessmentFormQuestionId != null) body.assessment_form_question_id = assessmentFormQuestionId

  return body
}

export const saveAttemptAnswer = async (attemptId, questionOrId, answer, extras = {}) =>
  unwrapData(await apiRequest(`/api/student/attempts/${attemptId}/answers`, {
    method: 'POST',
    body: buildAttemptAnswerBody(questionOrId, answer, extras),
  }))

export const submitAttempt = async (attemptId) =>
  asRecord(`/api/student/attempts/${attemptId}/submit`, { method: 'POST' })

// Anti-cheat lock mode V1. `type` is one of examLock.js's VIOLATION_TYPE
// values — the server (StoreAttemptViolationRequest) is the sole validator
// of that list. Never send a local count or a timestamp: the response's
// `violation_count` (server-derived from audit_events) is the only
// authoritative source ExamPlayer may act on.
export const recordAttemptViolation = async (attemptId, type) =>
  asRecord(`/api/student/attempts/${attemptId}/violations`, { method: 'POST', body: { type } })

export const getStudentProfile = async () =>
  asRecord('/api/student/profile')

export const listStudentMastery = async () =>
  unwrapItems(await apiRequest('/api/student/mastery'))

export const getMasteryExplanation = async (topicId) =>
  unwrapData(await apiRequest(`/api/student/mastery/${topicId}/explanation`))

function asPlacementTree(payload) {
  const data = unwrapData(payload)
  if (Array.isArray(data)) return { items: data }
  if (Array.isArray(data?.items)) return data
  if (Array.isArray(data?.nodes)) return { ...data, items: data.nodes }
  return { items: [] }
}

export const getPlacements = async () =>
  asPlacementTree(await requestWithFallback([
    '/api/work-placements',
    '/api/work-placements/tree',
    '/api/work-placements/nodes',
  ]))

// MST-72 step 1: `assessmentId` is optional and additive — when present
// (quiz kind only; the backend ignores it for assignments), the backend
// attaches that EXISTING Assessment Builder assessment instead of minting a
// new one from `name`. Every existing call site (WorkPlacement.jsx) only
// ever passes 3 arguments, so this stays fully backward compatible.
//
// MST-72 (Assignment definition): `extra` is optional and additive too —
// only ever populated for `kind === 'assignment'`. When it carries a
// description, a due date, or files, the request switches to multipart
// FormData so the backend's file validation on `attachments[]` can run;
// plain quiz/name-only attaches keep sending a JSON body exactly as before.
export const attachWorkItem = async (placementId, kind, name, assessmentId, extra = {}) => {
  const { description, dueAt, attachments } = extra
  const hasAssignmentExtras = kind === 'assignment'
    && (description?.trim() || dueAt || (attachments && attachments.length))

  const paths = [
    `/api/work-placements/nodes/${placementId}/${kind}`,
    `/api/work-placements/${placementId}/${kind}`,
    `/api/work-placements/${placementId}/items`,
  ]

  if (hasAssignmentExtras) {
    const formData = new FormData()
    formData.append('name', name)
    if (description?.trim()) formData.append('description', description.trim())
    if (dueAt) formData.append('due_at', dueAt)
    for (const file of attachments || []) formData.append('attachments[]', file)
    return unwrapData(await requestWithFallback(paths, { method: 'POST', body: formData }))
  }

  return unwrapData(await requestWithFallback(paths, {
    method: 'POST',
    body: assessmentId ? { name, kind, assessment_id: assessmentId } : { name, kind },
  }))
}

export const createAcademicNode = async (node) =>
  unwrapData(await requestWithFallback([
    '/api/work-placements/nodes',
    '/api/work-placements',
  ], { method: 'POST', body: node }))

export const updatePlacementStatus = async (placementId, status) =>
  unwrapData(await requestWithFallback([
    `/api/work-placements/${placementId}/status`,
    `/api/work-placements/${placementId}`,
  ], { method: 'PATCH', body: { status } }))

export const submitWorkPlacementForReview = async (placementId) =>
  unwrapData(await apiRequest(`/api/work-placements/${placementId}/submit-review`, { method: 'POST' }))

export const decideWorkPlacementReview = async (placementId, decision, reason = '') =>
  unwrapData(await apiRequest(`/api/work-placements/${placementId}/review`, { method: 'POST', body: { decision, reason } }))

export const updateWorkPlacement = async (placementId, name) =>
  unwrapData(await apiRequest(`/api/work-placements/${placementId}`, { method: 'PATCH', body: { name } }))

export const deleteWorkPlacement = async (placementId) =>
  unwrapData(await apiRequest(`/api/work-placements/${placementId}`, { method: 'DELETE' }))

// Assignment submissions — the Instructor/Admin view of what a student has
// turned in for one Assignment, and grading it. Both endpoints already exist
// and are authorized/tested on the backend; these are their first frontend
// callers.
export const getAssignmentSubmissions = async (assignmentId) =>
  unwrapItems(await apiRequest(`/api/instructor/assignments/${assignmentId}/submissions`))

export const gradeAssignmentSubmission = async (submissionId, { grade, feedback }) =>
  unwrapRecord(await apiRequest(`/api/instructor/submissions/${submissionId}/grade`, {
    method: 'POST',
    body: { grade, feedback },
  }))

export const getSecurityOverview = async () =>
  unwrapData(await apiRequest('/api/security/overview'))

export const listAuditEvents = async (filters = {}) =>
  unwrapData(await apiRequest(`/api/security/audit${queryString(filters)}`))

export const exportAuditEvents = async (filters = {}, format = 'pdf') =>
  api.get(`/security/audit/export${queryString({ ...filters, format })}`, { responseType: 'blob' })

export const verifyMfaCode = async (challengeId, code) =>
  unwrapData(await apiRequest('/api/auth/mfa/verify', {
    method: 'POST',
    body: { challenge_id: challengeId, code },
  }))

export const extractAttemptId = (attempt) =>
  attempt?.id || attempt?.attempt_id || attempt?.active_attempt_id || ''

export const attemptState = (attempt) =>
  String(attempt?.state || attempt?.status || '').toLowerCase()
