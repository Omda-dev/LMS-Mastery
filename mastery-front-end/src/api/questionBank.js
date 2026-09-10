import { ENABLED_GENERATION_TYPES, countValue } from '../components/question-bank/aiGeneration'
import { QUESTION_SOURCE, QUESTION_STATUS } from '../domain/assessment'
import { apiRequest } from './http'
import { unwrapData } from './unwrap'

// The single place that knows the Laravel AI-generation contract.
//
// Backend Phase 2/3 is being implemented separately, so the path below and both
// payload shapes are PROVISIONAL. When the final contract lands, this file is
// the only one that changes — UI components never see the raw request or
// response. The request always goes to Laravel: the frontend must never reach
// the Question Bank FastAPI service directly.
export const AI_GENERATION_PATH = '/api/questions/generate'

// Generation runs an LLM over course material, so it needs far longer than the
// 30s default in http.js.
export const AI_GENERATION_TIMEOUT_MS = 180000

export function buildGenerationPayload(form) {
  const types = Object.fromEntries(
    ENABLED_GENERATION_TYPES
      .map((type) => [type.key, countValue(form.types?.[type.key])])
      .filter(([, count]) => count > 0),
  )

  return {
    academic_context: {
      topic_id: form.topic_id,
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
    difficulty: raw?.difficulty ?? '',
    marks: raw?.marks ?? 1,
    language: raw?.language ?? 'en',
    // Generated questions enter the existing review workflow; they are never
    // approved at this point. Trust the server if it says otherwise, but never
    // invent a status.
    status: raw?.status ?? QUESTION_STATUS.IN_REVIEW,
    source: raw?.source ?? QUESTION_SOURCE.AI,
    answer: options.length ? { options } : (raw?.answer ?? null),
  }
}

const countFrom = (value, fallback) => {
  const numeric = Number(value)
  return Number.isFinite(numeric) ? numeric : fallback
}

export function normalizeGenerationResult(payload) {
  const data = unwrapData(payload) || {}
  const rawQuestions = Array.isArray(data.questions)
    ? data.questions
    : (Array.isArray(data.items) ? data.items : [])
  const questions = rawQuestions.map(normalizeGeneratedQuestion)

  const totalGenerated = countFrom(data.total_generated, questions.length)
  const totalImported = countFrom(data.total_imported, totalGenerated)

  return {
    message: typeof payload?.message === 'string' ? payload.message : '',
    totalGenerated,
    totalImported,
    // Laravel may import fewer than it generated; the UI says so rather than
    // silently reporting success for everything.
    partial: totalImported < totalGenerated,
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
