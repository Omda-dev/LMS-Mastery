import { QUESTION_DIFFICULTY } from '../../domain/assessment'

// Integration-audit Step 4: all 7 canonical Laravel question types are
// deliberately requestable. `key` is the exact wire term sent to Laravel's
// `types` map — the canonical QuestionType value itself, matching both
// DirectGenerateQuestionsRequest::types() and the AI Question Bank's own
// documented `question_type_counts` contract (AI/QB
// app/api/question_bank.py's DirectGenerationRequest.question_type_counts
// example; confirmed end to end by AI/QB
// tests/test_canonical_types_contract.py's
// test_direct_generation_all_7_canonical_types_contract(), which sends these
// exact 7 keys). There is no more coarse mcq/essay/coding remapping on
// either side — Laravel forwards these keys through unchanged
// (QuestionBankGenerationRequestBuilder). Every consumer (form fields,
// payload builder, validation) reads `key` from this registry rather than
// hard-coding the type names.
export const GENERATION_TYPES = Object.freeze([
  { key: 'single_choice', label: 'Single Choice', enabled: true },
  { key: 'multiple_response', label: 'Multiple Response', enabled: true },
  { key: 'true_false', label: 'True / False', enabled: true },
  { key: 'short_answer', label: 'Short Answer', enabled: true },
  { key: 'numeric', label: 'Numeric', enabled: true },
  { key: 'open_response', label: 'Open Response', enabled: true },
  { key: 'code', label: 'Code', enabled: true },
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

// Counts arrive from number inputs, so they are strings until they are read.
export const countValue = (value) => {
  const numeric = Number(value)
  return Number.isFinite(numeric) ? numeric : 0
}

export const sumCounts = (counts = {}) =>
  Object.values(counts).reduce((total, value) => total + countValue(value), 0)

// Phase QB-UX-3: one topic card's own easy/medium/hard subtotal.
export const topicSubtotal = (topic) => sumCounts(topic?.difficulty)

// The single source of truth for "how many questions in total" — always
// DERIVED from the selected topics, never independently editable (Part G:
// "prefer deriving total_questions from per-topic counts... rather than
// requiring users to maintain three mathematically-equivalent totals").
export const derivedTotalQuestions = (topics = []) =>
  topics.reduce((total, topic) => total + topicSubtotal(topic), 0)

// A stable per-card React key, independent of the (user-editable) topic_id
// selection itself, so removing/re-adding a topic never collides on key.
let topicKeySeed = 0
const nextTopicKey = () => `topic-${++topicKeySeed}-${Math.random().toString(36).slice(2, 8)}`

export function createEmptyTopicEntry(topicId = '') {
  return {
    key: nextTopicKey(),
    topic_id: topicId,
    session_ids: [],
    difficulty: zeroed(GENERATION_DIFFICULTIES),
  }
}

export function createEmptyGenerationForm() {
  return {
    topics: [],
    types: zeroed(ENABLED_GENERATION_TYPES),
  }
}

// The exact request body DirectGenerateQuestionsRequest validates:
// { academic_context: { topics: [...] }, total_questions, types }.
export function buildGenerationPayload(form) {
  const topics = (form.topics || []).map((topic) => ({
    topic_id: topic.topic_id,
    // [] / omitted = "all sessions for that topic's module". Values are the
    // AI-compatible sessions_chatbot ids from /api/academic/modules (e.g.
    // "1_0"), never academic_nodes UUIDs.
    session_ids: [...(topic.session_ids || [])],
    difficulty: {
      easy: countValue(topic.difficulty?.easy),
      medium: countValue(topic.difficulty?.medium),
      hard: countValue(topic.difficulty?.hard),
    },
  }))

  // Every type key is always sent, including zeros — the Laravel contract
  // requires all 7 canonical types and treats 0 as a valid choice.
  const types = Object.fromEntries(
    ENABLED_GENERATION_TYPES.map((type) => [type.key, countValue(form.types?.[type.key])]),
  )

  return {
    academic_context: { topics },
    total_questions: derivedTotalQuestions(form.topics || []),
    types,
  }
}

const hasNegative = (counts = {}) => Object.values(counts).some((value) => countValue(value) < 0)
const hasFraction = (counts = {}) => Object.values(counts).some((value) => !Number.isInteger(countValue(value)))

/**
 * Client-side "immediately knowable" pre-validation, mirroring
 * DirectGenerateQuestionsRequest exactly (never a stricter rule than
 * Laravel's own). Returns a Laravel-422-shaped error object — the SAME key
 * convention the backend uses (`academic_context.topics.{i}.{field}`,
 * `types`) — so the modal can render both client and server errors through
 * one identical inline-error code path. Empty object = valid.
 */
export function validateGenerationForm(form) {
  const errors = {}
  const topics = form.topics || []

  if (topics.length === 0) {
    errors['academic_context.topics'] = 'Select at least one topic before generating questions.'
    return errors
  }

  const seenTopicIds = new Set()
  topics.forEach((topic, index) => {
    if (!topic.topic_id) {
      errors[`academic_context.topics.${index}.topic_id`] = 'Choose a topic for this card.'
      return
    }
    if (seenTopicIds.has(topic.topic_id)) {
      errors[`academic_context.topics.${index}.topic_id`] = 'This topic is already selected in another card.'
      return
    }
    seenTopicIds.add(topic.topic_id)

    if (hasNegative(topic.difficulty) || hasFraction(topic.difficulty)) {
      errors[`academic_context.topics.${index}.difficulty`] = 'Counts must be whole numbers, zero or greater.'
    } else if (topicSubtotal(topic) < 1) {
      errors[`academic_context.topics.${index}.difficulty`] = 'This topic needs at least one question (Easy + Medium + Hard > 0).'
    }
  })
  if (Object.keys(errors).length > 0) return errors

  if (hasNegative(form.types) || hasFraction(form.types)) {
    errors.types = 'Counts must be whole numbers, zero or greater.'
    return errors
  }

  const unsupported = Object.keys(form.types || {}).find(
    (key) => !ENABLED_GENERATION_TYPES.some((type) => type.key === key),
  )
  if (unsupported) {
    errors.types = `"${unsupported}" is not a supported question type.`
    return errors
  }

  const total = derivedTotalQuestions(topics)
  if (!Number.isInteger(total) || total < 1 || total > 100) {
    errors['academic_context.topics'] = 'Total questions across all selected topics must be between 1 and 100.'
    return errors
  }

  const typeTotal = sumCounts(form.types)
  if (typeTotal !== total) {
    errors.types = `Question type counts add up to ${typeTotal}, but the topic total is ${total}.`
  }

  return errors
}
