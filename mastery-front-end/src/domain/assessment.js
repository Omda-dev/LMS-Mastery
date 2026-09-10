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
