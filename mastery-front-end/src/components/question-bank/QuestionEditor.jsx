import { Plus, X } from 'lucide-react'
import { useEffect, useState } from 'react'
import { listTopics, createQuestion, updateQuestion } from '../../api/assessmentCore'
import { QUESTION_DIFFICULTY, QUESTION_TYPE } from '../../domain/assessment'
import { errorRingClass, fieldErrorsFromFailure, focusFirstError, isValidationFailure } from '../../domain/formErrors'
import { OpenTopicTaxonomyButton } from '../topics'
import { FieldError, Modal } from '../ui'
import {
  availableTypeOptions,
  CODE_LANGUAGE_OPTIONS,
  createAnswerPayload,
  createEmptyQuestionForm,
  createQuestionForm,
  deriveDiplomaIdFromTopic,
  TYPE_LABELS,
  validateQuestionClientSide,
} from './questionForm'
import { isTopicSelectDisabled, topicSelectionState, TOPIC_SELECT_STATE } from './topicSelection'

const inputClass = 'mt-1.5 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm outline-none transition focus:border-mint-400 focus:ring-4 focus:ring-teal-500/5'
const labelClass = 'text-xs font-bold text-slate-700'
const sectionLabelClass = 'text-[11px] font-bold uppercase tracking-wider text-slate-400'

// Phase QB-UX-1/2, product decision 6: manual authoring never shows a Marks
// field — the backend still requires a positive `marks` value (Marks
// architecture waits for M-2), so this fixed, invisible placeholder is what
// actually gets submitted. It is never shown, described, or editable, and it
// is not the question's real final assessment mark — that remains a
// separate, Assessment/Form-specific concern entirely untouched here.
const MARKS_PLACEHOLDER = 1

