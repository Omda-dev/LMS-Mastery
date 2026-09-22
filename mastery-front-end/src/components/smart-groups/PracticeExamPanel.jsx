import { BookOpenCheck, CheckCircle2, Circle, Loader2 } from 'lucide-react'
import { useCallback, useEffect, useState } from 'react'
import { getSmartGroupPracticeExam, revealSmartGroupPracticeAnswer } from '../../api/smartGroups'

/**
 * One practice paper assigned to a Smart Group.
 *
 * The correct option is never in the paper the student receives; it arrives one
 * question at a time from the reveal endpoint, and only after they answer. That
 * mirrors PracticePlayer and keeps the answer key off the wire until it is
 * earned.
 */
export default function PracticeExamPanel({ examId, onClose }) {
  const [exam, setExam] = useState(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [answers, setAnswers] = useState({})
  const [revealed, setRevealed] = useState({})
  const [checking, setChecking] = useState(null)

  const load = useCallback(async () => {
    setLoading(true)
    setError('')
    try {
      setExam(await getSmartGroupPracticeExam(examId))
    } catch (err) {
      setError(err?.message || 'This practice exam could not be loaded.')
    } finally {
      setLoading(false)
    }
  }, [examId])

  useEffect(() => {
    // A new paper starts clean rather than inheriting the previous one's answers.
    setAnswers({})
    setRevealed({})
    load()
  }, [load])

  const questions = exam?.questions || []
  const answeredCount = questions.filter((q) => answers[q.id] !== undefined).length

  const check = async (question) => {
    if (answers[question.id] === undefined || revealed[question.id]) return
    setChecking(question.id)
    try {
      const result = await revealSmartGroupPracticeAnswer(examId, question.id)
      setRevealed((all) => ({ ...all, [question.id]: result }))
    } catch {
      // Best effort: the student keeps their answer and can move on. Showing a
      // wrong verdict would be worse than showing none.
    } finally {
      setChecking(null)
    }
  }

  if (loading) {
    return <div className="flex items-center gap-2 p-6 text-sm font-semibold text-slate-500">
      <Loader2 size={16} className="animate-spin" />Loading practice exam…
    </div>
  }

  if (error) {
    return <div className="p-6">
      <p className="rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>
      <button onClick={load} className="mt-3 text-xs font-bold text-teal-700">Try again</button>
    </div>
  }

  return <div className="p-5 sm:p-6">
    <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
      <div>
        <p className="text-xs font-bold uppercase tracking-wide text-teal-700">Practice · not graded</p>
        <p className="mt-1 text-sm leading-6 text-slate-600">{exam?.aim || 'Focused practice for this group.'}</p>
      </div>
      <span className="rounded-xl bg-slate-100 px-3 py-1.5 text-xs font-black tabular-nums text-ink-950">
        {answeredCount}/{questions.length} answered
      </span>
    </div>

    {!questions.length && (
      <p className="rounded-xl bg-slate-50 px-4 py-3 text-sm font-semibold text-slate-600">
        This exam has no questions yet.
      </p>
    )}

    <ol className="space-y-5">
      {questions.map((question, index) => {
        const chosen = answers[question.id]
        const result = revealed[question.id]
        const correctIndex = result?.answer
        return <li key={question.id} className="rounded-2xl border border-slate-200 p-4 sm:p-5">
          <div className="flex flex-wrap items-start justify-between gap-2">
            <h4 className="font-bold leading-6 text-ink-950">{index + 1}. {question.question}</h4>
            <span className="shrink-0 rounded-full bg-slate-100 px-2.5 py-0.5 text-[10px] font-bold text-slate-600">
              {question.level}
            </span>
          </div>

          <div className="mt-4 space-y-2.5">
            {(question.options || []).map((option, optionIndex) => {
              const selected = chosen === optionIndex
              const isCorrect = result && optionIndex === correctIndex
              const isWrongPick = result && selected && optionIndex !== correctIndex
              return <button
                key={option}
                type="button"
                disabled={Boolean(result)}
                onClick={() => setAnswers((all) => ({ ...all, [question.id]: optionIndex }))}
                className={`flex w-full items-center gap-3 rounded-xl border p-3.5 text-left text-sm transition ${
                  isCorrect ? 'border-emerald-400 bg-emerald-50 text-emerald-800'
                    : isWrongPick ? 'border-rose-400 bg-rose-50 text-rose-800'
                    : selected ? 'border-teal-400 bg-teal-50 text-teal-800'
                    : 'border-slate-200 text-slate-600 hover:border-teal-400'}`}
              >
                {selected ? <CheckCircle2 size={17} className="shrink-0 text-teal-600" />
                  : <Circle size={17} className="shrink-0 text-slate-300" />}
                <span>{option}</span>
                {isCorrect && <span className="ml-auto text-[10px] font-bold">Correct answer</span>}
              </button>
            })}
          </div>

          {result ? (
            <div className={`mt-3 rounded-xl p-3.5 text-xs leading-5 ${
              chosen === correctIndex ? 'bg-emerald-50 text-emerald-700' : 'bg-blue-50 text-blue-700'}`}>
              <p className="font-semibold">
                {chosen === correctIndex ? 'Correct.' : 'Not quite — review this one.'}
              </p>
              {result.explanation && <p className="mt-2 border-t border-current/15 pt-2 font-normal opacity-90">{result.explanation}</p>}
            </div>
          ) : (
            <button
              type="button"
              disabled={chosen === undefined || checking === question.id}
              onClick={() => check(question)}
              className="mt-3 inline-flex items-center gap-2 rounded-xl bg-teal-700 px-4 py-2 text-xs font-bold text-white transition hover:bg-teal-800 disabled:bg-slate-300"
            >
              {checking === question.id ? 'Checking…' : 'Check answer'}
            </button>
          )}
        </li>
      })}
    </ol>

    <button onClick={onClose} className="mt-5 inline-flex items-center gap-2 text-xs font-bold text-teal-700">
      <BookOpenCheck size={14} />Close practice exam
    </button>
  </div>
}
