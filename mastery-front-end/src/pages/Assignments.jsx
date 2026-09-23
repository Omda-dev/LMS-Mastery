import { CheckCircle2, Code2, FileText, Link2, Send, ShieldCheck, UploadCloud } from 'lucide-react'
import { useRef, useState } from 'react'
import { portalPaths, submitAssignment } from '../api/portal'
import { CollectionBanner, DetailSkeleton, EmptyState, PageIntro, Panel, Pill, ProgressBar, SectionHeader } from '../components/ui'
import { useCollection } from '../hooks/useCollection'

export default function Assignments({ pageParams }) {
  const { items: assignments, loading, error, reload } = useCollection(portalPaths.assignments)
  const [selectedId, setSelectedId] = useState(pageParams?.assignment_id || '')
  const current = assignments.find((item) => String(item.id) === String(selectedId)) || assignments[0]
  // Backend contract (StoreSubmissionRequest): a submission is
  // { content, attachment_url, report (file), sql_content }. `submissions` is
  // the current student's own submission, already scoped and returned by
  // AssignmentController::index()/show() — this is the source of truth for
  // "already submitted", not the Assignment's own status field (which only
  // ever holds draft/published/closed).
  const mySubmission = current?.submissions?.[0] || null
  const [deliverables, setDeliverables] = useState({ report: null, url: '', sql: '' })
  const [submitted, setSubmitted] = useState(false)
  const [revision, setRevision] = useState(1)
  const [progress, setProgress] = useState(0)
  const [busy, setBusy] = useState(false)
  const [submitError, setSubmitError] = useState('')
  const reportRef = useRef(null)
  const alreadySubmitted = submitted || Boolean(mySubmission)
  const ready = deliverables.report && deliverables.url.trim() && deliverables.sql.trim() && current?.id

  const submit = async () => {
    if (!ready || busy) return
    setBusy(true)
    setSubmitError('')
    setProgress(8)
    // The report is a real uploaded file and the SQL is real submitted text —
    // both are stored as-is by the backend (report on disk, sql_content as a
    // text column) rather than folded into `content` as filenames. `content`
    // stays a short required summary for backward compatibility with older
    // submissions/clients that only ever set it.
    const formData = new FormData()
    formData.append('content', `Report: ${deliverables.report?.name || ''}`.trim())
    formData.append('attachment_url', deliverables.url.trim())
    formData.append('sql_content', deliverables.sql.trim())
    formData.append('report', deliverables.report)
    try {
      await submitAssignment(current.id, formData, setProgress)
      setProgress(100)
      setSubmitted(true)
    } catch (failure) {
      setSubmitError(failure.message)
      setProgress(0)
    } finally {
      setBusy(false)
    }
  }

  const startRevision = () => {
    setSubmitted(false)
    setRevision((value) => value + 1)
    setDeliverables({ report: null, url: '', sql: '' })
    setProgress(0)
  }

  if (!current) {
    return (
      <div className="animate-in">
        <PageIntro eyebrow="Assignments" title="Assignments" description={loading ? 'Loading assignments from the server…' : 'No assignments assigned yet.'} />
        <CollectionBanner error={error} onRetry={reload} />
        {loading ? <DetailSkeleton /> : !error && <Panel><EmptyState icon={FileText} title="No assignments assigned" description="Session, course and diploma assignments will appear here automatically with their parent level and status." /></Panel>}
      </div>
    )
  }

  return (
    <div className="animate-in">
      <PageIntro
        eyebrow={current.academic_parent ? `${current.academic_parent.level} · ${current.academic_parent.title}` : current.due || 'Assignment'}
        title={current.title || 'Assignment'}
        description={current.description || 'Submit every required deliverable; validation happens before submission.'}
        action={<div className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-right"><p className="text-[10px] text-slate-400">Current version</p><p className="text-xs font-bold">Revision {revision}</p></div>}
      />
      <CollectionBanner error={error || submitError} onRetry={reload} />
      {assignments.length > 1 && (
        <div className="mb-4">
          <select value={current.id} onChange={(event) => { setSelectedId(event.target.value); setSubmitted(false); setProgress(0) }} className="h-10 rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-700">
            {assignments.map((item) => <option key={item.id} value={item.id}>{item.title || `Assignment ${item.id}`}</option>)}
          </select>
        </div>
      )}
      {alreadySubmitted && (
        <div className="mb-6 flex flex-col gap-4 rounded-2xl border border-emerald-200 bg-emerald-50 p-5 sm:flex-row sm:items-center">
          <div className="grid h-11 w-11 place-items-center rounded-xl bg-emerald-100 text-emerald-600"><CheckCircle2 size={21} /></div>
          <div className="flex-1">
            <h2 className="text-sm font-bold text-emerald-900">Assignment submitted successfully</h2>
            <p className="mt-1 text-xs text-emerald-700">
              {mySubmission?.status === 'graded'
                ? 'Your submission has been graded.'
                : `Revision ${revision} is immutable and awaiting instructor review.`}
            </p>
            {mySubmission?.status === 'graded' && (
              <div className="mt-3 rounded-xl border border-emerald-200 bg-white p-3">
                {mySubmission.grade != null && <p className="text-xs font-bold text-ink-950">Grade: {mySubmission.grade}</p>}
                {mySubmission.feedback && <p className="mt-1 text-xs text-slate-600">{mySubmission.feedback}</p>}
              </div>
            )}
          </div>
          <button onClick={startRevision} className="rounded-xl border border-emerald-300 bg-white px-4 py-2.5 text-xs font-bold text-emerald-700">Create revision</button>
        </div>
      )}
      {busy && (
        <div className="mb-5 rounded-xl border border-slate-200 bg-white p-4">
          <p className="mb-2 text-[10px] font-bold uppercase tracking-wide text-slate-400">Upload progress</p>
          <ProgressBar value={progress} />
        </div>
      )}
      <div className="grid gap-6 xl:grid-cols-[1.15fr_.85fr]">
        <Panel>
          <SectionHeader title="Required deliverables" subtitle="All three items must be provided before submission" />
          <div className="divide-y divide-slate-100 px-5 pb-3 pt-4 sm:px-6">
            <Deliverable number="1" icon={FileText} title="Written report · PDF/DOCX" meta={deliverables.report?.name || 'Required'} complete={!!deliverables.report}>
              <input ref={reportRef} type="file" accept=".pdf,.doc,.docx" onChange={(event) => setDeliverables((currentValue) => ({ ...currentValue, report: event.target.files[0] || null }))} className="hidden" />
              <button disabled={alreadySubmitted && !busy} onClick={() => reportRef.current?.click()} className="flex items-center gap-2 rounded-xl border border-slate-200 px-3 py-2 text-[10px] font-bold text-slate-600 disabled:opacity-50"><UploadCloud size={13} />{deliverables.report ? 'Replace file' : 'Add deliverable'}</button>
            </Deliverable>
            <Deliverable number="2" icon={Link2} title="Live dashboard URL" meta={deliverables.url ? 'Link added' : 'Required'} complete={!!deliverables.url.trim()}>
              <div className="relative w-full sm:w-64">
                <Link2 size={13} className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
                <input disabled={alreadySubmitted && !busy} value={deliverables.url} onChange={(event) => setDeliverables((currentValue) => ({ ...currentValue, url: event.target.value }))} placeholder="https://..." className="h-9 w-full rounded-xl border border-slate-200 pl-8 pr-3 text-[10px] outline-none focus:border-mint-400" />
              </div>
            </Deliverable>
          </div>
          <div className="px-5 pb-5 sm:px-6">
            <Deliverable number="3" icon={Code2} title="SQL queries" meta={deliverables.sql.trim() ? `${deliverables.sql.trim().length} characters` : 'Required'} complete={!!deliverables.sql.trim()} stacked>
              <textarea disabled={alreadySubmitted && !busy} value={deliverables.sql} onChange={(event) => setDeliverables((currentValue) => ({ ...currentValue, sql: event.target.value }))} placeholder="Paste your SQL queries here…" rows={6} spellCheck={false} className="w-full rounded-xl border border-slate-200 bg-slate-50 px-3 py-2.5 font-mono text-xs outline-none focus:border-mint-400 disabled:opacity-50" />
            </Deliverable>
          </div>
          <div className="border-t border-slate-100 p-5 sm:px-6">
            <button disabled={!ready || alreadySubmitted || busy} onClick={submit} className="flex items-center gap-2 rounded-xl bg-ink-900 px-5 py-3 text-xs font-bold text-white transition disabled:cursor-not-allowed disabled:bg-slate-200 disabled:text-slate-400">
              <Send size={14} />{busy ? `Uploading ${progress}%` : alreadySubmitted ? 'Submitted' : 'Submit assignment'}
            </button>
            {!ready && !alreadySubmitted && <p className="mt-2 text-[10px] text-slate-400">Complete all required deliverables to enable submission.</p>}
          </div>
        </Panel>
        <Panel className="h-fit">
          <SectionHeader title="Rubric" subtitle="Maximum score: 25 points" />
          <div className="divide-y divide-slate-100 px-5 pb-3 pt-4 sm:px-6">{[['Query accuracy', '10 pts'], ['Visual hierarchy', '10 pts'], ['Analytical depth', '5 pts']].map(([label, points]) => <div key={label} className="flex items-center justify-between py-4"><span className="text-xs font-bold text-slate-700">{label}</span><Pill tone="violet">{points}</Pill></div>)}</div>
          <div className="mx-5 mb-5 flex gap-3 rounded-xl bg-blue-50 p-4 text-blue-700 sm:mx-6 sm:mb-6"><ShieldCheck size={18} className="shrink-0" /><p className="text-[10px] leading-5">Submitted work is immutable. A revision creates a new version beside the original.</p></div>
        </Panel>
      </div>
    </div>
  )
}

function Deliverable({ number, icon: Icon, title, meta, complete, stacked, children }) {
  return (
    <div className={`flex flex-col gap-4 py-5 ${stacked ? '' : 'sm:flex-row sm:items-center'}`}>
      <div className="flex min-w-0 flex-1 items-center gap-3">
        <div className={`grid h-10 w-10 shrink-0 place-items-center rounded-xl text-xs font-black ${complete ? 'bg-emerald-100 text-emerald-700' : 'bg-teal-50 text-teal-700'}`}>{complete ? <CheckCircle2 size={18} /> : number}</div>
        <Icon size={17} className="shrink-0 text-slate-400" />
        <div className="min-w-0"><p className="truncate text-xs font-bold text-ink-950">{title}</p><p className={`mt-1 truncate text-[10px] ${complete ? 'text-emerald-600' : 'text-slate-400'}`}>{meta}</p></div>
      </div>
      {children}
    </div>
  )
}
