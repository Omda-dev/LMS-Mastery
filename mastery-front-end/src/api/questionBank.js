import { buildGenerationPayload } from '../components/question-bank/aiGeneration'
import { QUESTION_SOURCE, QUESTION_STATUS } from '../domain/assessment'
import { API_BASE_URL } from './axiosInstance'
import { apiRequest } from './http'
import { unwrapData } from './unwrap'

// The single place that knows the Laravel AI-generation contract. UI components
// never see the raw request or response. The request always goes to Laravel
// (POST /api/questions/generate) — the frontend must never reach the Question
// Bank FastAPI service directly.
export const AI_GENERATION_PATH = '/api/questions/generate'

// Generation runs an LLM over course material. Laravel's own Question Bank
// timeout is 300s; this must outlast it so the browser does not abort while
// Laravel is still importing (and a retry would generate a second batch).
export const AI_GENERATION_TIMEOUT_MS = 330000

// Skip reasons the backend reports for an item that is not a real failure — the
// question already exists in the canonical bank / was repeated in the response.
const BENIGN_SKIP_REASONS = new Set(['already_imported', 'duplicate_in_response'])

// Phase QB-UX-3: buildGenerationPayload() (the multi-topic request shape) now
// lives in components/question-bank/aiGeneration.js, next to the form model
// and validation it must stay in lock-step with — re-exported here so this
// stays the one module that knows the Laravel AI-generation contract end to end.
export { buildGenerationPayload }

const optionsFrom = (raw) => {
  if (Array.isArray(raw?.options)) return raw.options
  if (Array.isArray(raw?.answer?.options)) return raw.answer.options
  return []
}

// Reshape one generated question into the record the existing question-bank
// components already render, so no duplicate renderer is needed.
export function normalizeGeneratedQuestion(raw, index = 0) {
  const options = optionsFrom(raw)

  return {
    id: raw?.id ?? raw?.ai_question_id ?? `generated-${index}`,
    ai_question_id: raw?.ai_question_id ?? null,
    text: raw?.text ?? raw?.question_text ?? '',
    type: raw?.type ?? '',
    topic_id: raw?.topic_id ?? '',
    topic: raw?.topic ?? null,
    difficulty: raw?.difficulty ?? '',
    marks: raw?.marks ?? 1,
    language: raw?.language ?? 'en',
    // Generated questions enter the existing review workflow; they are never
    // approved at this point. Trust the server if it says otherwise, but never
    // invent a status.
    status: raw?.status ?? QUESTION_STATUS.IN_REVIEW,
    source: raw?.source ?? QUESTION_SOURCE.AI,
    // Keep the whole backend answer object (correct + options + model_answer …).
    // Only synthesise { options } when the server sent no answer at all.
    answer: raw?.answer ?? (options.length ? { options } : null),
  }
}

const countFrom = (value, fallback) => {
  const numeric = Number(value)
  return Number.isFinite(numeric) ? numeric : fallback
}

// { reason: count } for a concise "why weren't these imported" summary.
const groupSkipReasons = (skipped = []) => skipped.reduce((counts, item) => {
  const reason = item?.reason || 'unknown'
  counts[reason] = (counts[reason] || 0) + 1
  return counts
}, {})

export function normalizeGenerationResult(payload) {
  const data = unwrapData(payload) || {}
  const rawQuestions = Array.isArray(data.questions)
    ? data.questions
    : (Array.isArray(data.items) ? data.items : [])
  const questions = rawQuestions.map(normalizeGeneratedQuestion)
  const skipped = Array.isArray(data.skipped) ? data.skipped : []

  const totalGenerated = countFrom(data.total_generated, questions.length)
  const totalImported = countFrom(data.total_imported, questions.length)
  const totalRequested = countFrom(data.total_requested, totalGenerated)
  const totalSkipped = countFrom(data.total_skipped, skipped.length)

  // Backend 200 no-op: it generated something but imported nothing because every
  // item already exists / was repeated. Not a failure.
  const benignNoop = totalGenerated > 0
    && totalImported === 0
    && skipped.length > 0
    && skipped.every((item) => BENIGN_SKIP_REASONS.has(item?.reason))

  return {
    message: typeof payload?.message === 'string' ? payload.message : '',
    totalRequested,
    totalGenerated,
    totalImported,
    totalSkipped,
    skipped,
    skipReasons: groupSkipReasons(skipped),
    benignNoop,
    // A real partial import: fewer imported than generated, and not the benign case.
    partial: !benignNoop && totalImported < totalGenerated,
    questions,
    // AiGenerationQuotaService's post-generation snapshot (see
    // DirectQuestionGenerationController) — null only for a caller that
    // predates the quota feature; GenerateWithAiModal falls back to its own
    // last-known quota state when this is absent rather than guessing.
    quota: data.quota && typeof data.quota === 'object' ? data.quota : null,
  }
}