export function QuestionEditor({ question, topics, diplomas = [], busy, onClose, onSaved, onNavigate }) {
  const editing = Boolean(question)
  const [form, setForm] = useState(() => createQuestionForm(question))
  const [error, setError] = useState('')
  // Inline field errors — client-side "immediately knowable" checks merged
  // with Laravel's mapped 422 response. Kept separate from `error`, which
  // stays reserved for network/500/unexpected-failure banners (same pattern
  // established for the Assessment editor).
  const [fieldErrors, setFieldErrors] = useState({})

  // Diploma → Topic cascading scope. When editing, the Diploma is derived
  // once from the existing question's topic (never persisted itself — see
  // the audit) so the user isn't forced to reselect it just to open a
  // question. `topics` (the full flat list, unchanged prop) is only used for
  // that one derivation; the actual Topic <select> options come from the
  // diploma-scoped fetch below.
  const [diplomaId, setDiplomaId] = useState(() => deriveDiplomaIdFromTopic(question?.topic_id, topics))
  const [topicOptions, setTopicOptions] = useState([])
  const [loadingTopics, setLoadingTopics] = useState(false)
  const [topicsError, setTopicsError] = useState('')

  useEffect(() => {
    if (!diplomaId) {
      setTopicOptions([])
      setTopicsError('')
      return undefined
    }
    let cancelled = false
    setLoadingTopics(true)
    setTopicsError('')
    listTopics({ diploma_node_id: diplomaId })
      .then((items) => { if (!cancelled) setTopicOptions(Array.isArray(items) ? items : items?.items || []) })
      .catch((failure) => { if (!cancelled) setTopicsError(failure.message || 'Unable to load topics for this diploma.') })
      .finally(() => { if (!cancelled) setLoadingTopics(false) })
    return () => { cancelled = true }
  }, [diplomaId])

  const topicState = topicSelectionState({ diplomaId, loading: loadingTopics, optionCount: topicOptions.length })
  const topicPlaceholder = topicState === TOPIC_SELECT_STATE.NO_DIPLOMA
    ? 'Select diploma first'
    : topicState === TOPIC_SELECT_STATE.LOADING
      ? 'Loading topics...'
      : topicState === TOPIC_SELECT_STATE.EMPTY
        ? 'No topics available for this diploma.'
        : 'Select topic'

  const clearFieldError = (...keys) => setFieldErrors((current) => {
    if (!keys.some((key) => current[key])) return current
    const next = { ...current }
    keys.forEach((key) => delete next[key])
    return next
  })

  const changeDiploma = (event) => {
    const value = event.target.value
    setDiplomaId(value)
    // Changing diploma always clears the previous topic — a topic from the
    // old diploma must never remain selected against the new scope.
    setForm((current) => ({ ...current, topic_id: '' }))
    clearFieldError('topic_id')
  }

  const set = (key) => (event) => {
    const value = event.target.value
    setForm((current) => ({ ...current, [key]: value }))
    clearFieldError(key)
  }

  const changeType = (event) => {
    const type = event.target.value
    setForm((current) => ({
      ...current,
      type,
      // A clean slate per type avoids stale answer data from a previous
      // selection quietly resurfacing if the user switches back and forth.
      options: ['', ''],
      correctOption: '',
      correctOptions: [],
      correctText: '',
      starterCode: '',
      rubric: '',
      codingLanguage: '',
      codeTests: [],
    }))
    clearFieldError('type', 'answer', 'answer.options', 'answer.correct', 'answer.model_answer', 'answer.rubric')
  }

  // Code V2 test-case editor: one unified list, split into
  // coding_config.visible_tests / hidden_tests only when the payload is
  // built (see questionForm.js's createAnswerPayload).
  const addCodeTest = () => setForm((current) => ({
    ...current,
    codeTests: [...current.codeTests, { input: '', expected_output: '', visible: false }],
  }))
  const updateCodeTest = (index, patch) => setForm((current) => ({
    ...current,
    codeTests: current.codeTests.map((test, i) => (i === index ? { ...test, ...patch } : test)),
  }))
  const removeCodeTest = (index) => setForm((current) => ({
    ...current,
    codeTests: current.codeTests.filter((_, i) => i !== index),
  }))

  const addOption = () => setForm((current) => ({ ...current, options: [...current.options, ''] }))

  const updateOption = (index, value) => {
    setForm((current) => {
      const oldValue = current.options[index]
      return {
        ...current,
        options: current.options.map((option, i) => (i === index ? value : option)),
        correctOption: current.correctOption === oldValue ? value : current.correctOption,
        correctOptions: current.correctOptions.map((option) => (option === oldValue ? value : option)),
      }
    })
    clearFieldError('answer.options', 'answer.correct', 'answer')
  }

  const removeOption = (index) => {
    setForm((current) => {
      if (current.options.length <= 2) return current
      const removedValue = current.options[index]
      return {
        ...current,
        options: current.options.filter((_, i) => i !== index),
        correctOption: current.correctOption === removedValue ? '' : current.correctOption,
        correctOptions: current.correctOptions.filter((option) => option !== removedValue),
      }
    })
    clearFieldError('answer.options', 'answer.correct', 'answer')
  }

  const setCorrectOption = (value) => {
    setForm((current) => ({ ...current, correctOption: value }))
    clearFieldError('answer.correct', 'answer')
  }

  const toggleCorrectOption = (value) => {
    setForm((current) => ({
      ...current,
      correctOptions: current.correctOptions.includes(value)
        ? current.correctOptions.filter((option) => option !== value)
        : [...current.correctOptions, value],
    }))
    clearFieldError('answer.correct', 'answer')
  }

  const submit = async (event) => {
    event.preventDefault()
    setError('')

    const clientErrors = validateQuestionClientSide(form)
    if (Object.keys(clientErrors).length > 0) {
      setFieldErrors(clientErrors)
      focusFirstError(clientErrors)
      return
    }

    setFieldErrors({})
    const payload = {
      text: form.text.trim(),
      type: form.type,
      topic_id: form.topic_id,
      difficulty: form.difficulty,
      language: form.language,
      explanation: form.explanation.trim() || null,
      answer: createAnswerPayload(form),
      // Internal compatibility placeholder — see MARKS_PLACEHOLDER above.
      marks: MARKS_PLACEHOLDER,
    }

    try {
      const saved = editing ? await updateQuestion(question.id, payload) : await createQuestion(payload)
      onSaved(saved)
    } catch (failure) {
      if (isValidationFailure(failure)) {
        const mapped = fieldErrorsFromFailure(failure)
        setFieldErrors(mapped)
        focusFirstError(mapped)
      } else {
        setError(failure.message)
      }
    }
  }

  const cls = (name) => `${inputClass}${errorRingClass(Boolean(fieldErrors[name]))}`
  const describedBy = (name) => (fieldErrors[name] ? `field-${name}-error` : undefined)
  const answerSectionError = typeof fieldErrors.answer === 'string' ? fieldErrors.answer : undefined

  return (
    <Modal title={editing ? 'Edit question' : 'Create question'} onClose={onClose} size="2xl">
      <form onSubmit={submit} className="space-y-6" noValidate>
        {error && <p className="rounded-xl bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">{error}</p>}
        {Object.keys(fieldErrors).length > 0 && (
          <p className="rounded-xl bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">Please correct the highlighted fields.</p>
        )}
        {!topics.length && (
          <div className="rounded-xl bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-700">
            <p>Create the Topic Taxonomy first; a question must belong to exactly one topic.</p>
            {onNavigate && (
              <OpenTopicTaxonomyButton
                onNavigate={onNavigate}
                className="mt-2 inline-flex items-center rounded-xl bg-ink-900 px-3 py-2 text-[11px] font-bold text-white"
              />
            )}
          </div>
        )}

        <section className="space-y-3">
          <p className={sectionLabelClass}>Question Details</p>
          <div className="mb-3">
            <label htmlFor="field-text" className={labelClass}>Question text</label>
            <textarea
              id="field-text" required value={form.text} onChange={set('text')} rows={3} className={cls('text')}
              aria-invalid={Boolean(fieldErrors.text) || undefined} aria-describedby={describedBy('text')}
            />
            <FieldError id="field-text-error" message={fieldErrors.text} />
          </div>
          <div className="grid gap-3 sm:grid-cols-2">
            <label className={labelClass} htmlFor="field-diploma_id">Diploma
              <select id="field-diploma_id" value={diplomaId} onChange={changeDiploma} className={inputClass}>
                <option value="">Select diploma</option>
                {diplomas.map((diploma) => <option key={diploma.id} value={diploma.id}>{diploma.name || diploma.title}</option>)}
              </select>
            </label>
            <label className={labelClass} htmlFor="field-topic_id">Topic
              <select
                id="field-topic_id" required disabled={isTopicSelectDisabled(topicState)} value={form.topic_id} onChange={set('topic_id')}
                className={cls('topic_id')}
                aria-invalid={Boolean(fieldErrors.topic_id) || undefined} aria-describedby={describedBy('topic_id')}
              >
                <option value="">{topicPlaceholder}</option>
                {topicOptions.map((topic) => <option key={topic.id} value={topic.id}>{topic.name}</option>)}
              </select>
              <FieldError id="field-topic_id-error" message={fieldErrors.topic_id} />
              <FieldError id="field-topic_id-load-error" message={topicsError} />
              {topicState === TOPIC_SELECT_STATE.EMPTY && onNavigate && (
                <OpenTopicTaxonomyButton
                  onNavigate={onNavigate}
                  diplomaId={diplomaId}
                  className="mt-2 inline-flex items-center rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-[11px] font-bold text-slate-600 hover:border-slate-300"
                />
              )}
            </label>
            <label className={labelClass} htmlFor="field-type">Type
              <select id="field-type" value={form.type} onChange={changeType} className={cls('type')}>
                {availableTypeOptions(form.type).map((type) => <option key={type} value={type}>{TYPE_LABELS[type]}</option>)}
              </select>
              {form.type === QUESTION_TYPE.CODE && (
                <span className="mt-1 block text-[10px] font-medium text-amber-600">Code authoring is V2 — this existing question can still be corrected here, but Code cannot be newly selected.</span>
              )}
              <FieldError id="field-type-error" message={fieldErrors.type} />
            </label>
            <label className={labelClass} htmlFor="field-difficulty">Difficulty
              <select id="field-difficulty" value={form.difficulty} onChange={set('difficulty')} className={cls('difficulty')}>
                {Object.values(QUESTION_DIFFICULTY).map((value) => <option key={value} value={value} className="capitalize">{value}</option>)}
              </select>
              <FieldError id="field-difficulty-error" message={fieldErrors.difficulty} />
            </label>
            <label className={labelClass} htmlFor="field-language">Language
              <select id="field-language" value={form.language} onChange={set('language')} className={cls('language')}>
                <option value="en">English</option>
                <option value="ar">Arabic</option>
              </select>
              <FieldError id="field-language-error" message={fieldErrors.language} />
            </label>
          </div>
        </section>

        <section id="field-answer" tabIndex={-1} className="space-y-3 border-t border-slate-100 pt-5">
          <p className={sectionLabelClass}>Answer Configuration</p>
          {answerSectionError && <FieldError id="field-answer-error" message={answerSectionError} />}

          {(form.type === QUESTION_TYPE.SINGLE_CHOICE || form.type === QUESTION_TYPE.MULTIPLE_RESPONSE) && (
            <div className="space-y-2">
              <div className="flex items-center justify-between">
                <span className={labelClass}>
                  Options — {form.type === QUESTION_TYPE.SINGLE_CHOICE ? 'select the one correct answer' : 'check every correct answer'}
                </span>
                <button type="button" onClick={addOption} className="inline-flex items-center gap-1 rounded-lg border border-slate-200 px-2.5 py-1 text-[11px] font-bold text-slate-600 hover:border-mint-400">
                  <Plus size={12} /> Add option
                </button>
              </div>
              <div id="field-answer.options" tabIndex={-1} className="space-y-2">
                {form.options.map((option, index) => (
                  <div key={index} className="flex items-center gap-2">
                    {form.type === QUESTION_TYPE.SINGLE_CHOICE ? (
                      <input
                        type="radio" name="correct-option" checked={form.correctOption === option && option !== ''}
                        onChange={() => setCorrectOption(option)} className="h-4 w-4 shrink-0 accent-ink-900"
                        aria-label={`Mark option ${index + 1} as correct`}
                      />
                    ) : (
                      <input
                        type="checkbox" checked={form.correctOptions.includes(option) && option !== ''}
                        onChange={() => toggleCorrectOption(option)} className="h-4 w-4 shrink-0 accent-ink-900"
                        aria-label={`Mark option ${index + 1} as correct`}
                      />
                    )}
                    <input
                      value={option} onChange={(event) => updateOption(index, event.target.value)}
                      placeholder={`Option ${index + 1}`}
                      className={`${inputClass} mt-0${errorRingClass(Boolean(fieldErrors['answer.options']))}`}
                    />
                    <button
                      type="button" onClick={() => removeOption(index)} disabled={form.options.length <= 2}
                      title={form.options.length <= 2 ? 'At least two options are required' : 'Remove option'}
                      className="grid h-8 w-8 shrink-0 place-items-center rounded-lg text-slate-400 transition hover:bg-rose-50 hover:text-rose-600 disabled:cursor-not-allowed disabled:opacity-30"
                    >
                      <X size={14} />
                    </button>
                  </div>
                ))}
              </div>
              <FieldError id="field-answer.options-error" message={fieldErrors['answer.options']} />
              <FieldError id="field-answer.correct-error" message={fieldErrors['answer.correct']} />
            </div>
          )}

          {form.type === QUESTION_TYPE.TRUE_FALSE && (
            <label className={labelClass} htmlFor="field-answer.correct">Correct answer
              <select
                id="field-answer.correct" required value={form.correctText}
                onChange={(event) => { setForm((c) => ({ ...c, correctText: event.target.value })); clearFieldError('answer.correct', 'answer') }}
                className={`${inputClass}${errorRingClass(Boolean(fieldErrors['answer.correct']))}`}
              >
                <option value="">Select</option>
                <option value="true">True</option>
                <option value="false">False</option>
              </select>
              <FieldError id="field-answer.correct-error" message={fieldErrors['answer.correct']} />
            </label>
          )}

          {form.type === QUESTION_TYPE.NUMERIC && (
            <>
              <label className={labelClass} htmlFor="field-answer.correct">Correct numeric answer
                <input
                  id="field-answer.correct" required type="number" step="any" value={form.correctText}
                  onChange={(event) => { setForm((c) => ({ ...c, correctText: event.target.value })); clearFieldError('answer.correct', 'answer') }}
                  className={`${inputClass}${errorRingClass(Boolean(fieldErrors['answer.correct']))}`}
                />
                <FieldError id="field-answer.correct-error" message={fieldErrors['answer.correct']} />
              </label>
              {/* Integration-audit Step 11: both optional. Tolerance blank =
                  the grader's own default epsilon; unit is a display label
                  only (shown to reviewers) — never parsed or converted. */}
              <div className="grid grid-cols-2 gap-3">
                <label className={labelClass} htmlFor="field-answer.tolerance">Tolerance <span className="font-normal normal-case text-slate-400">(optional)</span>
                  <input
                    id="field-answer.tolerance" type="number" min="0" step="any" placeholder="e.g. 0.5" value={form.tolerance}
                    onChange={(event) => { setForm((c) => ({ ...c, tolerance: event.target.value })); clearFieldError('answer.tolerance', 'answer') }}
                    className={`${inputClass}${errorRingClass(Boolean(fieldErrors['answer.tolerance']))}`}
                  />
                  <FieldError id="field-answer.tolerance-error" message={fieldErrors['answer.tolerance']} />
                </label>
                <label className={labelClass} htmlFor="field-answer.unit">Unit <span className="font-normal normal-case text-slate-400">(optional)</span>
                  <input
                    id="field-answer.unit" type="text" maxLength={32} placeholder="e.g. kg" value={form.unit}
                    onChange={(event) => { setForm((c) => ({ ...c, unit: event.target.value })); clearFieldError('answer.unit', 'answer') }}
                    className={`${inputClass}${errorRingClass(Boolean(fieldErrors['answer.unit']))}`}
                  />
                  <FieldError id="field-answer.unit-error" message={fieldErrors['answer.unit']} />
                </label>
              </div>
            </>
          )}

          {form.type === QUESTION_TYPE.SHORT_ANSWER && (
            <label className={labelClass} htmlFor="field-answer.model_answer">Expected / accepted answer
              <input
                id="field-answer.model_answer" required value={form.correctText}
                onChange={(event) => { setForm((c) => ({ ...c, correctText: event.target.value })); clearFieldError('answer.model_answer', 'answer') }}
                className={`${inputClass}${errorRingClass(Boolean(fieldErrors['answer.model_answer']))}`}
              />
              <span className="mt-1 block text-[10px] font-medium text-slate-400">Graded by similarity to this answer, not an exact match.</span>
              <FieldError id="field-answer.model_answer-error" message={fieldErrors['answer.model_answer']} />
            </label>
          )}

          {form.type === QUESTION_TYPE.OPEN_RESPONSE && (
            <label className={labelClass} htmlFor="field-answer.model_answer">Model answer / grading guidance
              <textarea
                id="field-answer.model_answer" required rows={3} value={form.correctText}
                onChange={(event) => { setForm((c) => ({ ...c, correctText: event.target.value })); clearFieldError('answer.model_answer', 'answer') }}
                className={`${inputClass}${errorRingClass(Boolean(fieldErrors['answer.model_answer']))}`}
              />
              <span className="mt-1 block text-[10px] font-medium text-slate-400">Guidance for the human reviewer — Open Response is always manually reviewed, never auto-graded.</span>
              <FieldError id="field-answer.model_answer-error" message={fieldErrors['answer.model_answer']} />
            </label>
          )}

          {form.type === QUESTION_TYPE.CODE && (
            <div className="space-y-3">
              <label className={labelClass} htmlFor="field-starter-code">Starter code (optional)
                <textarea id="field-starter-code" rows={3} value={form.starterCode} onChange={set('starterCode')} className={`${inputClass} font-mono`} />
              </label>
              <label className={labelClass} htmlFor="field-answer.rubric">Grading rubric
                <textarea
                  id="field-answer.rubric" required rows={3} value={form.rubric}
                  onChange={(event) => { setForm((c) => ({ ...c, rubric: event.target.value })); clearFieldError('answer.rubric', 'answer') }}
                  className={`${inputClass}${errorRingClass(Boolean(fieldErrors['answer.rubric']))}`}
                />
                <FieldError id="field-answer.rubric-error" message={fieldErrors['answer.rubric']} />
              </label>

              <label className={labelClass} htmlFor="field-code-language">Execution language
                <select id="field-code-language" value={form.codingLanguage} onChange={set('codingLanguage')} className={inputClass}>
                  {CODE_LANGUAGE_OPTIONS.map((option) => (
                    <option key={option.value} value={option.value}>{option.label}</option>
                  ))}
                </select>
                <span className="mt-1 block text-[10px] font-medium text-slate-400">
                  Leave unset to keep this question on manual review. Automated grading also requires at least one test case below and a configured execution service.
                </span>
              </label>

              <div className="space-y-2">
                <div className="flex items-center justify-between">
                  <p className={labelClass}>Test cases (optional)</p>
                  <button type="button" onClick={addCodeTest} className="flex items-center gap-1 rounded-lg border border-slate-200 px-2 py-1 text-[10px] font-bold text-slate-600">
                    <Plus size={12} />Add test
                  </button>
                </div>
                {form.codeTests.length === 0 && (
                  <p className="text-[11px] text-slate-400">No test cases configured — this question stays on manual review even if a language is set.</p>
                )}
                {form.codeTests.map((test, index) => (
                  <div key={index} className="space-y-1.5 rounded-xl border border-slate-200 p-3">
                    <div className="flex items-center justify-between">
                      <label className="flex items-center gap-1.5 text-[10px] font-bold text-slate-600">
                        <input type="checkbox" checked={Boolean(test.visible)} onChange={(event) => updateCodeTest(index, { visible: event.target.checked })} />
                        Visible to students
                      </label>
                      <button type="button" onClick={() => removeCodeTest(index)} className="text-slate-400 hover:text-rose-600"><X size={14} /></button>
                    </div>
                    <input
                      value={test.input} onChange={(event) => updateCodeTest(index, { input: event.target.value })}
                      placeholder="Input (stdin) — optional" className={`${inputClass} mt-0 font-mono text-xs`}
                    />
                    <input
                      value={test.expected_output} onChange={(event) => updateCodeTest(index, { expected_output: event.target.value })}
                      placeholder="Expected output (required)" className={`${inputClass} mt-0 font-mono text-xs`}
                    />
                  </div>
                ))}
                <p className="text-[10px] text-slate-400">
                  Hidden test cases are used for grading only and are never shown to students, even after results are released.
                </p>
              </div>
            </div>
          )}
        </section>

        <section className="space-y-2 border-t border-slate-100 pt-5">
          <p className={sectionLabelClass}>Explanation <span className="normal-case text-slate-300">(optional)</span></p>
          <textarea value={form.explanation} onChange={set('explanation')} rows={2} className={inputClass} placeholder="Shown to students/reviewers alongside the answer key." />
        </section>

        <div className="sticky bottom-0 -mx-5 -mb-5 flex justify-end gap-2 border-t border-slate-100 bg-white px-5 py-4">
          <button type="button" onClick={onClose} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-600">Cancel</button>
          <button disabled={busy} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50">
            {busy ? 'Saving…' : editing ? 'Save changes' : 'Save draft'}
          </button>
        </div>
      </form>
    </Modal>
  )
}
