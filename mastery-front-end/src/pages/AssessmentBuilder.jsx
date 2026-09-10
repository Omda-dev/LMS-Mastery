import { BookOpen, Calendar, CircleAlert, ClipboardCheck, Edit3, Plus, Save, Send, Trash2, Users } from 'lucide-react'
import { useCallback, useEffect, useMemo, useState } from 'react'
import {
  createManagedAssessment, getBlueprint, listManagedAssessments, listTopics, listAcademicModules,
  publishManagedAssessment, saveBlueprint, updateManagedAssessment, submitAssessmentForReview, decideAssessmentReview,
} from '../api/assessmentCore'
import { releaseAssessmentResults } from '../api/instructor'
import { fetchCollection, listAcademicGroups, portalPaths } from '../api/portal'
import { DetailSkeleton, EmptyState, Modal, PageIntro, Panel, Pill, SectionHeader, StatCard, StatGridSkeleton } from '../components/ui'
import { CAPABILITY } from '../context/permissions'
import { useUser } from '../context/UserContext'
import { ASSESSMENT_TYPE, isGradedAssessmentType, QUESTION_TYPE } from '../domain/assessment'

const inputClass = 'mt-1.5 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm outline-none focus:border-mint-400 focus:ring-4 focus:ring-teal-500/5'
const labelClass = 'text-xs font-bold text-slate-700'
const TYPE_LABELS = {
  diagnostic_placement: 'Diagnostic Placement', practice_quiz: 'Practice Quiz', session_quiz: 'Session Quiz',
  course_exam: 'Course Exam', diploma_final_exam: 'Diploma Final Exam',
}
const QUESTION_LABELS = {
  single_choice: 'Single Choice', multiple_response: 'Multiple Response', true_false: 'True / False',
  short_answer: 'Short Answer', open_response: 'Open Response', numeric: 'Numeric', code: 'Code',
}
const emptyAssessment = () => ({
  title: '', type: ASSESSMENT_TYPE.SESSION_QUIZ, personalization_enabled: false, form_count: 1,
  randomize_item_order: true, randomize_option_order: true, duration_minutes: 45, attempt_limit: 1,
  result_selection_rule: 'highest', result_release_mode: 'manual', scheduled_release_at: '',
})

