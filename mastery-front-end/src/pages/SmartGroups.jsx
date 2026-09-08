import { CheckCircle2, Layers3, Pencil, Search, Trash2, Users, X } from 'lucide-react'
import { useCallback, useEffect, useState } from 'react'
import { listTopics } from '../api/assessmentCore'
import { createSmartGroup, deleteSmartGroup, listScopeStudents, listSmartGroups, mutateSmartGroupMember, updateSmartGroup } from '../api/instructor'
import { EmptyState, ListSkeleton, Modal, PageIntro, Panel, Pill, SectionHeader, StatCard, StatGridSkeleton } from '../components/ui'
import { inputClass, useRemoteList } from './InstructorShared'

function StudentSearch({ students, exclude, onPick, placeholder = 'Search a student by name…' }) {
  const [q, setQ] = useState('')
  const matches = q.trim()
    ? students
      .filter((s) => !exclude.includes(s.id))
      .filter((s) => `${s.full_name} ${s.external_id || ''}`.toLowerCase().includes(q.trim().toLowerCase()))
      .slice(0, 8)
    : []

  return (
    <div className="relative">
      <Search size={14} className="pointer-events-none absolute left-3 top-[18px] -translate-y-1/2 text-slate-400" />
      <input value={q} onChange={(event) => setQ(event.target.value)} placeholder={placeholder} className={`${inputClass} mt-0 pl-9`} />
      {!!matches.length && (
        <div className="absolute z-20 mt-1 max-h-56 w-full overflow-y-auto rounded-xl border border-slate-200 bg-white shadow-lg">
          {matches.map((student) => (
            <button key={student.id} onClick={() => { onPick(student); setQ('') }} className="flex w-full items-center justify-between px-3 py-2 text-left text-xs hover:bg-slate-50">
              <span className="font-semibold text-ink-950">{student.full_name}</span>
              {student.external_id && <span className="text-[10px] text-slate-400">{student.external_id}</span>}
            </button>
          ))}
        </div>
      )}
      {q.trim() && !matches.length && <p className="mt-1 px-1 text-[11px] text-slate-400">No matching student in your scope.</p>}
    </div>
  )
}

