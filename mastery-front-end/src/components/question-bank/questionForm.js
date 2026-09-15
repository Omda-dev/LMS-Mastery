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

// Code V2. Mirrors config('code_execution.languages') on the backend — the
// one allowlist ValidatesQuestionAnswer actually enforces. Kept in sync by
// hand (same pattern TYPE_LABELS already uses for QuestionType); an
// out-of-sync addition here would just be rejected server-side with a
// clear 422, never silently accepted.
export const CODE_LANGUAGE_OPTIONS = [
  { value: '', label: 'Not set (manual review only)' },
  { value: 'python', label: 'Python 3' },
  { value: 'javascript', label: 'JavaScript (Node.js)' },
  { value: 'php', label: 'PHP' },
]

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
    // Code V2: optional execution config. `codeTests` is one unified list
    // ({input, expected_output, visible}) split into coding_config's
    // visible_tests/hidden_tests only when building the submit payload —
    // simpler to edit as one list than two. Leaving language unset (the
    // default, and the only option for every question authored before
    // Code V2) keeps the question on manual review, exactly as today.
    codingLanguage: '',
    codeTests: [],
    explanation: '',
    // Integration-audit Step 11: optional, numeric-only. Both blank means
    // "no tolerance configured" (grading falls back to its own default) /
    // "no unit label" — never required, never invented for an existing
    // question that has neither.
    tolerance: '',
    unit: '',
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
    codingLanguage: question.answer?.coding_config?.language || '',
    codeTests: [
      ...(Array.isArray(question.answer?.coding_config?.visible_tests)
        ? question.answer.coding_config.visible_tests.map((test) => ({ input: test?.input || '', expected_output: test?.expected_output ?? '', visible: true }))
        : []),
      ...(Array.isArray(question.answer?.coding_config?.hidden_tests)
        ? question.answer.coding_config.hidden_tests.map((test) => ({ input: test?.input || '', expected_output: test?.expected_output ?? '', visible: false }))
        : []),
    ],
    explanation: question.explanation || '',
    tolerance: question.answer?.tolerance != null ? String(question.answer.tolerance) : '',
    unit: question.answer?.unit || '',
  }
}

// Diploma → Topic cascading scope: editing an existing question only ever
// stores its topic_id (question.topic_id — diploma is never persisted, see
// the audit), so the Diploma <select> has to be reverse-derived by looking
// the topic up in the already-loaded flat topics list. Returns '' (never
// throws) when the topic can't be found there yet — QuestionEditor then
// simply leaves Diploma unselected rather than corrupting form state, and
// the user can pick one explicitly.
export function deriveDiplomaIdFromTopic(topicId, topics) {
  if (!topicId) return ''
  const topic = (Array.isArray(topics) ? topics : []).find((entry) => entry.id === topicId)
  return topic?.diploma_node_id || ''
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
  if (form.type === QUESTION_TYPE.NUMERIC) {
    const payload = { correct: form.correctText.trim() }
    // Both stay entirely absent from the payload when left blank — an
    // omitted key is what ValidatesQuestionAnswer treats as "not configured",
    // never a falsy-but-present 0/''.
    if (String(form.tolerance).trim() !== '') payload.tolerance = Number(form.tolerance)
    if (form.unit.trim() !== '') payload.unit = form.unit.trim()
    return payload
  }
  if (form.type === QUESTION_TYPE.CODE) {
    const payload = { starter_code: form.starterCode, rubric: form.rubric.trim() }
    const codingConfig = {}
    if (form.codingLanguage) codingConfig.language = form.codingLanguage

    const toTest = (test) => ({ input: String(test.input ?? ''), expected_output: String(test.expected_output).trim() })
    const filled = (Array.isArray(form.codeTests) ? form.codeTests : []).filter((test) => String(test.expected_output ?? '').trim() !== '')
    const visibleTests = filled.filter((test) => test.visible).map(toTest)
    const hiddenTests = filled.filter((test) => !test.visible).map(toTest)
    if (visibleTests.length) codingConfig.visible_tests = visibleTests
    if (hiddenTests.length) codingConfig.hidden_tests = hiddenTests

    if (Object.keys(codingConfig).length) payload.coding_config = codingConfig
    return payload
  }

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
    if (String(form.tolerance).trim() !== '' && (Number.isNaN(Number(form.tolerance)) || Number(form.tolerance) < 0)) {
      errors['answer.tolerance'] = 'Tolerance must be zero or greater.'
    }
    if (form.unit.length > 32) {
      errors['answer.unit'] = 'Unit must be 32 characters or fewer.'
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
