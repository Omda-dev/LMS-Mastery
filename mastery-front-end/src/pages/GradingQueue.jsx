import { CheckCircle2 } from 'lucide-react'
import { useCallback, useState } from 'react'
import { getGradingQueue, gradeAttempt } from '../api/instructor'
import { EmptyState, ListSkeleton, Modal, PageIntro, Panel, Pill, SectionHeader } from '../components/ui'
import { CAPABILITY } from '../context/permissions'
import { useUser } from '../context/UserContext'
import { inputClass, useRemoteList } from './InstructorShared'

export function GradingQueue() {
  const { can } = useUser()
  const canGrade = can(CAPABILITY.GRADING_GRADE)
  const load = useCallback(() => getGradingQueue(), [])
  const { items, loading, error, setError, reload } = useRemoteList('grading-queue', load)
  const [selected, setSelected] = useState(null)
  const [form, setForm] = useState({ score: '', feedback: '' })
  const [busy, setBusy] = useState(false)

  const open = (item) => {
    setSelected(item)
    setForm({ score: item.marks_awarded ?? item.score ?? item.suggested_score ?? '', feedback: item.feedback || '' })
    setError('')
  }

  const submitGrade = async (event) => {
    event.preventDefault()
    if (!selected) return
    setBusy(true)
    setError('')
    try {
      await gradeAttempt(selected.id || selected.attempt_id, form)
      setSelected(null)
      await reload()
    } catch (failure) {
      setError(failure.message)
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="animate-in">
      <PageIntro eyebrow="Instructor" title="Grading queue" description="Attempts waiting in your teaching scope. Empty until a student in your scope submits work." />
      {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
      <Panel>
        <SectionHeader title="Queue items" subtitle={`${items.length} item(s)`} />
        {loading && <ListSkeleton rows={5} />}
        {!loading && !items.length && <EmptyState icon={CheckCircle2} title="Queue is empty" description="Submitted attempts in your instructor scope will appear here." />}
        {!!items.length && (
          <div className="divide-y divide-slate-100 px-5 pb-4 pt-2 sm:px-6">
            {items.map((item) => (
              <div key={item.id} className="flex flex-col gap-2 py-4 sm:flex-row sm:items-center sm:justify-between">
                <div>
                  <p className="text-sm font-bold text-ink-950">{item.assessment?.title || item.assessment_title || item.student?.name || 'Ungraded answer'}</p>
                  <p className="mt-1 text-xs text-slate-500">{item.student?.email || item.student_email || (typeof item.answer === 'string' ? item.answer : '') || item.grading_status || 'pending'}</p>
                </div>
                <div className="flex items-center gap-2">
                  <Pill tone="amber">{String(item.grading_status || item.state || item.status || 'queued').replaceAll('_', ' ')}</Pill>
                  {canGrade && <button type="button" onClick={() => open(item)} className="rounded-xl bg-ink-900 px-3 py-2 text-[10px] font-bold text-white">Grade</button>}
                </div>
              </div>
            ))}
          </div>
        )}
      </Panel>
      {selected && (
        <Modal title="Manual grade" onClose={() => setSelected(null)}>
          <form onSubmit={submitGrade} className="space-y-4">
            <p className="text-xs text-slate-500">{selected.student?.name || selected.student?.email || 'Student'} · {selected.assessment?.title || selected.assessment_title || 'Answer'}</p>
            {selected.answer != null && selected.answer !== '' && <p className="rounded-xl bg-slate-50 px-3 py-2 text-xs text-slate-600">{typeof selected.answer === 'string' ? selected.answer : JSON.stringify(selected.answer)}</p>}
            <label className="block text-xs font-bold text-slate-700">Marks awarded<input required min="0" step="0.01" type="number" value={form.score} onChange={(event) => setForm((current) => ({ ...current, score: event.target.value }))} className={inputClass} /></label>
            <label className="block text-xs font-bold text-slate-700">Feedback<textarea rows={4} value={form.feedback} onChange={(event) => setForm((current) => ({ ...current, feedback: event.target.value }))} className={inputClass} /></label>
            <div className="flex justify-end gap-2">
              <button type="button" onClick={() => setSelected(null)} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold">Cancel</button>
              <button disabled={busy} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50">{busy ? 'Saving…' : 'Submit grade'}</button>
            </div>
          </form>
        </Modal>
      )}
    </div>
  )
}

export default GradingQueue