export function SmartGroups() {
  const load = useCallback(() => listSmartGroups(), [])
  const { items, setItems, loading, error, setError, reload } = useRemoteList('smart-groups', load)
  const [students, setStudents] = useState([])
  const [topics, setTopics] = useState([])
  const [form, setForm] = useState({ name: '', topic_id: '', purpose: '' })
  const [picked, setPicked] = useState([])
  const [creating, setCreating] = useState(false)
  const [busy, setBusy] = useState('')
  const [editingId, setEditingId] = useState(null)
  const [editForm, setEditForm] = useState({ name: '', topic_id: '', purpose: '' })

  useEffect(() => {
    listScopeStudents().then((data) => setStudents(Array.isArray(data) ? data : [])).catch(() => {})
    listTopics().then((data) => setTopics(Array.isArray(data) ? data : [])).catch(() => {})
  }, [])

  const studentLabel = (id, fallback) => fallback || students.find((s) => s.id === id)?.full_name || 'Student'
  const editing = items.find((group) => group.id === editingId) || null

  const canCreate = form.name.trim() && form.topic_id && picked.length >= 2

  const create = async () => {
    if (!canCreate) {
      setError('Enter a name, pick a topic, and add at least 2 students.')
      return
    }
    setCreating(true)
    setError('')
    try {
      await createSmartGroup({
        name: form.name.trim(),
        topic_id: form.topic_id,
        purpose: form.purpose.trim() || null,
        students: picked.map((p) => p.id),
      })
      setForm({ name: '', topic_id: '', purpose: '' })
      setPicked([])
      await reload()
    } catch (failure) {
      setError(failure.message)
    } finally {
      setCreating(false)
    }
  }

  const mutateMember = async (group, studentId, action) => {
    if (!studentId) return
    setBusy(group.id)
    setError('')
    try {
      const updated = await mutateSmartGroupMember(group.id, studentId, action)
      setItems((current) => current.map((item) => (item.id === group.id ? updated : item)))
    } catch (failure) {
      setError(failure.message)
    } finally {
      setBusy('')
    }
  }

  const openEdit = (group) => {
    setEditForm({ name: group.name, topic_id: group.focus_topic?.id || '', purpose: group.purpose || '' })
    setEditingId(group.id)
  }

  const saveDetails = async () => {
    if (!editForm.name.trim() || !editForm.topic_id) {
      setError('A group needs a name and a topic.')
      return
    }
    setBusy(editingId)
    setError('')
    try {
      const updated = await updateSmartGroup(editingId, {
        name: editForm.name.trim(),
        topic_id: editForm.topic_id,
        purpose: editForm.purpose.trim() || null,
      })
      setItems((current) => current.map((item) => (item.id === editingId ? updated : item)))
    } catch (failure) {
      setError(failure.message)
    } finally {
      setBusy('')
    }
  }

  const removeGroup = async (group) => {
    if (!window.confirm(`Delete "${group.name}"? This cannot be undone.`)) return
    setBusy(group.id)
    setError('')
    try {
      await deleteSmartGroup(group.id)
      setItems((current) => current.filter((item) => item.id !== group.id))
      if (editingId === group.id) setEditingId(null)
    } catch (failure) {
      setError(failure.message)
    } finally {
      setBusy('')
    }
  }

  const pendingCount = items.filter((group) => group.status === 'pending_approval').length

  return (
    <div className="animate-in">
      <PageIntro eyebrow="Instructor" title="Smart Group" description="Create a learning-support group and add students by hand, or let the AI propose members. An Academic Administrator approves it before any student sees it — after approval the roster is locked." />
      {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
      {loading ? <StatGridSkeleton count={3} className="mb-6 xl:grid-cols-3" /> : (
      <div className="mb-6 grid gap-4 sm:grid-cols-3">
        <StatCard icon={Layers3} label="Your groups" value={String(items.length)} hint="Manual + AI proposed" />
        <StatCard icon={Users} label="Students in scope" value={String(students.length)} hint="Eligible to add" tone="blue" />
        <StatCard icon={CheckCircle2} label="Awaiting approval" value={String(pendingCount)} hint="Editable until reviewed" tone="violet" />
      </div>
      )}
      <div className="grid gap-6 xl:grid-cols-[360px_1fr]">
        <Panel>
          <SectionHeader title="New group" subtitle="Name it, pick the topic, and search students to add. Needs at least 2. Then it goes to Academic for approval." />
          <div className="space-y-3 p-5 sm:p-6">
            <label className="block text-xs font-bold text-slate-700">Group name<input value={form.name} onChange={(event) => setForm((current) => ({ ...current, name: event.target.value }))} className={inputClass} /></label>
            <label className="block text-xs font-bold text-slate-700">Topic
              <select value={form.topic_id} onChange={(event) => setForm((current) => ({ ...current, topic_id: event.target.value }))} className={inputClass}>
                <option value="">Select a topic…</option>
                {topics.map((topic) => <option key={topic.id} value={topic.id}>{topic.name || topic.title || topic.id}</option>)}
              </select>
            </label>
            <label className="block text-xs font-bold text-slate-700">Support plan / reason<textarea rows={2} value={form.purpose} onChange={(event) => setForm((current) => ({ ...current, purpose: event.target.value }))} className={inputClass} /></label>

            <div className="text-xs font-bold text-slate-700">
              Students <span className="font-semibold text-slate-400">({picked.length} added{picked.length < 2 ? ' — need at least 2' : ''})</span>
              <div className="mt-1.5">
                <StudentSearch students={students} exclude={picked.map((p) => p.id)} onPick={(student) => setPicked((current) => [...current, student])} />
              </div>
              {!!picked.length && (
                <div className="mt-2 flex flex-wrap gap-1.5">
                  {picked.map((student) => (
                    <span key={student.id} className="inline-flex items-center gap-1.5 rounded-lg border border-mint-200 bg-mint-50 px-2 py-1 text-[11px] font-semibold text-mint-800">
                      {student.full_name}
                      <button onClick={() => setPicked((current) => current.filter((p) => p.id !== student.id))} className="text-mint-500 hover:text-rose-600"><X size={12} /></button>
                    </span>
                  ))}
                </div>
              )}
            </div>

            <button disabled={creating || !canCreate} onClick={create} className="inline-flex w-full items-center justify-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white shadow-sm transition hover:-translate-y-0.5 disabled:translate-y-0 disabled:opacity-50">{creating ? 'Creating…' : 'Create group'}</button>
          </div>
        </Panel>
        <Panel>
          <SectionHeader title="Your groups" subtitle="Pending groups can be edited or deleted. Once Academic approves, they become read-only." />
          {loading && <ListSkeleton rows={4} />}
          {!loading && !items.length && <EmptyState icon={Layers3} title="No groups yet" description="Create one from the form on the left." />}
          {!!items.length && (
            <div className="space-y-4 p-5 sm:p-6">
              {items.map((group) => {
                const memberships = Array.isArray(group.memberships) ? group.memberships : []
                const editable = group.status === 'pending_approval'
                return (
                  <div key={group.id} className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                    <div className="flex flex-wrap items-start justify-between gap-2">
                      <div>
                        <p className="text-sm font-bold text-ink-950">{group.name}</p>
                        {group.focus_topic?.name && <p className="text-[11px] font-semibold text-slate-400">Topic: {group.focus_topic.name}</p>}
                        <p className="mt-1 text-xs leading-5 text-slate-500">{group.purpose || 'Learning-support group'}</p>
                      </div>
                      <div className="flex flex-wrap gap-1.5">
                        <Pill tone={group.source === 'ai' ? 'violet' : 'slate'}>{group.source === 'ai' ? 'AI proposed' : 'Instructor'}</Pill>
                        <Pill tone={group.status === 'active' ? 'mint' : group.status === 'pending_approval' ? 'amber' : group.status === 'rejected' ? 'rose' : 'slate'}>{group.status === 'pending_approval' ? 'Pending approval' : group.status === 'active' ? 'Approved' : group.status || 'Draft'}</Pill>
                      </div>
                    </div>

                    <div className="mt-3 flex flex-wrap gap-1.5">
                      {!memberships.length && <span className="text-[11px] text-slate-400">No members yet</span>}
                      {memberships.map((m) => (
                        <span key={m.id} className="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-2 py-1 text-[11px] font-semibold text-slate-700">
                          {studentLabel(m.student_id, m.student_name)}
                          <span className={`rounded px-1 text-[9px] font-bold uppercase ${m.source === 'ai' ? 'bg-violet-100 text-violet-700' : 'bg-slate-200 text-slate-600'}`}>{m.source}</span>
                        </span>
                      ))}
                    </div>

                    {group.status === 'rejected' && group.review?.note && (
                      <div className="mt-3 rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-[11px] text-rose-800">
                        <span className="font-bold">Academic feedback:</span> {group.review.note}
                      </div>
                    )}

                    {editable ? (
                      <div className="mt-3 flex gap-2">
                        <button disabled={busy === group.id} onClick={() => openEdit(group)} className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 px-3 py-2 text-[11px] font-bold text-slate-700 transition hover:border-mint-400 disabled:opacity-50"><Pencil size={13} />Edit</button>
                        <button disabled={busy === group.id} onClick={() => removeGroup(group)} className="inline-flex items-center gap-1.5 rounded-xl border border-rose-200 px-3 py-2 text-[11px] font-bold text-rose-700 transition hover:bg-rose-50 disabled:opacity-50"><Trash2 size={13} />Delete</button>
                      </div>
                    ) : (
                      <p className="mt-3 text-[11px] font-semibold text-slate-400">Roster locked — {group.status === 'active' ? 'approved by Academic' : group.status === 'rejected' ? 'rejected' : 'under review'}. {memberships.length} member(s).</p>
                    )}
                  </div>
                )
              })}
            </div>
          )}
        </Panel>
      </div>

      {editing && (
        <Modal title={`Edit: ${editing.name}`} onClose={() => setEditingId(null)}>
          <div className="space-y-3">
            <label className="block text-xs font-bold text-slate-700">Group name<input value={editForm.name} onChange={(event) => setEditForm((current) => ({ ...current, name: event.target.value }))} className={inputClass} /></label>
            <label className="block text-xs font-bold text-slate-700">Topic
              <select value={editForm.topic_id} onChange={(event) => setEditForm((current) => ({ ...current, topic_id: event.target.value }))} className={inputClass}>
                <option value="">Select a topic…</option>
                {topics.map((topic) => <option key={topic.id} value={topic.id}>{topic.name || topic.title || topic.id}</option>)}
              </select>
            </label>
            <label className="block text-xs font-bold text-slate-700">Support plan / reason<textarea rows={2} value={editForm.purpose} onChange={(event) => setEditForm((current) => ({ ...current, purpose: event.target.value }))} className={inputClass} /></label>
            <button disabled={busy === editing.id} onClick={saveDetails} className="inline-flex w-full items-center justify-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50">{busy === editing.id ? 'Saving…' : 'Save details'}</button>

            <div className="border-t border-slate-100 pt-3 text-xs font-bold text-slate-700">
              Students <span className="font-semibold text-slate-400">({(editing.memberships || []).length})</span>
              <div className="mt-1.5">
                <StudentSearch
                  students={students}
                  exclude={(editing.memberships || []).map((m) => m.student_id)}
                  onPick={(student) => mutateMember(editing, student.id, 'add')}
                />
              </div>
              <div className="mt-2 flex flex-wrap gap-1.5">
                {(editing.memberships || []).map((m) => (
                  <span key={m.id} className="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-2 py-1 text-[11px] font-semibold text-slate-700">
                    {studentLabel(m.student_id, m.student_name)}
                    <span className={`rounded px-1 text-[9px] font-bold uppercase ${m.source === 'ai' ? 'bg-violet-100 text-violet-700' : 'bg-slate-200 text-slate-600'}`}>{m.source}</span>
                    {m.source === 'manual' && (
                      <button disabled={busy === editing.id} onClick={() => mutateMember(editing, m.student_id, 'remove')} className="text-slate-400 hover:text-rose-600 disabled:opacity-40"><X size={12} /></button>
                    )}
                  </span>
                ))}
              </div>
              <p className="mt-2 text-[10px] text-slate-400">At least 2 students required. AI-added members can only be removed by re-running the AI.</p>
            </div>
          </div>
        </Modal>
      )}
    </div>
  )
}

export default SmartGroups
