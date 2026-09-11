export const QUESTION_TYPE = Object.freeze({
  SINGLE_CHOICE: 'single_choice',
  MULTIPLE_RESPONSE: 'multiple_response',
  TRUE_FALSE: 'true_false',
  SHORT_ANSWER: 'short_answer',
  // Canonical Laravel type for AI-generated essay questions (QuestionType::OPEN_RESPONSE).
  // Answer shape matches SHORT_ANSWER: { model_answer: string }.
  OPEN_RESPONSE: 'open_response',
  NUMERIC: 'numeric',
  CODE: 'code',
})

export const QUESTION_DIFFICULTY = Object.freeze({
  EASY: 'easy',
  MEDIUM: 'medium',
  HARD: 'hard',
})

export const QUESTION_STATUS = Object.freeze({
  DRAFT: 'draft',
  IN_REVIEW: 'in_review',
  APPROVED: 'approved',
  REJECTED: 'rejected',
  RETIRED: 'retired',
})

export const QUESTION_SOURCE = Object.freeze({
  HUMAN: 'human',
  AI: 'ai',
})

export const ASSESSMENT_TYPE = Object.freeze({
  DIAGNOSTIC_PLACEMENT: 'diagnostic_placement',
  PRACTICE_QUIZ: 'practice_quiz',
  SESSION_QUIZ: 'session_quiz',
  COURSE_EXAM: 'course_exam',
  DIPLOMA_FINAL_EXAM: 'diploma_final_exam',
})

export const ACADEMIC_LEVEL = Object.freeze({
  SESSION: 'session',
  COURSE: 'course',
  DIPLOMA: 'diploma',
})

const GRADED_ASSESSMENT_TYPES = new Set([
  ASSESSMENT_TYPE.SESSION_QUIZ,
  ASSESSMENT_TYPE.COURSE_EXAM,
  ASSESSMENT_TYPE.DIPLOMA_FINAL_EXAM,
])

export const isGradedAssessmentType = (type) => GRADED_ASSESSMENT_TYPES.has(type)

export const isGradedEligibleQuestion = (status) => status === QUESTION_STATUS.APPROVED

// Teacher-facing canonical labels. `medium` difficulty presents as "Normal".
export const QUESTION_TYPE_LABELS = Object.freeze({
  single_choice: 'Single Choice',
  multiple_response: 'Multiple Response',
  true_false: 'True / False',
  short_answer: 'Short Answer',
  open_response: 'Open Response',
  numeric: 'Numeric',
  code: 'Code',
})

export const DIFFICULTY_LABELS = Object.freeze({ easy: 'Easy', medium: 'Normal', hard: 'Hard' })

/**
 * Reorders an options array by `option_order` — a permutation of option indices
 * (numbers or numeric strings) produced by DeterministicAssemblyService and
 * stored on assessment_form_questions. The stored options array is never mutated.
 *
 * This is the single source of truth for option display order; ExamPlayer
 * (student delivery) and the Form Assembly preview both call it so the preview
 * matches exactly what the student receives.
 */
export function applyOptionOrder(options, optionOrder) {
  const list = Array.isArray(options) ? options : []
  if (!Array.isArray(optionOrder) || optionOrder.length === 0) return list
  return optionOrder
    .map((entry) => {
      if (typeof entry === 'number' || (typeof entry === 'string' && /^\d+$/.test(entry))) {
        return list[Number(entry)]
      }
      if (list.includes(entry)) return entry
      const asValue = (option) => (option && typeof option === 'object'
        ? String(option.value ?? option.id ?? option.key ?? option.label ?? option.text ?? '')
        : String(option))
      return list.find((option) => asValue(option) === String(entry)) ?? entry
    })
    .filter((option) => option !== undefined && option !== null && option !== '')
}
