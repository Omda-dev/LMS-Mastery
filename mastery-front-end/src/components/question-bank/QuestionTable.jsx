import { Edit3, Eye, FileQuestion, Send } from 'lucide-react'
import { CAPABILITY } from '../../context/permissions'
import { useUser } from '../../context/UserContext'
import { EmptyState, Pill } from '../ui'
import { STATUS_TONES, TYPE_LABELS } from './questionForm'

// `onView` is optional: when provided, every row gets a read-only View action for
// all statuses. The GenerateWithAiModal preview omits it and keeps working.
export function QuestionTable({ questions, topicNames, busy, onEdit, onSubmitForReview, onView }) {
  const { can } = useUser()
  const canEdit = can(CAPABILITY.QUESTION_UPDATE)
  const canSubmit = can(CAPABILITY.QUESTION_SUBMIT)
  if (!questions.length) {
    return <EmptyState icon={FileQuestion} title="Question bank is empty" description="Create the first Draft question. It will not be eligible for graded work until a reviewer approves it." />
  }

  return (
    <div className="overflow-x-auto px-5 pb-5 sm:px-6">
      <table className="mt-4 w-full min-w-[980px] text-left text-sm">
        <thead className="text-[10px] uppercase tracking-wider text-slate-400"><tr><th className="pb-3 pr-4 text-right">#</th><th className="pb-3 pr-3">Lang</th><th className="pb-3">Question</th><th className="pb-3 text-center">Type</th><th className="pb-3 text-center">Topic</th><th className="pb-3 text-center">Difficulty</th><th className="pb-3 text-center">Marks</th><th className="pb-3 text-center">Source</th><th className="pb-3 text-center">Status</th><th className="pb-3">Actions</th></tr></thead>
        <tbody className="divide-y divide-slate-100">
          {questions.map((question, index) => (
            <tr key={question.id}>
              <td className="py-3 pr-4 text-right align-top text-xs font-bold text-slate-400">{index + 1}</td>
              <td className="py-3 pr-3 align-top"><Pill tone="slate">{String(question.language || '').toUpperCase()}</Pill></td>
              <td className="max-w-xs py-3 pr-4 font-semibold text-ink-950">{question.text}</td>
              <td className="py-3 text-center text-slate-600">{TYPE_LABELS[question.type]}</td>
              <td className="py-3 text-center text-slate-600">{topicNames[question.topic_id] || question.topic?.name || '—'}</td>
              <td className="py-3 text-center capitalize text-slate-600">{question.difficulty}</td>
              <td className="py-3 text-center text-slate-600">{question.marks}</td>
              <td className="py-3 text-center"><Pill tone={question.source === 'ai' ? 'violet' : 'slate'}>{question.source}</Pill></td>
              <td className="py-3 text-center"><Pill tone={STATUS_TONES[question.status]}>{question.status.replace('_', ' ')}</Pill></td>
              <td className="py-3"><div className="flex gap-2">{onView && <button title="View details" onClick={() => onView(question)} className="grid h-8 w-8 place-items-center rounded-lg border border-slate-200 text-slate-500 hover:text-ink-900"><Eye size={14} /></button>}{['draft', 'rejected'].includes(question.status) && <>{canEdit && <button title="Edit" onClick={() => onEdit(question)} className="grid h-8 w-8 place-items-center rounded-lg border border-slate-200 text-slate-500 hover:text-ink-900"><Edit3 size={14} /></button>}{canSubmit && <button title="Submit for review" disabled={busy} onClick={() => onSubmitForReview(question)} className="grid h-8 w-8 place-items-center rounded-lg bg-ink-900 text-white disabled:opacity-50"><Send size={14} /></button>}</>}</div></td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}
