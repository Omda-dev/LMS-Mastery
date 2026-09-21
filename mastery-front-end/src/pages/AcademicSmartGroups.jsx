import { Check, Layers3, Pencil, Search, ShieldCheck, Trash2, User, UserMinus, UserPlus, UsersRound, X } from 'lucide-react'
import { useCallback, useState } from 'react'
import { listScopeStudents, mutateSmartGroupMember } from '../api/instructor'
import { deleteAcademicSmartGroup, listAcademicSmartGroups, reviewAcademicSmartGroup, smartGroupStatusLabel, smartGroupStatusTone, updateAcademicSmartGroup } from '../api/smartGroups'
import { EmptyState, Modal, PageIntro, Panel, Pill, SectionHeader, StatCard } from '../components/ui'
import { useRemoteList } from '../hooks/useRemoteList'

export default function AcademicSmartGroups() {
  const load = useCallback((options) => listAcademicSmartGroups(options), [])
  const { items, setItems, loading, error, setError } = useRemoteList(load)
  const [busy, setBusy] = useState('')
  const [query, setQuery] = useState('')
  const [editing, setEditing] = useState(null)
  const [draft, setDraft] = useState({ name: '', purpose: '' })
  const [scopeStudents, setScopeStudents] = useState([])
  const [studentQuery, setStudentQuery] = useState('')
  const [studentsLoading, setStudentsLoading] = useState(false)
  const [statusTab, setStatusTab] = useState('all')
  const [rejecting, setRejecting] = useState(null)
  const [rejectionNote, setRejectionNote] = useState('')

  const decide = async (group, decision, note = '') => {
    setBusy(group.id); setError('')
    try {
      const updated = await reviewAcademicSmartGroup(group.id, decision, note)
      setItems((current) => current.map((item) => item.id === group.id ? updated : item))
      return true
    } catch (failure) {
      setError(failure.message || 'Unable to update Smart Group.')
      return false
    } finally { setBusy('') }
  }

  const openReject = (group) => {
    setRejecting(group)
    setRejectionNote('')
  }

  const confirmReject = async () => {
    if (!rejecting) return
    if (await decide(rejecting, 'reject', rejectionNote.trim())) setRejecting(null)
  }

  const openEdit = async (group) => {
    setEditing(group)
    setDraft({ name: group.name || '', purpose: group.purpose || '' })
    setStudentQuery('')
    setStudentsLoading(true)
    setError('')
    try {
      setScopeStudents(await listScopeStudents())
    } catch (failure) {
      setError(failure.message || 'Unable to load students for this Smart Group.')
    } finally { setStudentsLoading(false) }
  }

  const saveEdit = async () => {
    if (!editing || !draft.name.trim()) return
    setBusy(editing.id); setError('')
    try {
      const updated = await updateAcademicSmartGroup(editing.id, {
        name: draft.name.trim(),
        purpose: draft.purpose.trim() || null,
      })
      setItems((current) => current.map((item) => item.id === updated.id ? updated : item))
      setEditing(null)
    } catch (failure) {
      setError(failure.message || 'Unable to update Smart Group.')
    } finally { setBusy('') }
  }

  const remove = async (group) => {
    if (!window.confirm(`Delete “${group.name}”? This cannot be undone.`)) return
    setBusy(group.id); setError('')
    try {
      await deleteAcademicSmartGroup(group.id)
      setItems((current) => current.filter((item) => item.id !== group.id))
    } catch (failure) {
      setError(failure.message || 'Unable to delete Smart Group.')
    } finally { setBusy('') }
  }

  const updateMembers = async (studentId, action) => {
    if (!editing) return
    setBusy(editing.id); setError('')
    try {
      const updated = await mutateSmartGroupMember(editing.id, studentId, action)
      setItems((current) => current.map((item) => item.id === updated.id ? updated : item))
      setEditing(updated)
    } catch (failure) {
      setError(failure.message || 'Unable to update the selected students.')
    } finally { setBusy('') }
  }

  const creatorName = (group) => group.created_by?.name || (group.source === 'ai' ? 'AI Service' : 'Unknown instructor')

  const pending = items.filter((group) => group.status === 'pending_approval')
  const active = items.filter((group) => group.status === 'active')
  const rejected = items.filter((group) => group.status === 'rejected')

  const q = query.trim().toLowerCase()
  const filtered = items.filter((group) => {
    if (statusTab !== 'all' && group.status !== statusTab) return false
    if (!q) return true
    return `${group.name || ''} ${creatorName(group)}`.toLowerCase().includes(q)
  })

  const selectedStudentIds = new Set((editing?.memberships || []).map((membership) => membership.student_id))
  const matchingScopeStudents = scopeStudents.filter((student) => {
    const text = `${student.full_name || ''} ${student.external_id || ''}`.toLowerCase()
    return !selectedStudentIds.has(student.id) && text.includes(studentQuery.trim().toLowerCase())
  })

  return <div className="animate-in">
    <PageIntro title="Smart Group" description="Review Instructor or AI proposals. Only approved groups can guide a student’s practice and revision." />
    {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
    <div className="mb-6 grid gap-4 sm:grid-cols-3">
      <button type="button" onClick={() => setStatusTab('pending_approval')} className="text-left transition hover:opacity-90">
        <StatCard icon={ShieldCheck} label="Awaiting approval" value={loading ? '…' : String(pending.length)} hint="Academic decision required" tone="amber" />
      </button>
      <button type="button" onClick={() => setStatusTab('active')} className="text-left transition hover:opacity-90">
        <StatCard icon={Layers3} label="Active groups" value={loading ? '…' : String(active.length)} hint="Visible to students" tone="mint" />
      </button>
      <button type="button" onClick={() => setStatusTab('all')} className="text-left transition hover:opacity-90">
        <StatCard icon={Layers3} label="All proposals" value={loading ? '…' : String(items.length)} hint="Instructor + AI source" tone="violet" />
      </button>
    </div>
    <Panel>
      <SectionHeader title="Review queue" subtitle="The instructor, source, topic, reason and matching students are visible before approval." />
      <div className="flex flex-wrap items-center gap-2 border-b border-slate-100 px-5 pt-4 sm:px-6">
        <button
          type="button"
          onClick={() => setStatusTab('all')}
          className={`rounded-xl px-3.5 py-2 text-xs font-bold transition ${statusTab === 'all' ? 'bg-ink-900 text-white' : 'text-slate-600 hover:bg-slate-100'}`}
        >
          All proposals ({items.length})
        </button>
        <button
          type="button"
          onClick={() => setStatusTab('pending_approval')}
          className={`inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-bold transition ${statusTab === 'pending_approval' ? 'bg-amber-100 text-amber-900 ring-2 ring-amber-400/50' : 'text-slate-600 hover:bg-slate-100'}`}
        >
          <span className="rounded-full bg-amber-200/80 px-2 py-0.5 text-[10px] font-black">{pending.length}</span>
          Pending Approval
        </button>
        <button
          type="button"
          onClick={() => setStatusTab('active')}
          className={`inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-bold transition ${statusTab === 'active' ? 'bg-mint-100 text-mint-900 ring-2 ring-mint-400/50' : 'text-slate-600 hover:bg-slate-100'}`}
        >
          <span className="rounded-full bg-mint-200/80 px-2 py-0.5 text-[10px] font-black">{active.length}</span>
          Active
        </button>
        <button
          type="button"
          onClick={() => setStatusTab('rejected')}
          className={`inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-bold transition ${statusTab === 'rejected' ? 'bg-rose-100 text-rose-900 ring-2 ring-rose-400/50' : 'text-slate-600 hover:bg-slate-100'}`}
        >
          <span className="rounded-full bg-rose-200/80 px-2 py-0.5 text-[10px] font-black">{rejected.length}</span>
          Rejected
        </button>
      </div>
      {editing && (
        <div className="mx-5 mt-5 overflow-hidden rounded-2xl border border-amber-200 bg-white shadow-sm sm:mx-6">
          <div className="flex items-start justify-between gap-3">
            <div className="p-5">
              <h3 className="font-bold text-ink-950">Edit pending Smart Group</h3>
              <p className="mt-1 text-xs text-slate-600">Update the support plan and selected students before the approval decision. The group stays locked after review.</p>
            </div>
            <button onClick={() => setEditing(null)} className="m-4 rounded-lg p-1 text-slate-500 hover:bg-slate-100" aria-label="Close edit form"><X size={17} /></button>
          </div>
          <div className="grid gap-5 border-t border-slate-100 p-5 lg:grid-cols-[minmax(0,0.9fr)_minmax(0,1.1fr)]">
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-1">
              <label className="text-xs font-bold text-slate-700">Group name
                <input value={draft.name} maxLength={255} onChange={(event) => setDraft((current) => ({ ...current, name: event.target.value }))} className="mt-1.5 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm font-medium outline-none focus:border-amber-400" />
              </label>
              <label className="text-xs font-bold text-slate-700">Support plan / reason
                <textarea value={draft.purpose} maxLength={1000} rows={4} onChange={(event) => setDraft((current) => ({ ...current, purpose: event.target.value }))} className="mt-1.5 w-full resize-none rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm outline-none focus:border-amber-400" />
              </label>
              <div className="rounded-xl bg-slate-50 px-3 py-2.5 text-xs"><span className="font-bold text-slate-500">Focus topic:</span> <span className="font-semibold text-ink-950">{editing.focus_topic?.name || 'General learning support'}</span></div>
            </div>
            <div className="rounded-2xl border border-slate-200 bg-slate-50/60 p-4">
              <div className="flex items-center justify-between gap-3"><div className="flex items-center gap-2"><span className="grid h-8 w-8 place-items-center rounded-lg bg-violet-100 text-violet-700"><UsersRound size={16} /></span><div><h4 className="text-sm font-bold text-ink-950">Selected students</h4><p className="text-[11px] text-slate-500">Keep at least 2 students in the group.</p></div></div><span className="rounded-full bg-white px-2.5 py-1 text-xs font-bold text-slate-700">{(editing.memberships || []).length}</span></div>
              <div className="mt-3 max-h-40 space-y-2 overflow-y-auto pr-1">{(editing.memberships || []).map((membership) => <div key={membership.id} className="flex items-center justify-between gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2"><span className="min-w-0 truncate text-xs font-semibold text-slate-700">{membership.student_name || 'Student'}</span><button disabled={busy === editing.id} onClick={() => updateMembers(membership.student_id, 'remove')} className="inline-flex shrink-0 items-center gap-1 rounded-lg px-2 py-1 text-[11px] font-bold text-rose-700 hover:bg-rose-50 disabled:opacity-50"><UserMinus size={13} /> Remove</button></div>)}</div>
              <div className="mt-4 border-t border-slate-200 pt-4"><label className="text-xs font-bold text-slate-700">Add a student<div className="relative mt-1.5"><Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" /><input value={studentQuery} onChange={(event) => setStudentQuery(event.target.value)} placeholder="Search by name or ID…" className="w-full rounded-xl border border-slate-200 bg-white py-2.5 pl-9 pr-3 text-sm outline-none focus:border-violet-400" /></div></label><div className="mt-2 max-h-36 space-y-1 overflow-y-auto pr-1">{studentsLoading && <p className="px-2 py-3 text-xs text-slate-500">Loading available students…</p>}{!studentsLoading && !matchingScopeStudents.length && <p className="px-2 py-3 text-xs text-slate-500">No other students match this search.</p>}{!studentsLoading && matchingScopeStudents.map((student) => <button type="button" key={student.id} disabled={busy === editing.id} onClick={() => updateMembers(student.id, 'add')} className="flex w-full items-center justify-between gap-2 rounded-xl px-2 py-2 text-left hover:bg-white disabled:opacity-50"><span className="min-w-0 truncate text-xs font-semibold text-slate-700">{student.full_name || 'Student'} {student.external_id ? <span className="font-normal text-slate-400">· {student.external_id}</span> : null}</span><span className="inline-flex shrink-0 items-center gap-1 text-[11px] font-bold text-violet-700"><UserPlus size={13} /> Add</span></button>)}</div></div>
            </div>
          </div>
          <div className="flex gap-2 border-t border-slate-100 bg-slate-50 px-5 py-4">
            <button disabled={!draft.name.trim() || busy === editing.id} onClick={saveEdit} className="rounded-xl bg-ink-900 px-3 py-2 text-xs font-bold text-white disabled:opacity-50">Save changes</button>
            <button disabled={busy === editing.id} onClick={() => setEditing(null)} className="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-bold text-slate-700">Cancel</button>
          </div>
        </div>
      )}
      <div className="px-5 pt-5 sm:px-6">
        <div className="relative max-w-md">
          <Search size={15} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
          <input
            value={query}
            onChange={(event) => setQuery(event.target.value)}
            placeholder="Search by group name or instructor…"
            className="w-full rounded-xl border border-slate-200 bg-white py-2.5 pl-9 pr-3 text-sm outline-none focus:border-mint-400"
          />
        </div>
      </div>
      {!loading && !items.length && <EmptyState icon={Layers3} title="No Smart Group proposals" description="Instructor and AI recommendations will appear here for approval." />}
      {!loading && !!items.length && !filtered.length && <p className="px-5 py-6 text-sm text-slate-500 sm:px-6">No group or instructor matches “{query}”.</p>}
      <div className="grid gap-4 p-5 lg:grid-cols-2 sm:p-6">
        {filtered.map((group) => (
          <article key={group.id} className="rounded-2xl border border-slate-200 bg-white p-5">
            <div className="flex items-start justify-between gap-3">
              <div>
                <h3 className="font-bold text-ink-950">{group.name}</h3>
                <p className="mt-1 inline-flex items-center gap-1.5 text-xs text-slate-500">
                  <User size={12} className="text-slate-400" />
                  <strong className="text-slate-700">{creatorName(group)}</strong>
                  <span className="text-slate-300">·</span>
                  {group.source === 'ai' ? 'AI recommendation' : 'Manual selection'}
                </p>
              </div>
              <Pill tone={smartGroupStatusTone(group.status)}>{smartGroupStatusLabel(group.status)}</Pill>
            </div>
            <dl className="mt-4 grid gap-3 text-xs">
              <div>
                <dt className="font-bold text-slate-500">Focus topic</dt>
                <dd className="mt-1 font-semibold text-ink-950">{group.focus_topic?.name || 'General learning support'}</dd>
              </div>
              <div>
                <dt className="font-bold text-slate-500">Reason / support plan</dt>
                <dd className="mt-1 leading-5 text-slate-600">{group.purpose || 'Targeted practice based on mastery evidence.'}</dd>
              </div>
              <div>
                <dt className="font-bold text-slate-500">Selected students</dt>
                <dd className="mt-1 font-semibold text-ink-950">{group.members_count || 0}</dd>
              </div>
              {!!group.rules?.length && (
                <div>
                  <dt className="font-bold text-slate-500">Automated rules</dt>
                  <dd className="mt-1.5 space-y-1.5">
                    {group.rules.map((rule) => {
                      const conditions = rule.rule_definition?.conditions || []
                      const op = rule.rule_definition?.operator || 'AND'
                      return (
                        <div key={rule.id} className="flex flex-wrap items-center gap-1.5">
                          {conditions.map((c, i) => (
                            <span key={i} className="inline-flex items-center gap-1 rounded-md border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-800">
                              <span className="font-bold">{c.field}</span>
                              <span className="font-semibold text-amber-600">{c.operator}</span>
                              <span>{String(c.value)}</span>
                              {i < conditions.length - 1 && <span className="ml-1 text-[9px] font-bold uppercase text-amber-500">{op}</span>}
                            </span>
                          ))}
                        </div>
                      )
                    })}
                  </dd>
                </div>
              )}
              {!!group.memberships?.length && (
                <div>
                  <dt className="font-bold text-slate-500">Students included</dt>
                  <dd className="mt-2 flex flex-wrap gap-1.5">
                    {group.memberships.map((membership) => (
                      <span key={membership.id} className="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-2 py-1 text-[11px] font-semibold text-slate-700">
                        {membership.student_name || 'Student'}
                        <span className={`rounded px-1 text-[9px] font-bold uppercase ${membership.source === 'ai' ? 'bg-violet-100 text-violet-700' : 'bg-slate-200 text-slate-600'}`}>{membership.source || 'manual'}</span>
                      </span>
                    ))}
                  </dd>
                </div>
              )}
              {group.status === 'rejected' && group.review?.note && (
                <div>
                  <dt className="font-bold text-slate-500">Rejection note sent to instructor</dt>
                  <dd className="mt-1 leading-5 text-rose-700">{group.review.note}</dd>
                </div>
              )}
            </dl>
            {group.status === 'pending_approval' && (
              <div className="mt-5 flex gap-2">
                <button disabled={busy === group.id} onClick={() => decide(group, 'approve')} className="inline-flex items-center gap-1 rounded-xl bg-ink-900 px-3 py-2 text-xs font-bold text-white disabled:opacity-50"><Check size={14} /> Approve &amp; activate</button>
                <button disabled={busy === group.id} onClick={() => openReject(group)} className="inline-flex items-center gap-1 rounded-xl border border-rose-200 px-3 py-2 text-xs font-bold text-rose-700 disabled:opacity-50"><X size={14} /> Reject</button>
                <button disabled={busy === group.id} onClick={() => openEdit(group)} className="inline-flex items-center gap-1 rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold text-slate-700 disabled:opacity-50"><Pencil size={14} /> Edit</button>
                <button disabled={busy === group.id} onClick={() => remove(group)} className="inline-flex items-center gap-1 rounded-xl border border-rose-200 px-3 py-2 text-xs font-bold text-rose-700 disabled:opacity-50"><Trash2 size={14} /> Delete</button>
              </div>
            )}
            {group.status === 'active' && (
              <button disabled={busy === group.id} onClick={() => decide(group, 'archive')} className="mt-5 rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold text-slate-700 disabled:opacity-50">Archive group</button>
            )}
          </article>
        ))}
      </div>
    </Panel>
    {rejecting && <Modal title="Reject Smart Group" onClose={() => setRejecting(null)}>
      <div className="space-y-4">
        <div className="rounded-xl border border-rose-100 bg-rose-50 px-3 py-3">
          <p className="text-sm font-bold text-ink-950">{rejecting.name}</p>
          <p className="mt-1 text-xs leading-5 text-slate-600">Explain what needs to be improved. Your note will be shared with the instructor.</p>
        </div>
        <label className="block text-xs font-bold text-slate-700">Reason for rejection
          <textarea autoFocus value={rejectionNote} maxLength={1000} rows={4} onChange={(event) => setRejectionNote(event.target.value)} placeholder="For example: Please clarify the learning objective and selected students." className="mt-1.5 w-full resize-none rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm font-normal outline-none focus:border-rose-400" />
        </label>
        <div className="flex justify-end gap-2 pt-1">
          <button type="button" onClick={() => setRejecting(null)} disabled={busy === rejecting.id} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 disabled:opacity-50">Cancel</button>
          <button type="button" onClick={confirmReject} disabled={busy === rejecting.id} className="rounded-xl bg-rose-700 px-4 py-2.5 text-xs font-bold text-white hover:bg-rose-800 disabled:opacity-50">{busy === rejecting.id ? 'Rejecting…' : 'Reject group'}</button>
        </div>
      </div>
    </Modal>}
  </div>
}
