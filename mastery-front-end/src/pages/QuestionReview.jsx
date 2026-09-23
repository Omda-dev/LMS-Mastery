import { CheckCircle2, ClipboardCheck, Eye, Pencil, Send, Trash2, Undo2, XCircle } from 'lucide-react'
import { useCallback, useEffect, useState } from 'react'
import { archiveQuestion, bulkDecideQuestionReview, decideQuestionReview, listReviewQuestions, listTopics, reopenQuestion, submitQuestionForReview } from '../api/assessmentCore'
import { QuestionAnswerKey, QuestionEditor } from '../components/question-bank'
import { TYPE_LABELS } from '../components/question-bank/questionForm'
import { EmptyState, ListSkeleton, Modal, PageIntro, Panel, Pill, SectionHeader, StatCard, StatGridSkeleton } from '../components/ui'
import { CAPABILITY } from '../context/permissions'
import { isPageAllowed } from '../context/roleNavigation'
import { normalizeRoleId, roleLabel } from '../context/roles'
import { useUser } from '../context/UserContext'

const REOPENABLE = ['approved', 'rejected', 'retired', 'archived']

// Archived questions are excluded from Question Review entirely (product
// requirement) — Archived still exists everywhere else (Question Bank, the
// domain, the database); it's just never one of this page's own tabs.
const TABS = ['draft', 'in_review', 'approved', 'rejected', 'retired']
const TONES = { draft: 'slate', in_review: 'amber', approved: 'mint', rejected: 'rose', retired: 'slate', archived: 'slate' }
const PER_PAGE = 20

