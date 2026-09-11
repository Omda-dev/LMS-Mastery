import { QUESTION_DIFFICULTY, QUESTION_TYPE } from '../../domain/assessment'

export const TYPE_LABELS = {
  single_choice: 'Single Choice',
  multiple_response: 'Multiple Response',
  true_false: 'True / False',
  short_answer: 'Short Answer',
  open_response: 'Open Response',
  numeric: 'Numeric',
  code: 'Code',
}

export const STATUS_TONES = {
  draft: 'slate',
  in_review: 'amber',
  approved: 'mint',
  rejected: 'rose',
  retired: 'slate',
  archived: 'slate',
}

// Phase QB-UX-1/2, Part I: Code is not a supported Manual Create mode yet
// (V2) — every OTHER canonical type may be freely chosen. An existing
// stored Code question must still display/remain editable (see
// `availableTypeOptions` below), so the enum itself is never touched.
const MANUAL_CREATE_TYPES = Object.values(QUESTION_TYPE).filter((type) => type !== QUESTION_TYPE.CODE)

// The Type <select>'s option list: every manual-authorable type, plus the
// current question's own type if it's already Code (so an existing Code
// question's editor never shows a blank/invalid selection).
export function availableTypeOptions(currentType) {
  return currentType === QUESTION_TYPE.CODE ? [...MANUAL_CREATE_TYPES, QUESTION_TYPE.CODE] : MANUAL_CREATE_TYPES
}

// Phase QB-UX-1/2, product decisions 5 & 6: `source` and `marks` are no
// longer part of the user-facing form at all — source is always decided
// server-side (QuestionController::store()), and marks is submitted as a
// fixed internal compatibility placeholder the user never sees or edits
// (see QuestionEditor.jsx's submit()). Neither lives in this form state.
export function createEmptyQuestionForm() {
  return {
    text: '',
    type: QUESTION_TYPE.SINGLE_CHOICE,
    topic_id: '',
    difficulty: QUESTION_DIFFICULTY.MEDIUM,
    language: 'en',
    options: ['', ''],
    correctOption: '',
    correctOptions: [],
    correctText: '',
    starterCode: '',
    rubric: '',
    explanation: '',
  }
}

export function createQuestionForm(question) {
  if (!question) return createEmptyQuestionForm()

  const options = Array.isArray(question.answer?.options) && question.answer.options.length
    ? question.answer.options
    : ['', '']
  const rawCorrect = question.answer?.correct

  return {
    text: question.text || '',
    type: question.type,
    topic_id: question.topic_id,
    difficulty: question.difficulty,
    language: question.language || 'en',
    options,
    correctOption: typeof rawCorrect === 'string' ? rawCorrect : '',
    correctOptions: Array.isArray(rawCorrect) ? rawCorrect : [],
    correctText: typeof rawCorrect === 'boolean'
      ? String(rawCorrect)
      : String(rawCorrect ?? question.answer?.model_answer ?? ''),
    starterCode: question.answer?.starter_code || '',
    rubric: question.answer?.rubric || '',
    explanation: question.explanation || '',
  }
}

// Same "drop blank entries" semantics as the backend's ValidatesQuestionAnswer
// trait (cleanOptions()) — kept in lock-step so client-side pre-validation
// never disagrees with what the server will actually accept.
export function cleanOptionsList(options) {
  return (Array.isArray(options) ? options : []).map((option) => String(option ?? '').trim()).filter(Boolean)
}

export function createAnswerPayload(form) {
  if (form.type === QUESTION_TYPE.SINGLE_CHOICE) {
    return { options: cleanOptionsList(form.options), correct: form.correctOption.trim() }
  }
  if (form.type === QUESTION_TYPE.MULTIPLE_RESPONSE) {
    const cleaned = cleanOptionsList(form.options)
    return { options: cleaned, correct: form.correctOptions.filter((option) => cleaned.includes(option)) }
  }
  if (form.type === QUESTION_TYPE.TRUE_FALSE) return { correct: form.correctText === 'true' }
  if (form.type === QUESTION_TYPE.SHORT_ANSWER || form.type === QUESTION_TYPE.OPEN_RESPONSE) {
    return { model_answer: form.correctText.trim() }
  }
  if (form.type === QUESTION_TYPE.NUMERIC) return { correct: form.correctText }
  return { starter_code: form.starterCode, rubric: form.rubric.trim() }
}

// Phase QB-UX-1/2, Part L: the "immediately knowable" rules mirrored from
// ValidatesQuestionAnswer — never a rule Laravel doesn't already enforce,
// only front-loaded so the user sees it before a round trip.
export function validateQuestionClientSide(form) {
  const errors = {}
  if (!String(form.text || '').trim()) errors.text = 'Question text is required.'
  if (!form.topic_id) errors.topic_id = 'Topic is required.'
  if (!form.type) errors.type = 'Type is required.'
  if (!form.difficulty) errors.difficulty = 'Difficulty is required.'
  if (!form.language) errors.language = 'Language is required.'

  if (form.type === QUESTION_TYPE.SINGLE_CHOICE) {
    const cleaned = cleanOptionsList(form.options)
    if (cleaned.length < 2) errors['answer.options'] = 'Add at least two options.'
    if (!form.correctOption.trim() || !cleaned.includes(form.correctOption.trim())) {
      errors['answer.correct'] = 'Select the correct option.'
    }
  } else if (form.type === QUESTION_TYPE.MULTIPLE_RESPONSE) {
    const cleaned = cleanOptionsList(form.options)
    if (cleaned.length < 2) errors['answer.options'] = 'Add at least two options.'
    if (form.correctOptions.filter((option) => cleaned.includes(option)).length === 0) {
      errors['answer.correct'] = 'Select at least one correct option.'
    }
  } else if (form.type === QUESTION_TYPE.TRUE_FALSE) {
    if (form.correctText !== 'true' && form.correctText !== 'false') errors['answer.correct'] = 'Select True or False.'
  } else if (form.type === QUESTION_TYPE.NUMERIC) {
    if (form.correctText === '' || Number.isNaN(Number(form.correctText))) {
      errors['answer.correct'] = 'Enter a numeric correct answer.'
    }
  } else if (form.type === QUESTION_TYPE.SHORT_ANSWER) {
    if (!form.correctText.trim()) errors['answer.model_answer'] = 'An expected/accepted answer is required.'
  } else if (form.type === QUESTION_TYPE.OPEN_RESPONSE) {
    if (!form.correctText.trim()) errors['answer.model_answer'] = 'A model answer / grading guidance is required.'
  } else if (form.type === QUESTION_TYPE.CODE) {
    if (!form.rubric.trim()) errors['answer.rubric'] = 'A grading rubric is required.'
  }

  return errors
}