export async function generateQuestionsWithAi(form, { signal } = {}) {
  const payload = await apiRequest(AI_GENERATION_PATH, {
    method: 'POST',
    body: buildGenerationPayload(form),
    timeoutMs: AI_GENERATION_TIMEOUT_MS,
    signal,
  })

  return normalizeGenerationResult(payload)
}

// Server-authoritative quota status (GET /api/questions/ai-generation-quota)
// — Laravel only, never derived locally. Used on page load / refresh so the
// "Generate with AI" button and modal quota box reflect reality even when
// the browser was reloaded mid-cooldown (see AiGenerationQuotaService).
export const AI_GENERATION_QUOTA_PATH = '/api/questions/ai-generation-quota'

export async function fetchAiGenerationQuota({ signal } = {}) {
  const payload = await apiRequest(AI_GENERATION_QUOTA_PATH, { signal })

  return unwrapData(payload)
}

// Integration-audit Step 7: Laravel's streaming counterpart to AI_GENERATION_PATH
// above (POST /api/questions/generate-stream) — never the AI host directly.
// Native EventSource cannot send this request (it only supports GET with no
// body), so this uses fetch()'s ReadableStream reader instead — the same
// (frontend -> Laravel -> AI) contract, just consumed progressively. `apiRequest`
// (axios) isn't used here because axios's browser adapter cannot expose a
// streaming response body; the auth/CSRF handling axios normally does
// (cookie session + XSRF header) is replicated manually below.
export const AI_GENERATION_STREAM_PATH = '/api/questions/generate-stream'

function readXsrfCookie() {
  if (typeof document === 'undefined') return null
  const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)
  return match ? decodeURIComponent(match[1]) : null
}

/**
 * @param {object} form the same generation form shape generateQuestionsWithAi() sends
 * @param {object} options
 * @param {AbortSignal} [options.signal]
 * @param {(event: object) => void} [options.onEvent] called for every SSE frame, including the terminal one
 * @returns {Promise<object>} the same normalized shape generateQuestionsWithAi() resolves with
 */
export async function streamQuestionsWithAi(form, { signal, onEvent } = {}) {
  const xsrfToken = readXsrfCookie()
  const response = await fetch(`${API_BASE_URL}${AI_GENERATION_STREAM_PATH.replace(/^\/api/, '')}`, {
    method: 'POST',
    credentials: 'include',
    headers: {
      'Content-Type': 'application/json',
      Accept: 'text/event-stream',
      ...(xsrfToken ? { 'X-XSRF-TOKEN': xsrfToken } : {}),
    },
    body: JSON.stringify(buildGenerationPayload(form)),
    signal,
  })

  if (!response.ok || !response.body) {
    // A pre-stream failure (auth/validation — see DirectQuestionGenerationController::stream(),
    // which returns a normal JSON error for these before ever opening the SSE
    // response) — mirror http.js's own shape so isValidationFailure()/
    // fieldErrorsFromFailure() work identically to the synchronous path.
    let message = 'Unable to reach the server. Check your connection and API URL.'
    let errorPayload = null
    try {
      errorPayload = await response.json()
      message = errorPayload?.message || message
    } catch {
      // A non-JSON error body (e.g. a proxy error page) keeps the fallback message.
    }
    const failure = new Error(message)
    failure.status = response.status
    failure.errors = errorPayload?.errors
    throw failure
  }

  const reader = response.body.getReader()
  const decoder = new TextDecoder()
  let buffer = ''
  let terminalEvent = null

  const consumeBuffer = () => {
    let boundary
    while ((boundary = buffer.indexOf('\n\n')) !== -1) {
      const frame = buffer.slice(0, boundary)
      buffer = buffer.slice(boundary + 2)
      const dataLine = frame.split('\n').map((line) => line.trim()).find((line) => line.startsWith('data:'))
      if (!dataLine) continue
      const json = dataLine.slice(5).trim()
      if (!json) continue

      let event
      try {
        event = JSON.parse(json)
      } catch {
        continue
      }

      onEvent?.(event)
      if (event?.status === 'completed' || event?.status === 'error') {
        terminalEvent = event
      }
    }
  }

  try {
    while (true) {
      const { done, value } = await reader.read()
      if (done) break
      buffer += decoder.decode(value, { stream: true })
      consumeBuffer()
    }
  } finally {
    try { reader.releaseLock() } catch { /* already released on normal completion */ }
  }

  if (!terminalEvent) {
    throw new Error('The generation stream ended unexpectedly without a result.')
  }

  if (terminalEvent.status === 'error') {
    const failure = new Error(terminalEvent.message || 'Question Bank generation failed.')
    failure.reason = terminalEvent.reason
    throw failure
  }

  // Reuses the exact same normalization the synchronous path uses — the
  // terminal `completed` event is Laravel's importer-shaped payload
  // (DirectQuestionGenerationController::completedEventPayload()), field-for-
  // field identical to AI_GENERATION_PATH's `data`.
  return normalizeGenerationResult({ success: true, message: terminalEvent.message, data: terminalEvent })
}