function AssessmentEditor({ assessment, onClose, onSaved }) {
  const { user, activeRole } = useUser()
  const [form, setForm] = useState(assessment || emptyAssessment())
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [remoteGroups, setRemoteGroups] = useState([])
  const [selectedGroups, setSelectedGroups] = useState(() => {
    if (Array.isArray(assessment?.groups) && assessment.groups.length > 0) {
      return assessment.groups.map((g) => ({
        id: g.id,
        name: g.name || g.title || `group_${String(g.id).slice(0, 8)}`,
      }))
    }
    return []
  })

  useEffect(() => {
    if (activeRole === 'academic_administrator') {
      listAcademicGroups()
        .then((items) => setRemoteGroups(Array.isArray(items) ? items : []))
        .catch(() => setRemoteGroups([]))
    }
  }, [activeRole])

  const availableCandidateGroups = useMemo(() => {
    if (activeRole === 'instructor') {
      const diplomaId = user?.academic_scope?.diploma_node_id || user?.academic_scopes?.[0]?.diploma_node_id
      const scopes = Array.isArray(user?.academic_scopes) && user.academic_scopes.length
        ? user.academic_scopes
        : (user?.academic_scope ? [user.academic_scope] : [])

      const seen = new Set()
      return scopes
        .filter((scope) => {
          if (!scope.group_id) return false
          if (diplomaId && scope.diploma_node_id && String(scope.diploma_node_id) !== String(diplomaId)) return false
          if (seen.has(String(scope.group_id))) return false
          seen.add(String(scope.group_id))
          return true
        })
        .map((scope) => ({
          id: scope.group_id,
          name: scope.group || scope.group_name || `group_${String(scope.group_id).slice(0, 8)}`,
        }))
    }

    return remoteGroups.map((group) => ({
      id: group.id,
      name: group.name || group.title || `group_${String(group.id).slice(0, 8)}`,
    }))
  }, [user, activeRole, remoteGroups])

  useEffect(() => {
    if (assessment?.groups?.length) {
      setSelectedGroups(assessment.groups.map((g) => ({
        id: g.id,
        name: g.name || g.title || `group_${String(g.id).slice(0, 8)}`,
      })))
    } else if (assessment?.group_ids?.length && availableCandidateGroups.length) {
      const matched = availableCandidateGroups.filter((g) => assessment.group_ids.includes(g.id))
      if (matched.length) setSelectedGroups(matched)
    }
  }, [assessment, availableCandidateGroups])

  const selectableGroups = useMemo(() => {
    const selectedIds = new Set(selectedGroups.map((g) => String(g.id)))
    return availableCandidateGroups.filter((g) => !selectedIds.has(String(g.id)))
  }, [availableCandidateGroups, selectedGroups])

  const handleAssignGroup = (event) => {
    const groupId = event.target.value
    if (!groupId) return
    const groupToAdd = availableCandidateGroups.find((g) => String(g.id) === String(groupId))
    if (groupToAdd && !selectedGroups.some((g) => String(g.id) === String(groupToAdd.id))) {
      setSelectedGroups((current) => [...current, groupToAdd])
    }
    event.target.value = ''
  }

  const handleUnassignGroup = (groupId) => {
    setSelectedGroups((current) => current.filter((g) => String(g.id) !== String(groupId)))
  }

  const set = (key) => (event) => setForm((current) => ({ ...current, [key]: event.target.type === 'checkbox' ? event.target.checked : event.target.value }))
  const graded = isGradedAssessmentType(form.type)

  useEffect(() => {
    if (graded && form.personalization_enabled) setForm((current) => ({ ...current, personalization_enabled: false }))
  }, [graded, form.personalization_enabled])

  const submit = async (event) => {
    event.preventDefault(); setBusy(true); setError('')
    const payload = {
      ...form,
      form_count: Number(form.form_count),
      duration_minutes: form.duration_minutes ? Number(form.duration_minutes) : null,
      attempt_limit: Number(form.attempt_limit),
      personalization_enabled: Boolean(form.personalization_enabled),
      group_ids: selectedGroups.map((g) => g.id),
    }
    try { await (assessment ? updateManagedAssessment(assessment.id, payload) : createManagedAssessment(payload)); onSaved() }
    catch (failure) { setError(failure.message) } finally { setBusy(false) }
  }

  return <Modal title={assessment ? 'Assessment settings' : 'Create assessment'} onClose={onClose}>
    <form onSubmit={submit} className="space-y-4">
      {error && <p className="rounded-xl bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">{error}</p>}
      <label className={labelClass}>Title<input required value={form.title} onChange={set('title')} className={inputClass} /></label>
      <div className="grid gap-3 sm:grid-cols-2">
        <label className={labelClass}>Assessment type<select value={form.type} onChange={set('type')} className={inputClass}>{Object.values(ASSESSMENT_TYPE).map((type) => <option key={type} value={type}>{TYPE_LABELS[type]}</option>)}</select></label>
        <label className={labelClass}>Equivalent forms<input min="1" max="10" type="number" value={form.form_count} onChange={set('form_count')} className={inputClass} /></label>
        <label className={labelClass}>Timer — duration (minutes)<input min="1" type="number" placeholder="Leave empty for untimed" value={form.duration_minutes || ''} onChange={set('duration_minutes')} className={inputClass} /><span className="mt-1 block text-[10px] font-medium text-slate-400">Counts down for every student in this assessment. Empty = no time limit.</span></label>
        <label className={labelClass}>Attempt limit<input min="1" type="number" value={form.attempt_limit} onChange={set('attempt_limit')} className={inputClass} /></label>
        <label className={labelClass}>Result rule<select value={form.result_selection_rule} onChange={set('result_selection_rule')} className={inputClass}><option value="highest">Highest</option><option value="latest">Latest</option><option value="first">First</option></select></label>
        <label className={labelClass}>Release mode<select value={form.result_release_mode} onChange={set('result_release_mode')} className={inputClass}><option value="manual">Manual</option><option value="immediate">Immediate</option><option value="scheduled">Scheduled</option></select></label>
        {form.result_release_mode === 'scheduled' && <label className={labelClass}>Scheduled release<input required type="datetime-local" value={String(form.scheduled_release_at || '').slice(0, 16)} onChange={set('scheduled_release_at')} className={inputClass} /></label>}
      </div>
      <div className="space-y-2">
        <label className={labelClass}>Assigned Groups (Choose 1 or more)</label>
        <select
          value=""
          onChange={handleAssignGroup}
          className={inputClass}
        >
          <option value="" disabled>
            {selectableGroups.length === 0 && selectedGroups.length > 0
              ? '-- All available groups assigned --'
              : '-- Choose a group to assign --'}
          </option>
          {selectableGroups.map((group) => {
            const displayName = group.name?.startsWith('Group') ? group.name : `Group ${group.name}`
            return (
              <option key={group.id} value={group.id}>
                {displayName}
              </option>
            )
          })}
        </select>
        {selectedGroups.length > 0 && (
          <div className="flex flex-wrap gap-2 pt-1">
            {selectedGroups.map((group) => {
              const displayName = group.name?.startsWith('Group') ? group.name : `Group ${group.name}`
              return (
                <span
                  key={group.id}
                  className="inline-flex items-center gap-2 rounded-full border border-mint-400 bg-teal-50 px-3.5 py-1.5 text-xs font-semibold text-ink-900 shadow-sm"
                >
                  <Users size={14} className="text-mint-500 shrink-0" />
                  <span>{displayName}</span>
                  <button
                    type="button"
                    onClick={() => handleUnassignGroup(group.id)}
                    className="flex h-4 w-4 cursor-pointer items-center justify-center rounded-full bg-ink-900/10 text-[10px] font-bold text-ink-900 transition hover:bg-red-500 hover:text-white"
                    title="Unassign group"
                  >
                    ✕
                  </button>
                </span>
              )
            })}
          </div>
        )}
      </div>
      <div className="grid gap-2 rounded-xl bg-slate-50 p-3 text-xs font-semibold text-slate-700 sm:grid-cols-3">
        <label className="flex gap-2"><input type="checkbox" checked={form.personalization_enabled} disabled={graded} onChange={set('personalization_enabled')} />Personalize per Student</label>
        <label className="flex gap-2"><input type="checkbox" checked={form.randomize_item_order} onChange={set('randomize_item_order')} />Randomize item order</label>
        <label className="flex gap-2"><input type="checkbox" checked={form.randomize_option_order} onChange={set('randomize_option_order')} />Randomize option order</label>
      </div>
      {graded && <p className="text-xs text-slate-500">Graded work rejects per-Student personalization. Equivalent forms remain allowed under one blueprint.</p>}
      <div className="flex justify-end gap-2"><button type="button" onClick={onClose} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold">Cancel</button><button disabled={busy} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white">{busy ? 'Saving…' : 'Save settings'}</button></div>
    </form>
  </Modal>
}

