import { useState } from 'react'
import { createQuestion, updateQuestion } from '../../api/assessmentCore'
import { QUESTION_DIFFICULTY, QUESTION_SOURCE, QUESTION_TYPE } from '../../domain/assessment'
import { Modal } from '../ui'
import { createAnswerPayload, createQuestionForm, TYPE_LABELS } from './questionForm'

const inputClass = 'mt-1.5 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm outline-none transition focus:border-mint-400 focus:ring-4 focus:ring-teal-500/5'
const labelClass = 'text-xs font-bold text-slate-700'

export function QuestionEditor({ question, topics, busy, onClose, onSaved }) {
  const editing = Boolean(question)
  const [form, setForm] = useState(() => createQuestionForm(question))
  const [error, setError] = useState('')
  const updateField = (key) => (event) => setForm((current) => ({ ...current, [key]: event.target.value }))

  const submit = async (event) => {
    event.preventDefault()
    setError('')
    const payload = {
      text: form.text,
      type: form.type,
      topic_id: form.topic_id,
      difficulty: form.difficulty,
      marks: Number(form.marks),
      language: form.language,
      explanation: form.explanation || null,
      answer: createAnswerPayload(form),
      ...(editing ? {} : { source: form.source, generation_brief: form.source === QUESTION_SOURCE.AI ? form.generation_brief : null }),
    }

    try {
      const saved = editing ? await updateQuestion(question.id, payload) : await createQuestion(payload)
      onSaved(saved)
    } catch (failure) {
      setError(failure.message)
    }
  }

  const needsOptions = [QUESTION_TYPE.SINGLE_CHOICE, QUESTION_TYPE.MULTIPLE_RESPONSE].includes(form.type)

  return (
    <Modal title={editing ? 'Edit question' : 'Create question'} onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        {error && <p className="rounded-xl bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">{error}</p>}
        {!topics.length && <p className="rounded-xl bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-700">Create the Topic Taxonomy first; a question must belong to exactly one topic.</p>}
        <label className={labelClass}>Question text<textarea required value={form.text} onChange={updateField('text')} rows={3} className={inputClass} /></label>
        <div className="grid gap-3 sm:grid-cols-2">
          <label className={labelClass}>Type<select value={form.type} onChange={updateField('type')} className={inputClass}>{Object.values(QUESTION_TYPE).map((type) => <option key={type} value={type}>{TYPE_LABELS[type]}</option>)}</select></label>
          <label className={labelClass}>Topic<select required value={form.topic_id} onChange={updateField('topic_id')} className={inputClass}><option value="">Select topic</option>{topics.map((topic) => <option key={topic.id} value={topic.id}>{topic.name}</option>)}</select></label>
          <label className={labelClass}>Difficulty<select value={form.difficulty} onChange={updateField('difficulty')} className={inputClass}>{Object.values(QUESTION_DIFFICULTY).map((value) => <option key={value} value={value}>{value}</option>)}</select></label>
          <label className={labelClass}>Marks<input required min="0.01" step="0.01" type="number" value={form.marks} onChange={updateField('marks')} className={inputClass} /></label>
          <label className={labelClass}>Language<select value={form.language} onChange={updateField('language')} className={inputClass}><option value="en">English</option><option value="ar">Arabic</option></select></label>
          <label className={labelClass}>Source<select disabled={editing} value={form.source} onChange={updateField('source')} className={`${inputClass} disabled:bg-slate-100`}><option value="human">Human-authored</option><option value="ai">AI-generated</option></select></label>
        </div>
        {form.source === QUESTION_SOURCE.AI && <label className={labelClass}>Generation brief<textarea required={!editing} disabled={editing} value={form.generation_brief} onChange={updateField('generation_brief')} rows={2} className={`${inputClass} disabled:bg-slate-100`} /></label>}
        {needsOptions && <label className={labelClass}>Options — one per line<textarea required value={form.optionsText} onChange={updateField('optionsText')} rows={4} className={inputClass} /></label>}
        {form.type === QUESTION_TYPE.TRUE_FALSE ? (
          <label className={labelClass}>Correct answer<select value={form.correctText} onChange={updateField('correctText')} required className={inputClass}><option value="">Select</option><option value="true">True</option><option value="false">False</option></select></label>
        ) : form.type === QUESTION_TYPE.CODE ? (
          <><label className={labelClass}>Starter code<textarea value={form.starterCode} onChange={updateField('starterCode')} rows={3} className={inputClass} /></label><label className={labelClass}>Grading rubric<textarea required value={form.rubric} onChange={updateField('rubric')} rows={3} className={inputClass} /></label></>
        ) : (
          <label className={labelClass}>{form.type === QUESTION_TYPE.MULTIPLE_RESPONSE ? 'Correct options — comma separated' : [QUESTION_TYPE.SHORT_ANSWER, QUESTION_TYPE.OPEN_RESPONSE].includes(form.type) ? 'Model answer' : 'Correct answer'}<input required value={form.correctText} onChange={updateField('correctText')} type={form.type === QUESTION_TYPE.NUMERIC ? 'number' : 'text'} className={inputClass} /></label>
        )}
        <label className={labelClass}>Optional explanation<textarea value={form.explanation} onChange={updateField('explanation')} rows={2} className={inputClass} /></label>
        <div className="flex justify-end gap-2 pt-2"><button type="button" onClick={onClose} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-600">Cancel</button><button disabled={busy || !topics.length} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50">{busy ? 'Saving…' : editing ? 'Save changes' : 'Save draft'}</button></div>
      </form>
    </Modal>
  )
}