function ReviewDetails({ question, canApprove, canReject, canEdit, canArchive, canReopen, canSubmit, busy, onClose, onDecision, onEdit, onArchive, onReopen, onSubmitForReview }) {
  const [reason, setReason] = useState('')
  const [rejecting, setRejecting] = useState(false)
  const reopenable = REOPENABLE.includes(question.status)
  const canSubmitThis = canSubmit && ['draft', 'rejected'].includes(question.status)
  const showDecision = (canApprove || canReject) && question.status === 'in_review'
  const showExtra = canEdit || canArchive || (canReopen && reopenable) || canSubmitThis
  return (
    <Modal title="Question review" onClose={onClose} size="2xl">
      <div className="grid gap-5 text-sm md:grid-cols-2">
        <div className="space-y-4">
          <div><p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Question</p><p className="mt-1 font-semibold leading-6 text-ink-950">{question.text}</p></div>
          {question.generation_brief && <div className="rounded-xl bg-violet-50 p-3 text-xs text-violet-800"><strong>Generation brief:</strong> {question.generation_brief}</div>}
          {question.rejection_reason && <p className="rounded-xl bg-rose-50 p-3 text-xs text-rose-700"><strong>Rejection reason:</strong> {question.rejection_reason}</p>}
        </div>
        <div className="space-y-4">
          <div className="grid grid-cols-2 gap-3 rounded-xl bg-slate-50 p-3 text-xs">
            <p><strong>Type:</strong> {TYPE_LABELS[question.type] || question.type}</p>
            <p><strong>Topic:</strong> {question.topic?.name}</p>
            <p><strong>Difficulty:</strong> {question.difficulty}</p>
            <p><strong>Marks:</strong> {question.marks}</p>
            <p><strong>Language:</strong> {question.language}</p>
            <p><strong>Source:</strong> {question.source}</p>
            {/* Editor metadata (product intent §5) — derived server-side from
                the existing question_reviews audit history
                (Question::latestAiEdit()); present only when this AI
                question was actually edited after generation. Full history
                stays available in QuestionReview's own governance actions —
                this is just the latest editor summary. */}
            {question.latest_ai_edit && (
              <p className="col-span-2">
                <strong>Edited by:</strong> {question.latest_ai_edit.name || 'Unknown'} ({roleLabel(normalizeRoleId(question.latest_ai_edit.role))})
              </p>
            )}
          </div>
        </div>
        <div className="md:col-span-2">
          <QuestionAnswerKey type={question.type} answer={question.answer} explanation={question.explanation} />
        </div>
        {(showDecision || showExtra) && (
          <div className="space-y-3 border-t border-slate-100 pt-4 md:col-span-2">
            {rejecting && <label className="block text-xs font-bold text-slate-700">Rejection reason<textarea value={reason} maxLength={100} onChange={(event) => setReason(event.target.value.slice(0, 100))} rows={3} className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm outline-none focus:border-mint-400" /><span className="mt-1 block text-right text-[10px] font-medium text-slate-400">{reason.length}/100</span></label>}
            <div className="flex flex-wrap justify-end gap-2">
              {canSubmitThis && <button disabled={busy} onClick={() => onSubmitForReview(question)} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50"><Send size={14} /> Submit for review</button>}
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

// Integration-audit Step 8: shared confirmation modal for both bulk approve
// and bulk reject — reject requires a reason, mirroring ReviewDetails'
// single-item reject flow exactly (same 100-char limit).
function BulkDecisionModal({ count, decision, busy, error, onCancel, onConfirm }) {
  const [reason, setReason] = useState('')
  const isReject = decision === 'reject'
  return (
    <Modal title={isReject ? `Reject ${count} question${count === 1 ? '' : 's'}?` : `Approve ${count} question${count === 1 ? '' : 's'}?`} onClose={busy ? () => {} : onCancel} size="lg">
      <div className="space-y-4">
        <p className="text-sm text-slate-600">
          {isReject
            ? 'Every selected question still In review will be rejected with the same reason. Questions no longer In review are skipped, not affected.'
            : 'Every selected question still In review will be approved and become eligible for graded assessment use. Questions no longer In review are skipped, not affected.'}
        </p>
        {isReject && (
          <label className="block text-xs font-bold text-slate-700">
            Rejection reason (applies to all selected)
            <textarea value={reason} maxLength={100} onChange={(event) => setReason(event.target.value.slice(0, 100))} rows={3} className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm outline-none focus:border-mint-400" />
            <span className="mt-1 block text-right text-[10px] font-medium text-slate-400">{reason.length}/100</span>
          </label>
        )}
        {error && <p className="rounded-xl bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">{error}</p>}
        <div className="flex justify-end gap-2 pt-1">
          <button type="button" disabled={busy} onClick={onCancel} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 disabled:opacity-60">Cancel</button>
          <button
            type="button" disabled={busy || (isReject && !reason.trim())} onClick={() => onConfirm(reason)}
            className={`rounded-xl px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60 ${isReject ? 'bg-rose-700' : 'bg-ink-900'}`}
          >
            {busy ? 'Working…' : isReject ? `Reject ${count}` : `Approve ${count}`}
          </button>
        </div>
      </div>
    </Modal>
  )
}

export default function QuestionReview({ onNavigate }) {
  const { can, activeRole } = useUser()
  const canApprove = can(CAPABILITY.QUESTION_APPROVE)
  const canReject = can(CAPABILITY.QUESTION_REJECT)
  const canEdit = can(CAPABILITY.QUESTION_UPDATE)
  const canArchive = can(CAPABILITY.QUESTION_DELETE)
  const canReopen = can(CAPABILITY.QUESTION_REOPEN)
  const canSubmit = can(CAPABILITY.QUESTION_SUBMIT)
  const [status, setStatus] = useState(activeRole === 'instructor' ? 'draft' : 'in_review')
  const [page, setPage] = useState(1)
  const [data, setData] = useState({ items: [], meta: { current_page: 1, last_page: 1, per_page: PER_PAGE, total: 0 }, counts: {} })
  const [topics, setTopics] = useState([])
  const [selected, setSelected] = useState(null)
  const [editing, setEditing] = useState(null)
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  // Integration-audit Step 8: selection is current-loaded-page only (same
  // "Select All means this page" convention QuestionBank.jsx's retire flow
  // already established) — reset whenever the page or status filter changes
  // so a stale id from a page/status the user can no longer see is never sent.
  const [selectedIds, setSelectedIds] = useState(() => new Set())
  const [bulkDecision, setBulkDecision] = useState(null) // 'approve' | 'reject' | null
  const [bulkError, setBulkError] = useState('')
  const [bulkSummary, setBulkSummary] = useState('')
  useEffect(() => { setSelectedIds(new Set()) }, [page, status])
  useEffect(() => { setPage(1) }, [status])

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try { setData(await listReviewQuestions(status, { page, perPage: PER_PAGE })) } catch (failure) { setError(failure.message) } finally { setLoading(false) }
  }, [status, page])
  useEffect(() => { load() }, [load])
  useEffect(() => { listTopics().then((items) => setTopics(Array.isArray(items) ? items : items.items || [])).catch(() => {}) }, [])

  const items = data.items || []
  const meta = data.meta || { current_page: 1, last_page: 1, per_page: PER_PAGE, total: 0 }
  // Bulk decisions only ever act on In review items — selection UI is scoped
  // to that tab so a reviewer can never "select" something bulk-decide would
  // just report back as skipped.
  const bulkEligible = status === 'in_review' && (canApprove || canReject)

  const submitForReview = async (question) => {
    setBusy(true)
    setError('')
    try {
      await submitQuestionForReview(question.id)
      setSelected(null)
      await load()
    } catch (failure) {
      setError(failure.message)
    } finally {
      setBusy(false)
    }
  }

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

  // --- Selection / bulk actions -----------------------------------------

  const currentPageIds = new Set(items.map((question) => question.id))
  const allSelected = currentPageIds.size > 0 && [...currentPageIds].every((id) => selectedIds.has(id))
  const toggleRow = (id) => setSelectedIds((current) => {
    const next = new Set(current)
    if (next.has(id)) next.delete(id); else next.add(id)
    return next
  })
  const toggleAll = () => setSelectedIds(allSelected ? new Set() : new Set(currentPageIds))
  const clearSelection = () => setSelectedIds(new Set())

  const performBulkDecision = async (reason) => {
    setBusy(true); setBulkError('')
    try {
      const result = await bulkDecideQuestionReview([...selectedIds], bulkDecision, reason)
      setBulkDecision(null)
      clearSelection()
      const verb = bulkDecision === 'reject' ? 'rejected' : 'approved'
      setError('')
      setBulkSummary(`${result.counts.succeeded} question${result.counts.succeeded === 1 ? '' : 's'} ${verb}.${result.counts.skipped ? ` ${result.counts.skipped} skipped (no longer In review).` : ''}`)
      await load()
    } catch (failure) {
      setBulkError(failure.message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="animate-in">
      <PageIntro title="Question review" description="Only Content Reviewers and Academic Administrators can approve items for graded assessment use." />
      {loading ? <StatGridSkeleton count={6} className="mb-6 xl:grid-cols-6" /> : <div className="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">{TABS.map((item) => <StatCard key={item} icon={ClipboardCheck} label={item.replace('_', ' ')} value={String(data.counts?.[item === 'in_review' ? 'inReview' : item] || 0)} tone={item === 'approved' ? 'violet' : item === 'rejected' ? 'amber' : item === 'draft' ? 'slate' : 'blue'} />)}</div>}
      {!canApprove && !canReject && (
        <p className="mb-4 rounded-xl bg-amber-50 px-4 py-3 text-sm font-semibold text-amber-700">
          {canSubmit
            ? 'You can view your questions and submit drafts or rejected items for review. Approving and rejecting questions is reserved for Content Reviewers and Academic Administrators.'
            : 'Your current role may inspect the bank but cannot approve or reject questions.'}
        </p>
      )}
      {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
      {bulkSummary && <p className="mb-4 rounded-xl bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-700">{bulkSummary}</p>}
      <Panel>
        <SectionHeader title="Governed queue" subtitle="Draft content never becomes Approved automatically." action={<div className="flex flex-wrap gap-1">{TABS.map((item) => <button key={item} onClick={() => setStatus(item)} className={`rounded-lg px-3 py-2 text-xs font-bold ${status === item ? 'bg-ink-900 text-white' : 'bg-slate-100 text-slate-600'}`}>{item.replace('_', ' ')}</button>)}</div>} />

        {bulkEligible && !!items.length && (
          <div className="flex flex-wrap items-center gap-2 border-t border-slate-100 px-5 py-3 sm:px-6">
            <label className="flex items-center gap-2 text-xs font-bold text-slate-600">
              <input type="checkbox" checked={allSelected} onChange={toggleAll} className="h-4 w-4 accent-ink-900" aria-label="Select all questions on this page" />
              Select all on this page
            </label>
            {selectedIds.size > 0 && (
              <div className="flex flex-wrap items-center gap-2 sm:ml-auto">
                <span className="text-xs font-bold text-ink-950">{selectedIds.size} selected</span>
                <button type="button" onClick={clearSelection} className="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-bold text-slate-600 hover:bg-slate-50">Clear</button>
                {canApprove && <button type="button" onClick={() => { setBulkError(''); setBulkDecision('approve') }} className="rounded-lg bg-ink-900 px-3 py-1.5 text-xs font-bold text-white hover:bg-ink-800">Approve selected</button>}
                {canReject && <button type="button" onClick={() => { setBulkError(''); setBulkDecision('reject') }} className="rounded-lg bg-rose-700 px-3 py-1.5 text-xs font-bold text-white hover:bg-rose-800">Reject selected</button>}
              </div>
            )}
          </div>
        )}

        {loading && <ListSkeleton rows={5} />}
        {!loading && !items.length && <EmptyState icon={ClipboardCheck} title="No questions in this state" description="Questions will appear here when they enter the selected lifecycle state." />}
        {!!items.length && <div className="divide-y divide-slate-100 px-5 pb-4 pt-3 sm:px-6">{items.map((question, index) => (
          <div key={question.id} className="flex flex-col gap-3 py-4 sm:flex-row sm:items-center sm:justify-between">
            <div className="flex gap-3">
              {bulkEligible && (
                <input
                  type="checkbox" checked={selectedIds.has(question.id)} onChange={() => toggleRow(question.id)}
                  aria-label={`Select question: ${question.text}`} className="mt-1 h-4 w-4 shrink-0 accent-ink-900"
                />
              )}
              <span className="pt-0.5 text-xs font-bold text-slate-400">{(meta.current_page - 1) * meta.per_page + index + 1}</span>
              <div>
                <div className="mb-2 flex gap-2"><Pill tone={TONES[question.status]}>{question.status.replace('_', ' ')}</Pill><Pill tone={question.source === 'ai' ? 'violet' : 'slate'}>{question.source}</Pill></div>
                <p className="font-bold text-ink-950">{question.text}</p>
                <p className="mt-1 text-xs text-slate-500">{question.topic?.name} · {question.difficulty} · {question.marks} marks · by {question.creator?.name}</p>
              </div>
            </div>
            <div className="flex items-center gap-2">
              {canSubmit && ['draft', 'rejected'].includes(question.status) && (
                <button
                  type="button"
                  disabled={busy}
                  onClick={() => submitForReview(question)}
                  className="inline-flex items-center justify-center gap-1.5 rounded-xl bg-ink-900 px-3 py-2 text-xs font-bold text-white hover:bg-ink-800 disabled:opacity-50"
                  title="Submit for review"
                >
                  <Send size={13} /> Submit for review
                </button>
              )}
              <button onClick={() => setSelected(question)} className="inline-flex items-center justify-center gap-2 rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-700 hover:border-mint-400"><Eye size={14} /> Review details</button>
            </div>
          </div>
        ))}</div>}

        {!!items.length && (
          <div className="flex flex-col items-center gap-2 border-t border-slate-100 px-5 pb-5 pt-4 sm:px-6">
            <p className="text-[11px] font-semibold text-slate-400">
              Showing {(meta.current_page - 1) * meta.per_page + 1}–{Math.min(meta.current_page * meta.per_page, meta.total)} of {meta.total}
            </p>
            {meta.last_page > 1 && (
              <div className="flex items-center gap-2">
                <button type="button" disabled={meta.current_page <= 1} onClick={() => setPage((current) => Math.max(1, current - 1))} className="inline-flex h-9 items-center rounded-lg border border-slate-200 bg-white px-4 text-xs font-bold text-slate-700 transition hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-40">Previous</button>
                <span className="text-xs font-semibold text-slate-500">Page {meta.current_page} of {meta.last_page}</span>
                <button type="button" disabled={meta.current_page >= meta.last_page} onClick={() => setPage((current) => Math.min(meta.last_page, current + 1))} className="inline-flex h-9 items-center rounded-lg border border-slate-200 bg-white px-4 text-xs font-bold text-slate-700 transition hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-40">Next</button>
              </div>
            )}
          </div>
        )}
      </Panel>
      {selected && (
        <ReviewDetails
          question={selected}
          canApprove={canApprove}
          canReject={canReject}
          canEdit={canEdit}
          canArchive={canArchive}
          canReopen={canReopen}
          canSubmit={canSubmit}
          busy={busy}
          onClose={() => setSelected(null)}
          onDecision={decide}
          onEdit={startEdit}
          onArchive={archive}
          onReopen={reopen}
          onSubmitForReview={submitForReview}
        />
      )}
      {editing && (
        <QuestionEditor
          question={editing}
          topics={topics}
          busy={busy}
          onClose={() => setEditing(null)}
          onSaved={finishEdit}
          onNavigate={isPageAllowed(activeRole, 'topic-taxonomy') ? onNavigate : undefined}
        />
      )}
      {bulkDecision && (
        <BulkDecisionModal
          count={selectedIds.size} decision={bulkDecision} busy={busy} error={bulkError}
          onCancel={() => setBulkDecision(null)} onConfirm={performBulkDecision}
        />
      )}
    </div>
  )
}
