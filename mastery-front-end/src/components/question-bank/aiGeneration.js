import { QUESTION_DIFFICULTY } from '../../domain/assessment'

// V1 ships three generation types. Coding is declared here but disabled so a
// later version can flip `enabled` without reshaping the form. Every consumer
// (form fields, payload builder, validation) reads `key` from this registry
// rather than hard-coding the three names.
//
// `key` is the exact wire term sent to Laravel (`mcq` / `true_false` / `essay`)
// and must NOT change — the AI generation contract depends on it. `label` is the
// teacher-facing LMS wording and is intentionally different: `mcq` presents as
// "Single Choice" and `essay` as "Open Response" (the canonical Laravel types
// these map to). Mapping key -> canonical question type stays the backend's job.
export const GENERATION_TYPES = Object.freeze([
  { key: 'mcq', label: 'Single Choice', enabled: true },
  { key: 'true_false', label: 'True / False', enabled: true },
  { key: 'essay', label: 'Open Response', enabled: true },
  { key: 'coding', label: 'Coding', enabled: false },
])

export const ENABLED_GENERATION_TYPES = GENERATION_TYPES.filter((type) => type.enabled)

// Canonical Laravel terminology. The AI service's internal "normal" is Laravel's
// concern to map; it must never appear in this UI.
export const GENERATION_DIFFICULTIES = Object.freeze([
  { key: QUESTION_DIFFICULTY.EASY, label: 'Easy' },
  { key: QUESTION_DIFFICULTY.MEDIUM, label: 'Medium' },
  { key: QUESTION_DIFFICULTY.HARD, label: 'Hard' },
])

const zeroed = (entries) => Object.fromEntries(entries.map((entry) => [entry.key, 0]))

export function createEmptyGenerationForm() {
  return {
    topic_id: '',
    session_ids: [],
    total_questions: 10,
    difficulty: zeroed(GENERATION_DIFFICULTIES),
    types: zeroed(ENABLED_GENERATION_TYPES),
  }
}

// Counts arrive from number inputs, so they are strings until they are read.
export const countValue = (value) => {
  const numeric = Number(value)
  return Number.isFinite(numeric) ? numeric : 0
}

export const sumCounts = (counts = {}) =>
  Object.values(counts).reduce((total, value) => total + countValue(value), 0)

const hasNegative = (counts = {}) => Object.values(counts).some((value) => countValue(value) < 0)

const hasFraction = (counts = {}) => Object.values(counts).some((value) => !Number.isInteger(countValue(value)))

/**
 * Returns the first problem with the configuration, or '' when it is valid.
 *
 * An empty `session_ids` is valid and means "all sessions for the selected
 * module" — the backend contract allows it, so the picker never forces a choice.
 */
export function validateGenerationForm(form) {
  if (!form.topic_id) return 'Select a topic before generating questions.'

  const total = countValue(form.total_questions)
  if (!Number.isInteger(total) || total < 1) return 'Total questions must be a whole number greater than zero.'

  if (hasNegative(form.difficulty) || hasNegative(form.types)) return 'Counts cannot be negative.'
  if (hasFraction(form.difficulty) || hasFraction(form.types)) return 'Counts must be whole numbers.'

  const unsupported = Object.keys(form.types).find(
    (key) => !ENABLED_GENERATION_TYPES.some((type) => type.key === key),
  )
  if (unsupported) return `"${unsupported}" is not a supported question type.`

  const difficultyTotal = sumCounts(form.difficulty)
  if (difficultyTotal !== total) {
    return `Difficulty counts add up to ${difficultyTotal}, but the total is ${total}.`
  }

  const typeTotal = sumCounts(form.types)
  if (typeTotal !== total) {
    return `Question type counts add up to ${typeTotal}, but the total is ${total}.`
  }

  return ''
}
