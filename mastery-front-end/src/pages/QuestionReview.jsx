import { CheckCircle2, ClipboardCheck, Eye, Pencil, Trash2, Undo2, XCircle } from 'lucide-react'
import { useCallback, useEffect, useState } from 'react'
import { archiveQuestion, decideQuestionReview, listReviewQuestions, listTopics, reopenQuestion } from '../api/assessmentCore'
import { QuestionAnswerKey, QuestionEditor } from '../components/question-bank'
import { TYPE_LABELS } from '../components/question-bank/questionForm'
import { EmptyState, ListSkeleton, Modal, PageIntro, Panel, Pill, SectionHeader, StatCard, StatGridSkeleton } from '../components/ui'
import { CAPABILITY } from '../context/permissions'
import { useUser } from '../context/UserContext'

const REOPENABLE = ['approved', 'rejected', 'retired', 'archived']

const TABS = ['in_review', 'approved', 'rejected', 'retired', 'archived']
const TONES = { in_review: 'amber', approved: 'mint', rejected: 'rose', retired: 'slate', archived: 'slate' }

function ReviewDetails({ question, canApprove, canReject, canEdit, canArchive, canReopen, busy, onClose, onDecision, onEdit, onArchive, onReopen }) {
  const [reason, setReason] = useState('')
  const [rejecting, setRejecting] = useState(false)
  const reopenable = REOPENABLE.includes(question.status)
  const showDecision = (canApprove || canReject) && question.status === 'in_review'
  const showExtra = canEdit || canArchive || (canReopen && reopenable)
  return (
    <Modal title="Question review" onClose={onClose} size="2xl">
      <div className="grid gap-5 text-sm md:grid-cols-2">
        <div className="space-y-4">
          <div><p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Question</p><p className="mt-1 font-semibold leading-6 text-ink-950">{question.text}</p></div>
          {question.generation_brief && <div className="rounded-xl bg-violet-50 p-3 text-xs text-violet-800"><strong>Generation brief:</strong> {question.generation_brief}</div>}
          {question.rejection_reason && <p className="rounded-xl bg-rose-50 p-3 text-xs text-rose-700"><strong>Rejection reason:</strong> {question.rejection_reason}</p>}
        </div>
        <div className="space-y-4">
          <div className="grid grid-cols-2 gap-3 rounded-xl bg-slate-50 p-3 text-xs"><p><strong>Type:</strong> {TYPE_LABELS[question.type] || question.type}</p><p><strong>Topic:</strong> {question.topic?.name}</p><p><strong>Difficulty:</strong> {question.difficulty}</p><p><strong>Marks:</strong> {question.marks}</p><p><strong>Language:</strong> {question.language}</p><p><strong>Source:</strong> {question.source}</p></div>
        </div>
        <div className="md:col-span-2">
          <QuestionAnswerKey type={question.type} answer={question.answer} explanation={question.explanation} />
        </div>
        {(showDecision || showExtra) && (
          <div className="space-y-3 border-t border-slate-100 pt-4 md:col-span-2">
            {rejecting && <label className="block text-xs font-bold text-slate-700">Rejection reason<textarea value={reason} maxLength={100} onChange={(event) => setReason(event.target.value.slice(0, 100))} rows={3} className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm outline-none focus:border-mint-400" /><span className="mt-1 block text-right text-[10px] font-medium text-slate-400">{reason.length}/100</span></label>}
            <div className="flex flex-wrap justify-end gap-2">
              {canReopen && reopenable && <button disabled={busy} onClick={onReopen} className="inline-flex items-center gap-2 rounded-xl border border-amber-200 px-4 py-2.5 text-xs font-bold text-amber-700 disabled:opacity-50"><Undo2 size={14} /> Return to review</button>}
              {canEdit && <button disabled={busy} onClick={() => onEdit(question)} className="inline-flex items-center gap-2 rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-700 disabled:opacity-50"><Pencil size={14} /> Edit</button>}
              {canArchive && question.status !== 'archived' && <button disabled={busy} onClick={onArchive} className="inline-flex items-center gap-2 rounded-xl border border-rose-200 px-4 py-2.5 text-xs font-bold text-rose-700 disabled:opacity-50"><Trash2 size={14} /> Archive</button>}
              {showDecision && (rejecting
                ? <><button onClick={() => setRejecting(false)} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold">Cancel</button>{canReject && <button disabled={busy || !reason.trim()} onClick={() => onDecision('reject', reason)} className="rounded-xl bg-rose-700 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50">Confirm rejection</button>}</>
                : <>{canReject && <button onClick={() => setRejecting(true)} className="inline-flex items-center gap-2 rounded-xl border border-rose-200 px-4 py-2.5 text-xs font-bold text-rose-700"><XCircle size={14} /> Reject</button>}{canApprove && <button disabled={busy} onClick={() => onDecision('approve')} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50"><CheckCircle2 size={14} /> Approve</button>}</>
              )}
            </div>
          </div>
        )}
      </div>
    </Modal>
  )
}

export default function QuestionReview() {
  const { can } = useUser()
  const canApprove = can(CAPABILITY.QUESTION_APPROVE)
  const canReject = can(CAPABILITY.QUESTION_REJECT)
  const canEdit = can(CAPABILITY.QUESTION_UPDATE)
  const canArchive = can(CAPABILITY.QUESTION_DELETE)
  const canReopen = can(CAPABILITY.QUESTION_REOPEN)
  const [status, setStatus] = useState('in_review')
  const [data, setData] = useState({ items: [], counts: {} })
  const [topics, setTopics] = useState([])
  const [selected, setSelected] = useState(null)
  const [editing, setEditing] = useState(null)
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try { setData(await listReviewQuestions(status)) } catch (failure) { setError(failure.message) } finally { setLoading(false) }
  }, [status])
  useEffect(() => { load() }, [load])
  useEffect(() => { listTopics().then((items) => setTopics(Array.isArray(items) ? items : items.items || [])).catch(() => {}) }, [])

  const decide = async (decision, reason = '') => {
    setBusy(true); setError('')
    try { await decideQuestionReview(selected.id, decision, reason); setSelected(null); await load() } catch (failure) { setError(failure.message) } finally { setBusy(false) }
  }
  const reopen = async () => {
    setBusy(true); setError('')
    try { await reopenQuestion(selected.id); setSelected(null); await load() } catch (failure) { setError(failure.message) } finally { setBusy(false) }
  }
  const archive = async () => {
    if (!window.confirm('Archive this question? It will be hidden from the bank and cannot be used in new assessments.')) return
    setBusy(true); setError('')
    try { await archiveQuestion(selected.id); setSelected(null); await load() } catch (failure) { setError(failure.message) } finally { setBusy(false) }
  }
  const startEdit = (question) => { setSelected(null); setEditing(question) }
  const finishEdit = (saved) => { setEditing(null); if (saved) load() }

  return (
    <div className="animate-in">
      <PageIntro title="Question review" description="Only Content Reviewers and Academic Administrators can approve items for graded assessment use." />
      {loading ? <StatGridSkeleton count={5} className="mb-6 xl:grid-cols-5" /> : <div className="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">{TABS.map((item) => <StatCard key={item} icon={ClipboardCheck} label={item.replace('_', ' ')} value={String(data.counts?.[item === 'in_review' ? 'inReview' : item] || 0)} tone={item === 'approved' ? 'violet' : item === 'rejected' ? 'amber' : 'blue'} />)}</div>}
      {!canApprove && !canReject && <p className="mb-4 rounded-xl bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-700">Your current role may inspect the bank but cannot approve or reject questions.</p>}
      {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
      <Panel>
        <SectionHeader title="Governed queue" subtitle="Draft content never becomes Approved automatically." action={<div className="flex flex-wrap gap-1">{TABS.map((item) => <button key={item} onClick={() => setStatus(item)} className={`rounded-lg px-3 py-2 text-xs font-bold ${status === item ? 'bg-ink-900 text-white' : 'bg-slate-100 text-slate-600'}`}>{item.replace('_', ' ')}</button>)}</div>} />
        {loading && <ListSkeleton rows={5} />}
        {!loading && !data.items?.length && <EmptyState icon={ClipboardCheck} title="No questions in this state" description="Questions will appear here when they enter the selected lifecycle state." />}
        {!!data.items?.length && <div className="divide-y divide-slate-100 px-5 pb-4 pt-3 sm:px-6">{data.items.map((question, index) => <div key={question.id} className="flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between"><div className="flex gap-3"><span className="pt-0.5 text-xs font-bold text-slate-400">{index + 1}</span><div><div className="mb-2 flex gap-2"><Pill tone={TONES[question.status]}>{question.status.replace('_', ' ')}</Pill><Pill tone={question.source === 'ai' ? 'violet' : 'slate'}>{question.source}</Pill></div><p className="font-bold text-ink-950">{question.text}</p><p className="mt-1 text-xs text-slate-500">{question.topic?.name} · {question.difficulty} · {question.marks} marks · by {question.creator?.name}</p></div></div><button onClick={() => setSelected(question)} className="inline-flex items-center justify-center gap-2 rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-700 hover:border-mint-400"><Eye size={14} /> Review details</button></div>)}</div>}
      </Panel>
      {selected && <ReviewDetails question={selected} canApprove={canApprove} canReject={canReject} canEdit={canEdit} canArchive={canArchive} canReopen={canReopen} busy={busy} onClose={() => setSelected(null)} onDecision={decide} onEdit={startEdit} onArchive={archive} onReopen={reopen} />}
      {editing && <QuestionEditor question={editing} topics={topics} busy={busy} onClose={() => setEditing(null)} onSaved={finishEdit} />}
    </div>
  )
}
