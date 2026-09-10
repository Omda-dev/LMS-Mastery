import { QUESTION_DIFFICULTY, QUESTION_SOURCE, QUESTION_TYPE } from '../../domain/assessment'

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
}

export function createEmptyQuestionForm() {
  return {
    text: '',
    type: QUESTION_TYPE.SINGLE_CHOICE,
    topic_id: '',
    difficulty: QUESTION_DIFFICULTY.MEDIUM,
    marks: 1,
    language: 'en',
    source: QUESTION_SOURCE.HUMAN,
    generation_brief: '',
    explanation: '',
    optionsText: '',
    correctText: '',
    starterCode: '',
    rubric: '',
  }
}

export function createQuestionForm(question) {
  if (!question) return createEmptyQuestionForm()
  return {
    text: question.text || '',
    type: question.type,
    topic_id: question.topic_id,
    difficulty: question.difficulty,
    marks: question.marks,
    language: question.language,
    source: question.source,
    generation_brief: question.generation_brief || '',
    explanation: question.explanation || '',
    optionsText: (question.answer?.options || []).join('\n'),
    correctText: Array.isArray(question.answer?.correct) ? question.answer.correct.join(', ') : String(question.answer?.correct ?? question.answer?.model_answer ?? ''),
    starterCode: question.answer?.starter_code || '',
    rubric: question.answer?.rubric || '',
  }
}

function cleanList(value, separator) {
  return value.split(separator).map((item) => item.trim()).filter(Boolean)
}

export function createAnswerPayload(form) {
  if (form.type === QUESTION_TYPE.SINGLE_CHOICE) return { options: cleanList(form.optionsText, '\n'), correct: form.correctText.trim() }
  if (form.type === QUESTION_TYPE.MULTIPLE_RESPONSE) return { options: cleanList(form.optionsText, '\n'), correct: cleanList(form.correctText, ',') }
  if (form.type === QUESTION_TYPE.TRUE_FALSE) return { correct: form.correctText === 'true' }
  if (form.type === QUESTION_TYPE.SHORT_ANSWER || form.type === QUESTION_TYPE.OPEN_RESPONSE) return { model_answer: form.correctText.trim() }
  if (form.type === QUESTION_TYPE.NUMERIC) return { correct: form.correctText }
  return { starter_code: form.starterCode, rubric: form.rubric.trim() }
}
