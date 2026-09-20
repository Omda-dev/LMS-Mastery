import { ArrowRight, CheckCircle2, ClipboardCheck, FileSearch, Search, ShieldCheck, Trash2, XCircle } from 'lucide-react'
import { useEffect, useState } from 'react'
import { decideQuestionReview } from '../../api/assessmentCore'
import { deleteMaterial, portalPaths, setMaterialProcessingStatus } from '../../api/portal'
import { CollectionBanner, EmptyState, ListSkeleton, PageIntro, Panel, Pill, SectionHeader, StatCard, StatGridSkeleton, TableSkeleton } from '../../components/ui'
import { CAPABILITY } from '../../context/permissions'
import { useUser } from '../../context/UserContext'
import { useCollection } from '../../hooks/useCollection'

const pendingStatus = (item) => !['approved', 'rejected', 'indexed'].includes(String(item.status || '').toLowerCase())

export const ReviewerQueue = () => {
  const { can } = useUser()
  const canReview = can(CAPABILITY.QUESTION_APPROVE) || can(CAPABILITY.MATERIAL_REVIEW)
  const { items, loading, error, reload, setItems } = useCollection(portalPaths.reviewerQueue)
  const pending = items.filter(pendingStatus).length
  const [busyId, setBusyId] = useState('')
  const [actionError, setActionError] = useState('')
  const [reason, setReason] = useState('')

  const decide = async (item, decision) => {
    if (decision === 'reject' && !reason.trim()) {
      setActionError('Add rejection feedback before rejecting a question.')
      return
    }
    setBusyId(item.id)
    setActionError('')
    try {
      await decideQuestionReview(item.id, decision, reason.trim())
      setItems((current) => current.map((entry) => entry.id === item.id ? { ...entry, status: decision === 'reject' ? 'rejected' : 'approved' } : entry))
      setReason('')
    } catch (failure) {
      setActionError(failure.message)
    } finally {
      setBusyId('')
    }
  }

  return (
    <div className="animate-in">
      <PageIntro eyebrow="Content reviewer" title="Review queue" description="Approve or reject Question Bank items before they can influence graded outcomes." />
      <CollectionBanner error={error || actionError} onRetry={reload} />
      {loading ? <StatGridSkeleton count={3} className="mb-6 xl:grid-cols-3" /> : <div className="mb-6 grid gap-4 sm:grid-cols-3">
        <StatCard icon={ClipboardCheck} label="Questions in queue" value={loading ? '…' : String(items.length)} hint="From server" />
        <StatCard icon={FileSearch} label="Awaiting decision" value={String(pending)} hint="Needs review" tone="amber" />
        <StatCard icon={ShieldCheck} label="Decided" value={String(items.length - pending)} hint="Approved or rejected" tone="violet" />
      </div>}
      <Panel>
        <SectionHeader title="Pending reviews" subtitle="Only Approved questions are eligible for graded assembly." />
        {canReview && <div className="px-5 pt-4 sm:px-6"><textarea
          value={reason}
          maxLength={100}
          rows={3}
          onChange={(event) => setReason(event.target.value.slice(0, 100))}
          placeholder="Rejection feedback…"
          style={{ wordBreak: 'break-all', overflowWrap: 'anywhere', whiteSpace: 'pre-wrap' }}
          className="block w-full rounded-xl border border-slate-200 px-3 py-2 text-xs leading-5 outline-none focus:border-mint-400"
        /><p className="mt-1 text-[10px] text-slate-400">Required only when rejecting · {reason.length}/100</p></div>}
        {loading && <ListSkeleton rows={5} />}
        {!loading && !items.length && <EmptyState icon={ClipboardCheck} title="Queue is empty" description="Questions submitted by instructors will appear here in the In review state." />}
        {!!items.length && (
          <div className="divide-y divide-slate-100 px-5 pb-4 pt-2 sm:px-6">
            {items.map((item, index) => (
              <div key={item.id || item.name} className="flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:justify-between">
                <div className="flex gap-3">
                  <span className="pt-0.5 text-xs font-bold text-slate-400">{index + 1}</span>
                  <div>
                    <p className="text-sm font-bold text-ink-950">{item.text || item.content || item.name || item.title || 'Question'}</p>
                    <p className="mt-1 text-xs text-slate-500">{item.topic?.name || item.topic_name || 'No topic'} · {item.difficulty || '—'} · {item.source || 'human'}</p>
                  </div>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                  <Pill tone="amber">{item.status || 'Pending'}</Pill>
                  {canReview && pendingStatus(item) && (
                    <>
                      <button type="button" disabled={busyId === item.id} onClick={() => decide(item, 'approve')} className="inline-flex items-center gap-1 rounded-xl bg-ink-900 px-3 py-2 text-[10px] font-bold text-white disabled:opacity-50"><CheckCircle2 size={13} />{busyId === item.id ? 'Saving…' : 'Approve'}</button>
                      <button type="button" disabled={busyId === item.id} onClick={() => decide(item, 'reject')} className="inline-flex items-center gap-1 rounded-xl border border-rose-200 px-3 py-2 text-[10px] font-bold text-rose-700 disabled:opacity-50"><XCircle size={13} />Reject</button>
                    </>
                  )}
                </div>
              </div>
            ))}
          </div>
        )}
      </Panel>
    </div>
  )
}

