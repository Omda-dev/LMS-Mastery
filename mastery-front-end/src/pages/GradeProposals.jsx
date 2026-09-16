import { Sparkles } from 'lucide-react'
import { useCallback, useState } from 'react'
import { acceptGradeProposal, adjustGradeProposal, getGradeProposals, rejectGradeProposal } from '../api/instructor'
import { EmptyState, ListSkeleton, Modal, PageIntro, Panel, SectionHeader } from '../components/ui'
import { CAPABILITY } from '../context/permissions'
import { useUser } from '../context/UserContext'
import { inputClass, useRemoteList } from './InstructorShared'

export function GradeProposals() {
  const { can } = useUser()
  const canPropose = can(CAPABILITY.GRADING_PROPOSE)
  const load = useCallback(() => getGradeProposals(), [])
  const { items, loading, error, setError, reload } = useRemoteList('grade-proposals', load)
  const [busy, setBusy] = useState('')
  const [action, setAction] = useState(null)
  const [form, setForm] = useState({ reason: '', final_marks: '', manual_marks: '' })

  const run = async () => {
    if (!action) return
    setBusy(action.id)
    setError('')
    try {
      if (action.type === 'accept') await acceptGradeProposal(action.id, form.reason || 'Looks good')
      if (action.type === 'adjust') await adjustGradeProposal(action.id, { final_marks: Number(form.final_marks), reason: form.reason || 'Adjusted' })
      if (action.type === 'reject') await rejectGradeProposal(action.id, { reason: form.reason || 'Incorrect', manual_marks: Number(form.manual_marks) })
      setAction(null)
      await reload()
    } catch (failure) {
      setError(failure.message)
    } finally {
      setBusy('')
    }
  }

  return (
    <div className="animate-in">
      <PageIntro eyebrow="Instructor" title="Grade proposals" description="Accept, adjust, or reject AI/system grade proposals for attempts in your scope." />
      {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
      <Panel>
        <SectionHeader title="Open proposals" subtitle="" />
        {loading && <ListSkeleton rows={5} />}
        {!loading && !items.length && <EmptyState icon={Sparkles} title="No proposals" description="Grade proposals appear after a submitted attempt is scored." />}
        {!!items.length && (
          <div className="divide-y divide-slate-100 px-5 pb-4 pt-2 sm:px-6">
            {items.map((item) => (
              <div key={item.id} className="flex flex-col gap-3 py-4 lg:flex-row lg:items-center lg:justify-between">
                <div>
                  <p className="text-sm font-bold text-ink-950">{item.assessment?.title || item.student?.name || 'Proposal'}</p>
                  <p className="mt-1 text-xs text-slate-500">
                    {item.student?.name || item.student?.email ? `${item.student.name || item.student.email} · ` : ''}
                    Proposed {item.proposed_marks ?? item.marks ?? '—'}{item.max_mark != null ? ` / ${item.max_mark}` : ''} · {item.reason || item.status || 'pending'}
                  </p>
                  {(item.why || item.justification) && <p className="mt-1 text-xs text-slate-400">{item.why || item.justification}</p>}
                </div>
                {canPropose && <div className="flex flex-wrap gap-2">
                  <button disabled={busy === item.id} onClick={() => { setForm({ reason: 'Looks good', final_marks: '', manual_marks: '' }); setAction({ id: item.id, type: 'accept' }) }} className="rounded-xl bg-ink-900 px-3 py-2 text-[11px] font-bold text-white">Accept</button>
                  <button disabled={busy === item.id} onClick={() => { setForm({ reason: 'Extra detail', final_marks: item.proposed_marks || '', manual_marks: '' }); setAction({ id: item.id, type: 'adjust' }) }} className="rounded-xl border border-slate-200 px-3 py-2 text-[11px] font-bold">Adjust</button>
                  <button disabled={busy === item.id} onClick={() => { setForm({ reason: 'Incorrect', final_marks: '', manual_marks: '5' }); setAction({ id: item.id, type: 'reject' }) }} className="rounded-xl border border-rose-200 px-3 py-2 text-[11px] font-bold text-rose-700">Reject</button>
                </div>}
              </div>
            ))}
          </div>
        )}
      </Panel>
      {action && (
        <Modal title={`${action.type} proposal`} onClose={() => setAction(null)}>
          <div className="space-y-3">
            <label className="text-xs font-bold text-slate-700">Reason<textarea value={form.reason} onChange={(event) => setForm((current) => ({ ...current, reason: event.target.value }))} rows={3} className={inputClass} /></label>
            {action.type === 'adjust' && <label className="text-xs font-bold text-slate-700">Final marks<input type="number" step="0.1" value={form.final_marks} onChange={(event) => setForm((current) => ({ ...current, final_marks: event.target.value }))} className={inputClass} /></label>}
            {action.type === 'reject' && <label className="text-xs font-bold text-slate-700">Manual marks<input type="number" step="0.1" value={form.manual_marks} onChange={(event) => setForm((current) => ({ ...current, manual_marks: event.target.value }))} className={inputClass} /></label>}
            <div className="flex justify-end gap-2">
              <button onClick={() => setAction(null)} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold">Cancel</button>
              <button disabled={Boolean(busy)} onClick={run} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white">{busy ? 'Saving…' : 'Confirm'}</button>
            </div>
          </div>
        </Modal>
      )}
    </div>
  )
}

export default GradeProposals
