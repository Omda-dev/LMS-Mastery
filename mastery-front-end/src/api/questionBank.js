import { ENABLED_GENERATION_TYPES, countValue } from '../components/question-bank/aiGeneration'
import { QUESTION_SOURCE, QUESTION_STATUS } from '../domain/assessment'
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

export function buildGenerationPayload(form) {
  // Every difficulty and type key is always sent, including zeros — the Laravel
  // contract requires all three keys of each and treats 0 as a valid choice.
  const types = Object.fromEntries(
    ENABLED_GENERATION_TYPES.map((type) => [type.key, countValue(form.types?.[type.key])]),
  )

  return {
    academic_context: {
      topic_id: form.topic_id,
      // [] / omitted = "all sessions for the module". Values are the AI-compatible
      // sessions_chatbot ids from /api/academic/modules (e.g. "1_0"), never
      // academic_nodes UUIDs.
      session_ids: [...(form.session_ids || [])],
    },
    total_questions: countValue(form.total_questions),
    difficulty: {
      easy: countValue(form.difficulty?.easy),
      medium: countValue(form.difficulty?.medium),
      hard: countValue(form.difficulty?.hard),
    },
    types,
  }
}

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