const formatReviewUploadTime = (value) => {
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return '—'
  const day = date.getDate()
  const month = date.toLocaleString('en-GB', { month: 'short' })
  const year = date.getFullYear()
  const time = date.toLocaleString('en-US', { hour: 'numeric', minute: '2-digit', hour12: true })
  return `${day} ${month} ${year}, ${time}`
}

const SEARCH_LIMIT = 80
const materialStatus = (item) => String(item.status || '').toLowerCase()
const isReviewed = (item) => Boolean(item.reviewed_at || item.reviewer?.name || item.reviewer_name)
const needsReview = (item) => !isReviewed(item)
const isRejected = (item) => materialStatus(item) === 'failed'
const approvalLabel = (item) => {
  if (isRejected(item)) return 'Rejected'
  return isReviewed(item) ? 'Approved' : 'Pending approval'
}
const approvalTone = (item) => {
  if (isRejected(item)) return 'rose'
  return isReviewed(item) ? 'mint' : 'amber'
}
const reviewerLine = (item) => {
  if (isRejected(item) && isReviewed(item)) {
    const name = item.reviewer?.name || item.reviewer_name || '—'
    return name === '—' ? 'Rejected' : `Rejected by ${name}`
  }
  const name = isReviewed(item) ? (item.reviewer?.name || item.reviewer_name || '—') : '—'
  return name === '—' ? 'Not approved yet' : `Approved by ${name}`
}
const labelOf = (value) => {
  if (value && typeof value === 'object') return String(value.name || value.title || '').trim()
  return String(value || '').trim()
}