const blankBlueprint = () => ({
  total_marks: '',
  rows: [],
  type_counts: Object.values(QUESTION_TYPE).map((question_type) => ({ question_type, item_count: 0 })),
})

export default function AssessmentBuilder() {
  const { user, can, activeRole } = useUser()
  const canRelease = can(CAPABILITY.ASSESSMENT_RELEASE)
  const canCreate = can(CAPABILITY.ASSESSMENT_CREATE)
  const canUpdate = can(CAPABILITY.ASSESSMENT_UPDATE)
  const canPublish = can(CAPABILITY.ASSESSMENT_PUBLISH)
  const [assessments, setAssessments] = useState([])
  const [topics, setTopics] = useState([])
  const [modules, setModules] = useState([])
  const [structures, setStructures] = useState([])
  const [selectedId, setSelectedId] = useState('')
  const [blueprint, setBlueprint] = useState(blankBlueprint())
  const [editor, setEditor] = useState(undefined)
  const [loading, setLoading] = useState(true)
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const [assessmentData, topicData, structureData, moduleData] = await Promise.all([
        listManagedAssessments(),
        listTopics(),
        fetchCollection(portalPaths.academicStructure).catch(() => []),
        listAcademicModules().catch(() => []),
      ])
      const items = assessmentData.items || []
      setAssessments(items)
      setTopics(Array.isArray(topicData) ? topicData : topicData.items || [])
      setStructures(Array.isArray(structureData) ? structureData : structureData?.items || [])
      setModules(Array.isArray(moduleData) ? moduleData : moduleData?.items || [])
      setSelectedId((current) => items.some((item) => String(item.id) === String(current)) ? current : items[0]?.id || '')
    } catch (failure) { setError(failure.message) } finally { setLoading(false) }
  }, [])
  useEffect(() => { load() }, [load])

  useEffect(() => {
    if (!selectedId) { setBlueprint(blankBlueprint()); return }
    getBlueprint(selectedId).then((data) => {
      if (data && Array.isArray(data.rows) && data.rows.length > 0) {
        setBlueprint({
          total_marks: data.total_marks || '',
          rows: data.rows.map((r) => ({ ...r, session_ids: Array.isArray(r.session_ids) ? r.session_ids : [] })),
          type_counts: Array.isArray(data.type_counts) && data.type_counts.length > 0
            ? data.type_counts
            : blankBlueprint().type_counts,
        })
      } else {
        setBlueprint(blankBlueprint())
      }
    }).catch((failure) => setError(failure.message))
  }, [selectedId])

  const selected = useMemo(() => assessments.find((item) => String(item.id) === String(selectedId)), [assessments, selectedId])

  const diplomaId = useMemo(() => {
    if (user?.academic_scope?.diploma_node_id) return user.academic_scope.diploma_node_id
    if (user?.academic_scopes?.[0]?.diploma_node_id) return user.academic_scopes[0].diploma_node_id
    if (selected?.groups?.length && structures.length) {
      const firstGroupId = selected.groups[0].id
      const matchedDiploma = structures.find((d) =>
        (d.groups || []).some((g) => String(g.id) === String(firstGroupId))
      )
      if (matchedDiploma) return matchedDiploma.id
    }
    return null
  }, [user, selected, structures])

  const availableDiploma = useMemo(() => {
    if (!structures.length) return null
    if (diplomaId) {
      const found = structures.find((d) => String(d.id) === String(diplomaId))
      if (found) return found
    }
    return structures[0] || null
  }, [structures, diplomaId])

  const availableSessions = useMemo(() => {
    if (!availableDiploma) {
      return structures.flatMap((d) => d.session_nodes || [])
    }
    return availableDiploma.session_nodes || []
  }, [availableDiploma, structures])

  const availableModules = useMemo(() => {
    if (!modules.length) {
      if (!availableDiploma) return topics
      const dipId = availableDiploma.id
      const filtered = topics.filter((t) => !t.diploma_node_id || String(t.diploma_node_id) === String(dipId))
      return filtered.length > 0 ? filtered : topics
    }

    if (!availableDiploma) return modules

    const dipId = String(availableDiploma.id).toLowerCase()
    const dipTitle = String(availableDiploma.title || availableDiploma.name || '').toLowerCase()

    const filtered = modules.filter((m) => {
      const mDiplomaNodeId = m.diploma_node_id ? String(m.diploma_node_id).toLowerCase() : ''
      const mDiplomaId = m.diploma_id ? String(m.diploma_id).toLowerCase() : ''
      return mDiplomaNodeId === dipId || mDiplomaId === dipTitle || mDiplomaId === dipId
    })

    return filtered.length > 0 ? filtered : modules
  }, [modules, topics, availableDiploma])

  const selectableModules = useMemo(() => {
    const selectedTopicIds = new Set(blueprint.rows.map((r) => String(r.topic_id)))
    return availableModules.filter((m) => !selectedTopicIds.has(String(m.id || m.topic_id)))
  }, [availableModules, blueprint.rows])

  const selectedModulePills = useMemo(() => {
    return blueprint.rows.map((row) => {
      const mod = modules.find((m) => String(m.id || m.topic_id) === String(row.topic_id))
      const topic = topics.find((t) => String(t.id) === String(row.topic_id))
      return {
        id: row.topic_id,
        name: mod?.name || topic?.name || `Module #${row.topic_id}`,
      }
    })
  }, [blueprint.rows, modules, topics])

  const handleAddModule = (event) => {
    const moduleId = event.target.value
    if (!moduleId) return
    if (!blueprint.rows.some((r) => String(r.topic_id) === String(moduleId))) {
      setBlueprint((current) => ({
        ...current,
        rows: [
          ...current.rows,
          { topic_id: moduleId, weight_percentage: 0, easy_count: 0, medium_count: 0, hard_count: 0, session_ids: [] },
        ],
      }))
    }
    event.target.value = ''
  }

  const handleRemoveModule = (moduleId) => {
    setBlueprint((current) => ({
      ...current,
      rows: current.rows.filter((r) => String(r.topic_id) !== String(moduleId)),
    }))
  }

  const handleAddSessionToRow = (rowIndex, sessionId) => {
    if (!sessionId) return
    setBlueprint((current) => ({
      ...current,
      rows: current.rows.map((row, idx) => {
        if (idx !== rowIndex) return row
        const currentSessionIds = row.session_ids || []
        if (currentSessionIds.some((id) => String(id) === String(sessionId))) return row
        return {
          ...row,
          session_ids: [...currentSessionIds, sessionId],
        }
      }),
    }))
  }

  const handleRemoveSessionFromRow = (rowIndex, sessionId) => {
    setBlueprint((current) => ({
      ...current,
      rows: current.rows.map((row, idx) => {
        if (idx !== rowIndex) return row
        return {
          ...row,
          session_ids: (row.session_ids || []).filter((id) => String(id) !== String(sessionId)),
        }
      }),
    }))
  }

  const rowItems = blueprint.rows.reduce((sum, row) => sum + Number(row.easy_count) + Number(row.medium_count) + Number(row.hard_count), 0)
  const typeItems = blueprint.type_counts.reduce((sum, row) => sum + Number(row.item_count), 0)
  const weights = blueprint.rows.reduce((sum, row) => sum + Number(row.weight_percentage), 0)
  const changeRow = (index, key, value) => setBlueprint((current) => ({ ...current, rows: current.rows.map((row, rowIndex) => rowIndex === index ? { ...row, [key]: value } : row) }))
  const changeType = (index, value) => setBlueprint((current) => ({ ...current, type_counts: current.type_counts.map((row, rowIndex) => rowIndex === index ? { ...row, item_count: value } : row) }))
  const blueprintValid = Boolean(selected) && blueprint.rows.length > 0 && weights === 100 && rowItems > 0 && rowItems === typeItems && Number(blueprint.total_marks) > 0

  // The academic is the approver, so they may still edit an assessment while it
  // is under their review; everyone else edits only Draft/Rejected work.
  const editableStatuses = activeRole === 'academic_administrator'
    ? ['draft', 'rejected', 'in_review']
    : ['draft', 'rejected']
  const blueprintLocked = !(canUpdate && editableStatuses.includes(selected?.status))

  const blueprintPayload = () => ({
    total_marks: Number(blueprint.total_marks),
    rows: blueprint.rows.map((row) => ({
      ...row,
      weight_percentage: Number(row.weight_percentage),
      easy_count: Number(row.easy_count),
      medium_count: Number(row.medium_count),
      hard_count: Number(row.hard_count),
      session_ids: Array.isArray(row.session_ids) ? row.session_ids : [],
    })),
    type_counts: blueprint.type_counts.map((row) => ({ ...row, item_count: Number(row.item_count) })),
  })

  const save = async () => {
    if (!selected) return; setBusy(true); setError(''); setMessage('')
    try {
      await saveBlueprint(selected.id, blueprintPayload())
      setMessage('Blueprint saved and validated.')
      const freshData = await getBlueprint(selected.id)
      if (freshData?.rows?.length) {
        setBlueprint({
          total_marks: freshData.total_marks || '',
          rows: freshData.rows.map((r) => ({ ...r, session_ids: Array.isArray(r.session_ids) ? r.session_ids : [] })),
          type_counts: freshData.type_counts?.length ? freshData.type_counts : blueprint.type_counts,
        })
      }
    } catch (failure) {
      setError(failure.message)
    } finally {
      setBusy(false)
    }
  }
  const publish = async () => { if (!selected || !blueprintValid) return; setBusy(true); setError(''); setMessage(''); try { await publishManagedAssessment(selected.id); setMessage('Assessment published.'); await load() } catch (failure) { setError(failure.message) } finally { setBusy(false) } }
  const submitReview = async () => {
    if (!selected || !blueprintValid) return
    setBusy(true); setError(''); setMessage('')
    try {
      // Persist the blueprint the instructor sees before it reaches the academic.
      await saveBlueprint(selected.id, blueprintPayload())
      await submitAssessmentForReview(selected.id)
      setMessage('Assessment sent for Academic review.')
      await load()
    } catch (failure) { setError(failure.message) } finally { setBusy(false) }
  }
  const decideReview = async (decision) => { if (!selected) return; const reason = decision === 'reject' ? window.prompt('Reason for rejection:') : ''; if (decision === 'reject' && !reason?.trim()) return; setBusy(true); setError(''); setMessage(''); try { await decideAssessmentReview(selected.id, decision, reason); setMessage(`Assessment ${decision === 'approve' ? 'approved' : 'rejected'}.`); await load() } catch (failure) { setError(failure.message) } finally { setBusy(false) } }
  const release = async () => { if (!selected) return; setBusy(true); setError(''); setMessage(''); try { await releaseAssessmentResults(selected.id); setMessage('Results released.') } catch (failure) { setError(failure.message) } finally { setBusy(false) } }

  return <div className="animate-in">
    <PageIntro title="Assessment Builder" description="Configure assessment defaults and one complete blueprint for comparable graded work." action={canCreate ? <button onClick={() => setEditor(null)} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white"><Plus size={15} /> New assessment</button> : null} />
    {loading ? <StatGridSkeleton count={3} className="mb-6 xl:grid-cols-3" /> : <div className="mb-6 grid gap-4 sm:grid-cols-3"><StatCard icon={ClipboardCheck} label="Assessments" value={String(assessments.length)} /><StatCard icon={ClipboardCheck} label="Blueprint items" value={String(rowItems)} tone="blue" /><StatCard icon={ClipboardCheck} label="Topic weight" value={`${weights}%`} tone={weights === 100 ? 'mint' : 'amber'} /></div>}
    {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}{message && <p className="mb-4 rounded-xl bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-700">{message}</p>}
    {loading ? <DetailSkeleton /> : !assessments.length ? <Panel><EmptyState icon={ClipboardCheck} title="No assessments yet" description="Create an assessment to configure its type defaults and blueprint." /></Panel> : <div className="grid gap-6 xl:grid-cols-[300px_1fr]">
      <Panel className="p-4"><p className="mb-3 text-xs font-bold uppercase tracking-wider text-slate-400">Assessments</p><div className="space-y-2">{assessments.map((assessment) => <button key={assessment.id} onClick={() => { setSelectedId(assessment.id); setMessage(''); setError('') }} className={`w-full rounded-2xl border p-4 text-left transition ${String(assessment.id) === String(selectedId) ? 'border-mint-400 bg-teal-50 shadow-sm' : 'border-slate-200 hover:border-slate-300 hover:bg-slate-50'}`}><div className="flex justify-between gap-2"><span className="text-sm font-bold text-ink-950">{assessment.title}</span><Pill tone={assessment.status === 'published' ? 'mint' : 'slate'}>{assessment.status}</Pill></div><p className="mt-2 text-[11px] text-slate-500">{TYPE_LABELS[assessment.type] || assessment.type} · {assessment.form_count} form(s)</p>{activeRole === 'academic_administrator' && assessment.creator?.name && <p className="mt-1 text-[10px] font-semibold text-slate-400">Created by: {assessment.creator.name}</p>}</button>)}</div></Panel>
      <Panel><SectionHeader title={selected?.title || 'Blueprint'} subtitle={`Rows: ${rowItems} items · Type allocation: ${typeItems} items`} action={canUpdate ? <button title={editableStatuses.includes(selected?.status) ? 'Edit assessment settings' : 'Assessment is locked after approval or publication'} onClick={() => setEditor(selected)} disabled={!selected || !editableStatuses.includes(selected?.status)} className="grid h-9 w-9 place-items-center rounded-lg border border-slate-200 transition hover:border-mint-400 disabled:cursor-not-allowed disabled:opacity-40"><Edit3 size={15} /></button> : null} /><div className="space-y-5 p-5 sm:p-6">
        {selected?.status === 'in_review' && <p className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs font-semibold text-amber-800">{activeRole === 'academic_administrator' ? 'Under your review — adjust the blueprint or settings if needed, then Approve or Reject.' : 'This assessment is awaiting Academic approval.'}</p>}
        {selected?.status === 'rejected' && <p className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-xs font-semibold text-rose-800">Rejected: {selected.rejection_reason || 'No reason provided.'} Update it, then submit it again.</p>}
        <div className="grid gap-2 sm:grid-cols-3"><div className={`rounded-xl border p-3 text-xs font-bold ${weights === 100 ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-amber-200 bg-amber-50 text-amber-700'}`}>Topic weights: {weights}% / 100%</div><div className={`rounded-xl border p-3 text-xs font-bold ${rowItems === typeItems && rowItems > 0 ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-amber-200 bg-amber-50 text-amber-700'}`}>Item allocation: {rowItems} / {typeItems}</div><div className={`rounded-xl border p-3 text-xs font-bold ${Number(blueprint.total_marks) > 0 ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-amber-200 bg-amber-50 text-amber-700'}`}>Total marks: {blueprint.total_marks || 0}</div></div>
        {!blueprintValid && <div className="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs leading-5 text-amber-800"><CircleAlert size={16} className="mt-0.5 shrink-0" />Complete the blueprint: topic weights must total 100%, difficulty counts must match question-type counts, and total marks must be greater than zero.</div>}
        
        <div className="grid gap-4 sm:grid-cols-2 items-start">
          {/* Left: Add modules */}
          <div className="space-y-2">
            <label className={labelClass}>Add modules</label>
            <select
              disabled={blueprintLocked}
              value=""
              onChange={handleAddModule}
              className={`${inputClass} disabled:bg-slate-100`}
            >
              <option value="" disabled>
                {selectableModules.length === 0 && blueprint.rows.length > 0
                  ? '-- All modules added --'
                  : '-- Choose a module to add --'}
              </option>
              {selectableModules.map((module) => (
                <option key={module.id} value={module.id}>
                  {module.name}
                </option>
              ))}
            </select>
            {selectedModulePills.length > 0 && (
              <div className="flex flex-wrap gap-2 pt-1">
                {selectedModulePills.map((module) => (
                  <span
                    key={module.id}
                    className="inline-flex items-center gap-2 rounded-full border border-mint-400 bg-teal-50 px-3.5 py-1.5 text-xs font-semibold text-ink-900 shadow-sm"
                  >
                    <BookOpen size={14} className="text-mint-500 shrink-0" />
                    <span>{module.name}</span>
                    <button
                      type="button"
                      disabled={blueprintLocked}
                      onClick={() => handleRemoveModule(module.id)}
                      className="flex h-4 w-4 cursor-pointer items-center justify-center rounded-full bg-ink-900/10 text-[10px] font-bold text-ink-900 transition hover:bg-red-500 hover:text-white disabled:cursor-not-allowed disabled:opacity-40"
                      title="Deselect module"
                    >
                      ✕
                    </button>
                  </span>
                ))}
              </div>
            )}
          </div>

          {/* Right: Total marks */}
          <div className="space-y-2">
            <label className={labelClass}>Total marks</label>
            <input
              disabled={blueprintLocked}
              type="number"
              min="0.01"
              step="0.01"
              value={blueprint.total_marks}
              onChange={(event) => setBlueprint((current) => ({ ...current, total_marks: event.target.value }))}
              className={`${inputClass} disabled:bg-slate-100`}
              placeholder="e.g. 10"
            />
          </div>
        </div>

        <div>
          <div className="mb-2">
            <p className="text-xs font-bold text-slate-700">Topic, weight and difficulty distribution</p>
          </div>
          {blueprint.rows.length === 0 ? (
            <div className="rounded-xl border border-dashed border-slate-200 bg-slate-50/50 p-6 text-center text-xs text-slate-500">
              No modules selected yet. Select a module from the "Add modules" dropdown above to configure its blueprint distribution.
            </div>
          ) : (
            <div className="space-y-3">
              {blueprint.rows.map((row, index) => {
                const mod = modules.find((m) => String(m.id || m.topic_id) === String(row.topic_id))
                const topic = mod || topics.find((item) => String(item.id) === String(row.topic_id))
                const moduleSessions = (mod?.sessions && mod.sessions.length > 0) ? mod.sessions : availableSessions
                const rowSessionIds = row.session_ids || []
                const selectableSessionsForRow = moduleSessions.filter(
                  (s) => !rowSessionIds.some((id) => String(id) === String(s.id || s.session_id))
                )

                return (
                  <div
                    key={`${row.topic_id}-${index}`}
                    className="grid gap-3 rounded-2xl border border-slate-200 bg-slate-50/50 p-4 lg:grid-cols-[1.8fr_repeat(4,1fr)_auto] items-start"
                  >
                    {/* Module box with module name on top and session selector */}
                    <div className="space-y-2">
                      <p className="text-xs font-bold text-ink-950 truncate" title={topic?.name || `Module #${row.topic_id}`}>
                        {topic?.name || `Module #${row.topic_id}`}
                      </p>
                      <select
                        disabled={blueprintLocked}
                        value=""
                        onChange={(event) => {
                          handleAddSessionToRow(index, event.target.value)
                          event.target.value = ''
                        }}
                        className="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs outline-none focus:border-mint-400 focus:ring-4 focus:ring-teal-500/5 disabled:bg-slate-100"
                      >
                        <option value="" disabled>
                          {moduleSessions.length === 0
                            ? '-- No sessions available --'
                            : selectableSessionsForRow.length === 0 && rowSessionIds.length > 0
                            ? '-- All sessions selected --'
                            : 'Select sessions'}
                        </option>
                        {selectableSessionsForRow.map((session) => (
                          <option key={session.id || session.session_id} value={session.id || session.session_id}>
                            {session.title || session.name}
                          </option>
                        ))}
                      </select>

                      {rowSessionIds.length > 0 && (
                        <div className="flex flex-wrap gap-1.5 pt-0.5">
                          {rowSessionIds.map((sessionId) => {
                            const sessionObj = moduleSessions.find((s) => String(s.id || s.session_id) === String(sessionId))
                              || availableSessions.find((s) => String(s.id) === String(sessionId))
                            const displayName = sessionObj?.title || sessionObj?.name || `Session #${sessionId}`
                            return (
                              <span
                                key={sessionId}
                                className="inline-flex items-center gap-1.5 rounded-full border border-mint-400 bg-teal-50 px-2.5 py-1 text-xs font-semibold text-ink-900 shadow-sm"
                              >
                                <Calendar size={12} className="text-mint-500 shrink-0" />
                                <span>{displayName}</span>
                                <button
                                  type="button"
                                  disabled={blueprintLocked}
                                  onClick={() => handleRemoveSessionFromRow(index, sessionId)}
                                  className="flex h-3.5 w-3.5 cursor-pointer items-center justify-center rounded-full bg-ink-900/10 text-[9px] font-bold text-ink-900 transition hover:bg-red-500 hover:text-white disabled:cursor-not-allowed disabled:opacity-40"
                                  title="Deselect session"
                                >
                                  ✕
                                </button>
                              </span>
                            )
                          })}
                        </div>
                      )}
                    </div>

                    {/* Weight (%) */}
                    <label className="text-[10px] font-bold uppercase tracking-wider text-slate-500">
                      Weight (%)
                      <input
                        disabled={blueprintLocked}
                        type="number"
                        min="0"
                        value={row.weight_percentage}
                        onChange={(event) => changeRow(index, 'weight_percentage', event.target.value)}
                        className="mt-1 w-full rounded-lg border border-slate-200 bg-white px-2 py-2 text-xs disabled:bg-slate-100"
                      />
                    </label>

                    {/* Easy */}
                    <label className="text-[10px] font-bold uppercase tracking-wider text-slate-500">
                      Easy
                      <input
                        disabled={blueprintLocked}
                        type="number"
                        min="0"
                        value={row.easy_count}
                        onChange={(event) => changeRow(index, 'easy_count', event.target.value)}
                        className="mt-1 w-full rounded-lg border border-slate-200 bg-white px-2 py-2 text-xs disabled:bg-slate-100"
                      />
                    </label>

                    {/* Normal */}
                    <label className="text-[10px] font-bold uppercase tracking-wider text-slate-500">
                      Normal
                      <input
                        disabled={blueprintLocked}
                        type="number"
                        min="0"
                        value={row.medium_count}
                        onChange={(event) => changeRow(index, 'medium_count', event.target.value)}
                        className="mt-1 w-full rounded-lg border border-slate-200 bg-white px-2 py-2 text-xs disabled:bg-slate-100"
                      />
                    </label>

                    {/* Hard */}
                    <label className="text-[10px] font-bold uppercase tracking-wider text-slate-500">
                      Hard
                      <input
                        disabled={blueprintLocked}
                        type="number"
                        min="0"
                        value={row.hard_count}
                        onChange={(event) => changeRow(index, 'hard_count', event.target.value)}
                        className="mt-1 w-full rounded-lg border border-slate-200 bg-white px-2 py-2 text-xs disabled:bg-slate-100"
                      />
                    </label>

                    {/* Remove row */}
                    <button
                      type="button"
                      title="Remove module row"
                      disabled={blueprintLocked}
                      onClick={() => handleRemoveModule(row.topic_id)}
                      className="mt-5 grid h-8 w-8 place-items-center rounded-lg text-slate-400 transition hover:bg-rose-50 hover:text-rose-600 disabled:cursor-not-allowed disabled:opacity-30"
                    >
                      <Trash2 size={14} />
                    </button>
                  </div>
                )
              })}
            </div>
          )}
        </div>
        <div><p className="mb-2 text-xs font-bold text-slate-700">Item counts per question type</p><div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">{blueprint.type_counts.map((row, index) => <label key={row.question_type} className="rounded-xl border border-slate-200 p-3 text-[11px] font-bold text-slate-600">{QUESTION_LABELS[row.question_type] || row.question_type}<input disabled={blueprintLocked} type="number" min="0" value={row.item_count} onChange={(event) => changeType(index, event.target.value)} className="mt-2 w-full rounded-lg border border-slate-200 px-2 py-2 text-sm disabled:bg-slate-100" /></label>)}</div></div>
        <div className="flex flex-wrap justify-end gap-2">{canUpdate && <button title={!blueprintValid ? 'Complete the blueprint validation first' : 'Save blueprint'} onClick={save} disabled={busy || !editableStatuses.includes(selected?.status) || !blueprintValid} className="inline-flex items-center gap-2 rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold transition hover:border-mint-400 disabled:cursor-not-allowed disabled:opacity-40"><Save size={14} /> Save blueprint</button>}{activeRole === 'instructor' && ['draft', 'rejected'].includes(selected?.status) && <button onClick={submitReview} disabled={busy || !blueprintValid} className="inline-flex items-center gap-2 rounded-xl bg-amber-600 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-40"><Send size={14} /> Submit for review</button>}{activeRole === 'academic_administrator' && selected?.status === 'in_review' && <><button onClick={() => decideReview('reject')} disabled={busy} className="rounded-xl border border-rose-200 px-4 py-2.5 text-xs font-bold text-rose-700">Reject</button><button onClick={() => decideReview('approve')} disabled={busy} className="inline-flex items-center gap-2 rounded-xl bg-emerald-600 px-4 py-2.5 text-xs font-bold text-white"><ClipboardCheck size={14} /> Approve</button></>}{canPublish && selected?.is_graded && <button title={!['draft', 'rejected', 'approved'].includes(selected?.status) ? 'This assessment cannot be published in its current state' : !blueprintValid ? 'Complete the blueprint first' : 'Publish assessment'} onClick={publish} disabled={busy || !['draft', 'rejected', 'approved'].includes(selected?.status) || !blueprintValid} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:cursor-not-allowed disabled:opacity-40"><Send size={14} /> Publish</button>}{canRelease && <button title={selected?.status !== 'published' ? 'Publish the assessment before releasing results' : 'Release results'} onClick={release} disabled={busy || !selected || selected?.status !== 'published'} className="inline-flex items-center gap-2 rounded-xl border border-teal-200 px-4 py-2.5 text-xs font-bold text-teal-800 disabled:cursor-not-allowed disabled:opacity-40"><ClipboardCheck size={14} /> Release results</button>}</div>
      </div></Panel>
    </div>}
    {editor !== undefined && <AssessmentEditor assessment={editor} onClose={() => setEditor(undefined)} onSaved={() => { setEditor(undefined); load() }} />}
  </div>
}
