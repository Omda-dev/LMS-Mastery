import { Archive, Edit3, Eye, FileQuestion, Send } from 'lucide-react'
import { CAPABILITY } from '../../context/permissions'
import { useUser } from '../../context/UserContext'
import { EmptyState, Pill } from '../ui'
import { STATUS_TONES, TYPE_LABELS } from './questionForm'

// `onView` is optional: when provided, every row gets a read-only View action for
// all statuses.
//
// Selection (Phase QB-UX-1/2, Part G) is opt-in via `selectable` — only the main
// Question Bank table passes it, and only for the current, loaded page (V1 Select
// All is page-scoped, never "every matching row").
//
// Phase QB-UX-3.1: table-fixed with explicit per-column widths (the same
// pattern MaterialLibrary.jsx already uses) so every header sits directly
// above its own column's values regardless of content length — no more
// margins/padding tuned to only look right with today's data. Question gets
// the largest share; #/Lang/Type/Difficulty/Source/Status/Actions are
// center-aligned (header and body); Question stays left-aligned.
export function QuestionTable({
  questions, topicNames, busy, onEdit, onSubmitForReview, onView,
  selectable = false, selectedIds, onToggleRow, onToggleAll, allSelected,
  onRetire, retiringId,
}) {
  const { can } = useUser()
  const canEdit = can(CAPABILITY.QUESTION_UPDATE)
  const canSubmit = can(CAPABILITY.QUESTION_SUBMIT)
  const canRetire = selectable && can(CAPABILITY.QUESTION_RETIRE) && Boolean(onRetire)

  if (!questions.length) {
    return <EmptyState icon={FileQuestion} title="Question bank is empty" description="Create the first Draft question. It will not be eligible for graded work until a reviewer approves it." />
  }

  return (
    <div className="overflow-x-auto px-5 pb-5 sm:px-6">
      <table className="mt-4 w-full min-w-[900px] table-fixed text-left text-sm">
        <thead className="text-[10px] uppercase tracking-wider text-slate-400">
          <tr>
            {selectable && (
              <th className="w-9 pb-3 text-center">
                <input
                  type="checkbox" checked={Boolean(allSelected)} onChange={onToggleAll}
                  aria-label="Select all questions on this page" className="h-4 w-4 accent-ink-900"
                />
              </th>
            )}
            <th className="w-10 pb-3 text-center">#</th>
            <th className="w-14 pb-3 text-center">Lang</th>
            <th className="w-[30%] pb-3 pr-4">Question</th>
            <th className="w-[13%] pb-3 text-center">Type</th>
            <th className="w-[17%] pb-3 text-center">Topic</th>
            <th className="w-[10%] pb-3 text-center">Difficulty</th>
            <th className="w-[9%] pb-3 text-center">Source</th>
            <th className="w-[10%] pb-3 text-center">Status</th>
            <th className="w-24 pb-3 text-center">Actions</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {questions.map((question, index) => (
            <tr key={question.id} className={selectedIds?.has?.(question.id) ? 'bg-teal-50/40' : undefined}>
              {selectable && (
                <td className="py-3 text-center align-top">
                  <input
                    type="checkbox" checked={Boolean(selectedIds?.has?.(question.id))} onChange={() => onToggleRow?.(question.id)}
                    aria-label={`Select question: ${question.text}`} className="h-4 w-4 accent-ink-900"
                  />
                </td>
              )}
              <td className="py-3 text-center align-top text-xs font-bold text-slate-400">{index + 1}</td>
              <td className="py-3 text-center align-top"><Pill tone="slate">{String(question.language || '').toUpperCase()}</Pill></td>
              <td className="py-3 pr-4 align-top font-semibold text-ink-950">
                <span className="line-clamp-2" title={question.text}>{question.text}</span>
              </td>
              <td className="py-3 text-center align-top text-slate-600">{TYPE_LABELS[question.type]}</td>
              <td className="py-3 text-center align-top text-slate-600">{topicNames[question.topic_id] || question.topic?.name || '—'}</td>
              <td className="py-3 text-center align-top capitalize text-slate-600">{question.difficulty}</td>
              <td className="py-3 text-center align-top"><Pill tone={question.source === 'ai' ? 'violet' : 'slate'}>{question.source}</Pill></td>
              <td className="py-3 text-center align-top"><Pill tone={STATUS_TONES[question.status]}>{question.status.replace('_', ' ')}</Pill></td>
              <td className="py-3 text-center align-top">
                <div className="flex justify-center gap-2">
                  {onView && <button title="View details" onClick={() => onView(question)} className="grid h-8 w-8 place-items-center rounded-lg border border-slate-200 text-slate-500 hover:text-ink-900"><Eye size={14} /></button>}
                  {['draft', 'rejected'].includes(question.status) && <>
                    {canEdit && <button title="Edit" onClick={() => onEdit(question)} className="grid h-8 w-8 place-items-center rounded-lg border border-slate-200 text-slate-500 hover:text-ink-900"><Edit3 size={14} /></button>}
                    {canSubmit && <button title="Submit for review" disabled={busy} onClick={() => onSubmitForReview(question)} className="grid h-8 w-8 place-items-center rounded-lg bg-ink-900 text-white disabled:opacity-50"><Send size={14} /></button>}
                  </>}
                  {canRetire && question.status !== 'retired' && (
                    <button
                      title="Retire question" disabled={retiringId === question.id} onClick={() => onRetire(question)}
                      className="grid h-8 w-8 place-items-center rounded-lg border border-rose-200 text-rose-600 hover:bg-rose-50 disabled:cursor-not-allowed disabled:opacity-50"
                    >
                      <Archive size={14} />
                    </button>
                  )}
                </div>
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}