export const ReviewerMaterials = () => {
  const { can } = useUser()
  const canReview = can(CAPABILITY.MATERIAL_REVIEW)
  const canDelete = can(CAPABILITY.MATERIAL_DELETE)
  const { items, setItems, loading, error, reload } = useCollection(portalPaths.materials)
  const [search, setSearch] = useState('')
  const [busyId, setBusyId] = useState('')
  const [actionError, setActionError] = useState('')
  const [actionSuccess, setActionSuccess] = useState('')
  const [rejecting, setRejecting] = useState(null)
  const [reason, setReason] = useState('')
  const [visibleLimit, setVisibleLimit] = useState(10)

  const query = search.trim().toLowerCase()
  const visible = query
    ? items.filter((item) => {
      const haystack = [item.name, item.title, item.original_name, item.session, item.course, item.diploma, item.group, item.group_name]
        .map(labelOf)
        .join(' ')
        .toLowerCase()
      return haystack.includes(query) || query.split(/\s+/).filter(Boolean).every((token) => haystack.includes(token))
    })
    : items
  const paged = visible.slice(0, visibleLimit)

  useEffect(() => { setVisibleLimit(10) }, [query, items.length])

  const decide = async (item, status, errorText = '') => {
    if (busyId) return
    setBusyId(item.id)
    setActionError('')
    setActionSuccess('')
    try {
      const payload = await setMaterialProcessingStatus(item.id, status, errorText)
      const updated = payload?.data?.data ?? payload?.data
      setItems((current) => current.map((entry) => entry.id === item.id ? (updated || { ...entry, status }) : entry))
      setRejecting(null)
      setReason('')
    } catch (failure) {
      setActionError(failure.message || 'Unable to update this material.')
    } finally {
      setBusyId('')
    }
  }

  const remove = async (item) => {
    if (busyId) return
    setBusyId(item.id)
    setActionError('')
    setActionSuccess('')
    try {
      await deleteMaterial(item.id)
      setItems((current) => current.filter((entry) => entry.id !== item.id))
      setActionSuccess('Material deleted successfully.')
    } catch (failure) {
      setActionError(failure.message || 'Unable to delete this material.')
    } finally {
      setBusyId('')
    }
  }

  return (
    <div className="animate-in">
      <PageIntro eyebrow="Content reviewer" title="Learning materials" description="Approve or reject instructor uploads. Academic Administrator uploads are already indexed and do not need your approval." />
      <CollectionBanner error={error || actionError} onRetry={reload} />
      {actionSuccess && !actionError && <p className="mb-4 rounded-xl bg-emerald-50 px-4 py-3 text-xs font-semibold text-emerald-800">{actionSuccess}</p>}
      <Panel>
        <SectionHeader title="Uploaded files" subtitle="Approving a material marks it Indexed and makes it retrievable by the Diploma Assistant." />
        {!!items.length && (
          <div className="px-5 pt-4 sm:px-6">
            <div className="relative max-w-md">
              <Search size={15} className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
              <input type="search" value={search} maxLength={SEARCH_LIMIT} onChange={(event) => setSearch(event.target.value.slice(0, SEARCH_LIMIT))} placeholder="Search by name, diploma, session, or group…" className="h-10 w-full rounded-xl border border-slate-200 bg-white pl-9 pr-3 text-sm outline-none focus:border-mint-400" />
            </div>
          </div>
        )}
        {loading && <TableSkeleton columns={6} />}
        {!loading && !items.length && <EmptyState icon={FileSearch} title="No materials uploaded" description="Uploaded learning files will appear here when they are available." />}
        {!loading && !!items.length && !visible.length && <EmptyState icon={Search} title="No matching materials" description={`Nothing matches “${search.trim()}”.`} />}
        {!!visible.length && (
          <div className="overflow-x-auto px-5 pb-5 sm:px-6">
            <table className="mt-4 w-full min-w-[860px] table-fixed text-left text-sm">
              <thead className="text-[10px] uppercase tracking-wider text-slate-400">
                <tr>
                  <th className="w-10 pb-3 pr-3">#</th>
                  <th className="w-[24%] pb-3 pr-4">Material</th>
                  <th className="w-[20%] pb-3 pr-4">Academic scope</th>
                  <th className="w-[22%] pb-3 pr-4">Upload & approval</th>
                  <th className="w-[12%] pb-3 pr-4">Status</th>
                  <th className="w-[18%] pb-3 text-right">Review</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {paged.map((item, index) => {
                  const pending = needsReview(item)
                  const busy = busyId === item.id
                  return (
                    <tr key={item.id || item.name} className="align-top">
                      <td className="py-3.5 pr-3 text-xs font-bold text-slate-400">{index + 1}</td>
                      <td className="py-3.5 pr-4">
                        <p className="break-words font-bold leading-5 text-ink-950">{item.name || item.title}</p>
                      </td>
                      <td className="py-3.5 pr-4">
                        <p className="font-semibold leading-5 text-ink-950">{item.diploma || item.course || '—'}</p>
                        <p className="mt-1 text-[11px] leading-4 text-slate-500">{item.session || '—'}</p>
                        <p className="mt-0.5 text-[11px] leading-4 text-slate-400">{item.group || item.group_name || '—'}</p>
                      </td>
                      <td className="py-3.5 pr-4">
                        <p className="font-semibold leading-5 text-ink-950">{item.uploader?.name || item.uploader_name || '—'}</p>
                        <p className="mt-1 text-[11px] leading-4 text-slate-500">{formatReviewUploadTime(item.created_at || item.uploaded_at)}</p>
                        <p className="mt-1 text-[11px] leading-4 text-slate-400">{reviewerLine(item)}</p>
                      </td>
                      <td className="py-3.5 pr-4"><Pill tone={approvalTone(item)}>{approvalLabel(item)}</Pill></td>
                      <td className="py-3">
                        <div className="flex flex-col items-end gap-2">
                          {canReview && pending && rejecting !== item.id && (
                            <div className="flex gap-2">
                              <button type="button" disabled={busy} onClick={() => decide(item, 'indexed')} className="inline-flex items-center gap-1 rounded-lg bg-ink-900 px-3 py-2 text-[10px] font-bold text-white disabled:opacity-50"><CheckCircle2 size={13} />{busy ? 'Saving…' : 'Approve'}</button>
                              <button type="button" disabled={busy} onClick={() => { setRejecting(item.id); setReason('') }} className="inline-flex items-center gap-1 rounded-lg border border-rose-200 px-3 py-2 text-[10px] font-bold text-rose-700 disabled:opacity-50"><XCircle size={13} />Reject</button>
                            </div>
                          )}
                          {canReview && pending && rejecting === item.id && (
                            <div className="flex w-full max-w-xs flex-col gap-2">
                              <input value={reason} maxLength={100} onChange={(event) => setReason(event.target.value.slice(0, 100))} placeholder="Reason for rejection" className="h-9 w-full rounded-lg border border-slate-200 px-2.5 text-xs outline-none focus:border-mint-400" />
                              <div className="flex justify-end gap-2">
                                <button type="button" onClick={() => { setRejecting(null); setReason('') }} className="rounded-lg border border-slate-200 px-3 py-1.5 text-[10px] font-bold text-slate-600">Cancel</button>
                                <button type="button" disabled={busy || !reason.trim()} onClick={() => decide(item, 'failed', reason.trim())} className="rounded-lg bg-rose-700 px-3 py-1.5 text-[10px] font-bold text-white disabled:opacity-50">{busy ? 'Saving…' : 'Confirm reject'}</button>
                              </div>
                            </div>
                          )}
                          <div className="flex items-center gap-2">
                            {!pending && <span className="text-[10px] font-semibold text-slate-400">{isRejected(item) ? 'Rejected' : 'Approved'}</span>}
                            {canDelete && <button type="button" disabled={busy || Boolean(busyId)} onClick={() => remove(item)} className="inline-flex items-center gap-1 rounded-lg border border-rose-200 px-3 py-2 text-[10px] font-bold text-rose-700 disabled:opacity-50"><Trash2 size={13} />{busy ? 'Deleting…' : 'Delete'}</button>}
                          </div>
                        </div>
                      </td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
            <div className="mt-4 flex flex-col items-center gap-2 border-t border-slate-100 pt-4">
              <p className="text-[11px] font-semibold text-slate-400">Showing {paged.length} of {visible.length}</p>
              {(visibleLimit < visible.length || visibleLimit > 10) && (
                <div className="flex gap-2">
                  {visibleLimit < visible.length && <button type="button" onClick={() => setVisibleLimit((limit) => limit + 10)} className="inline-flex h-10 items-center rounded-lg border border-slate-200 bg-white px-5 text-xs font-bold text-slate-700 transition hover:bg-slate-50">Show more</button>}
                  {visibleLimit > 10 && <button type="button" onClick={() => setVisibleLimit(10)} className="inline-flex h-10 items-center rounded-lg border border-slate-200 bg-white px-5 text-xs font-bold text-slate-700 transition hover:bg-slate-50">Show less</button>}
                </div>
              )}
            </div>
          </div>
        )}
      </Panel>
    </div>
  )
}

const GuideList = ({ tone, title, items }) => (
  <div>
    <h4 className={`text-xs font-bold uppercase tracking-wider ${tone === 'approve' ? 'text-emerald-600' : 'text-rose-600'}`}>{title}</h4>
    <ul className="mt-2 list-disc space-y-1.5 pl-5 text-sm text-slate-600">
      {items.map((item) => <li key={item}>{item}</li>)}
    </ul>
  </div>
)

const LIFECYCLE = [
  ['Approve', 'The question becomes eligible for graded assessment assembly. Only approved questions can be pulled into a form.'],
  ['Reject', 'The question returns to its author with your written feedback. A reason is required — you cannot reject without it.'],
  ['Edit', 'Correct the stem, options, answer key, topic or difficulty in place. Use for small fixes instead of rejecting.'],
  ['Archive', 'Takes a question out of rotation from any state. It is hidden from the bank and future assemblies but kept in the database for existing attempts.'],
  ['Return to review', 'Moves a rejected, archived or previously retired question back to the In review queue so it can be decided again.'],
]

export const ReviewerGuidelines = ({ onNavigate }) => (
  <div className="animate-in">
    <PageIntro
      eyebrow="Content reviewer"
      title="Review guidelines"
      description="What to check before you approve, and what every review action does. Privileged roles are assigned by an administrator; self-signup is always Student."
      action={(
        <div className="flex flex-wrap gap-2">
          <button type="button" onClick={() => onNavigate?.('reviewer-queue')} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white">Open review queue <ArrowRight size={13} /></button>
          <button type="button" onClick={() => onNavigate?.('question-review')} className="inline-flex items-center gap-2 rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-700">Question review</button>
        </div>
      )}
    />
    <div className="grid gap-4 lg:grid-cols-2">
      <Panel className="space-y-5 p-6">
        <div className="flex items-center gap-2"><ClipboardCheck size={18} className="text-mint-500" /><h3 className="font-bold text-ink-950">Question review checklist</h3></div>
        <GuideList
          tone="approve"
          title="Approve when"
          items={[
            'The stem is clear and answerable without re-reading.',
            'Exactly one defensible correct answer (or a complete key for multi-select).',
            'Distractors are plausible and mutually exclusive.',
            'Difficulty (easy / medium / hard) matches the cognitive load.',
            'Mapped to the correct topic in the taxonomy.',
            'No answer hint leaks in the wording; no bias or personal data.',
          ]}
        />
        <GuideList
          tone="reject"
          title="Reject when"
          items={[
            'The question is ambiguous or has more than one correct answer.',
            'The answer key is wrong or incomplete.',
            'It is off-topic, off-scope, or duplicates an approved item.',
            'It needs a rewrite the author should own — add feedback.',
          ]}
        />
      </Panel>
      <Panel className="space-y-5 p-6">
        <div className="flex items-center gap-2"><FileSearch size={18} className="text-mint-500" /><h3 className="font-bold text-ink-950">Material review</h3></div>
        <GuideList
          tone="approve"
          title="Approve when"
          items={[
            'File type and size are supported and the file opens cleanly.',
            'The material is mapped to a released session.',
            'Content matches the assigned academic scope.',
          ]}
        />
        <GuideList
          tone="reject"
          title="Reject when"
          items={[
            'The file is incomplete, unsafe, or off-scope.',
            'Session mapping is missing.',
            'It duplicates an already indexed source.',
          ]}
        />
      </Panel>
    </div>
    <Panel className="mt-4 p-6">
      <div className="flex items-center gap-2"><ShieldCheck size={18} className="text-mint-500" /><h3 className="font-bold text-ink-950">What each action does</h3></div>
      <div className="mt-4 grid gap-3 sm:grid-cols-2">
        {LIFECYCLE.map(([name, detail]) => (
          <div key={name} className="rounded-xl border border-slate-200 p-4">
            <p className="text-xs font-bold text-ink-950">{name}</p>
            <p className="mt-1 text-xs leading-5 text-slate-500">{detail}</p>
          </div>
        ))}
      </div>
    </Panel>
  </div>
)
