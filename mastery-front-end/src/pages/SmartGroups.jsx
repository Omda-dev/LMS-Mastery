import { CheckCircle2, ChevronDown, Layers3, Pencil, RefreshCw, Search, Sparkles, Trash2, Users, X } from 'lucide-react'
import { useCallback, useEffect, useMemo, useState } from 'react'
import { listTopics, listTopicSessions } from '../api/assessmentCore'
import {
  createSmartGroup,
  deleteSmartGroup,
  evaluateSmartGroup,
  generateSmartGroupPracticeExam,
  getGroupStudents,
  getInstructorGroups,
  getSmartGroup,
  listScopeStudents,
  listSmartGroups,
  mutateSmartGroupMember,
  previewSmartGroup,
  updateSmartGroup,
} from '../api/instructor'
import MatchPreview from '../components/smart-groups/MatchPreview'
import RuleBuilder from '../components/smart-groups/RuleBuilder'
import { MIN_GROUP_STUDENTS, buildRulePayload, conditionProblems, createCondition, describeRule, validateRule } from '../components/smart-groups/smartGroupRules'
import { EmptyState, ListSkeleton, Modal, PageIntro, Panel, Pill, SectionHeader, StatCard, StatGridSkeleton } from '../components/ui'
import { inputClass, useRemoteList } from './InstructorShared'

function StudentSearch({ students, exclude, onPick, placeholder = 'Search a student by name…' }) {
  const [q, setQ] = useState('')
  const matches = q.trim()
    ? students
      .filter((s) => !exclude.includes(s.id))
      .filter((s) => `${s.full_name || s.name || ''} ${s.external_id || s.email || ''}`.toLowerCase().includes(q.trim().toLowerCase()))
      .slice(0, 8)
    : []

  return (
    <div className="relative">
      <Search size={14} className="pointer-events-none absolute left-3 top-[18px] -translate-y-1/2 text-slate-400" />
      <input value={q} onChange={(event) => setQ(event.target.value)} placeholder={placeholder} className={`${inputClass} mt-0 pl-9`} />
      {!!matches.length && (
        <div className="absolute z-20 mt-1 max-h-56 w-full overflow-y-auto rounded-xl border border-slate-200 bg-white shadow-lg">
          {matches.map((student) => {
            const displayName = student.full_name || student.name || 'Student'
            const detail = student.external_id || student.email || ''
            return (
              <button
                key={student.id}
                onClick={() => {
                  onPick({ ...student, full_name: displayName })
                  setQ('')
                }}
                className="flex w-full items-center justify-between px-3 py-2 text-left text-xs hover:bg-slate-50"
              >
                <span className="font-semibold text-ink-950">{displayName}</span>
                {detail && <span className="text-[10px] text-slate-400">{detail}</span>}
              </button>
            )
          })}
        </div>
      )}
      {q.trim() && !matches.length && <p className="mt-1 px-1 text-[11px] text-slate-400">No matching student found.</p>}
    </div>
  )
}

function ModeTab({ active, onClick, icon: Icon, label, hint }) {
  return (
    <button
      type="button"
      onClick={onClick}
      className={`flex-1 rounded-xl border px-3 py-2 text-left transition ${active ? 'border-mint-400 bg-mint-50 shadow-sm' : 'border-slate-200 bg-white hover:border-slate-300'}`}
    >
      <span className={`flex items-center gap-1.5 text-[11px] font-bold ${active ? 'text-mint-800' : 'text-slate-700'}`}>
        <Icon size={13} />{label}
      </span>
      <span className="mt-0.5 block text-[10px] leading-4 text-slate-400">{hint}</span>
    </button>
  )
}

const evaluationTone = (status) => {
  if (status === 'completed') return 'mint'
  if (status === 'failed') return 'rose'
  if (status === 'running') return 'blue'
  return 'slate'
}

const PAGE_SIZE = 15

// The API clamps per_page to 100 (SmartGroupController::index). Asking for more
// returns the same 100, so growing past it would leave a button that looks
// enabled and does nothing. The list stops there and says so instead.
const MAX_PAGE_SIZE = 100

export function SmartGroups() {
  // The endpoint paginates. Rather than tracking pages and stitching them
  // together, "load more" asks for a longer first page: one request, one cache
  // entry, and no chance of a row going missing or appearing twice when a group
  // is created or deleted between fetches.
  const [limit, setLimit] = useState(PAGE_SIZE)
  const load = useCallback(() => listSmartGroups({ per_page: limit }), [limit])
  const { items, meta, setItems, loading, error, setError, reload } = useRemoteList(`smart-groups?per_page=${limit}`, load)
  const [students, setStudents] = useState([])
  const [allStudents, setAllStudents] = useState([])
  const [academicGroups, setAcademicGroups] = useState([])
  const [selectedGroupId, setSelectedGroupId] = useState('')
  const [loadingGroupStudents, setLoadingGroupStudents] = useState(false)
  const [topics, setTopics] = useState([])
  const [form, setForm] = useState({ name: '', topic_id: '', purpose: '' })
  const [picked, setPicked] = useState([])
  const [creating, setCreating] = useState(false)
  const [busy, setBusy] = useState('')
  const [editingId, setEditingId] = useState(null)
  const [editForm, setEditForm] = useState({ name: '', topic_id: '', purpose: '' })

  // Automatic membership: a rule the server evaluates, previewed before it is saved.
  const [mode, setMode] = useState('manual')
  const [rule, setRule] = useState({ operator: 'AND', conditions: [createCondition()] })
  const [preview, setPreview] = useState(null)
  const [previewing, setPreviewing] = useState(false)
  const [previewSignature, setPreviewSignature] = useState('')

  const [confirmEvaluate, setConfirmEvaluate] = useState(null)
  // How many questions the last generation assigned, per group. The call is the
  // only place that number is reported, and a paper of zero is the symptom an
  // instructor needs to see rather than a silent success.
  const [practiceResult, setPracticeResult] = useState({})
  const [expandedId, setExpandedId] = useState('')
  const [history, setHistory] = useState({})
  const [searchQuery, setSearchQuery] = useState('')
  const [statusFilter, setStatusFilter] = useState('all')

  const filteredItems = useMemo(() => {
    return items.filter((group) => {
      if (statusFilter !== 'all' && group.status !== statusFilter) {
        return false
      }
      if (searchQuery.trim()) {
        const q = searchQuery.trim().toLowerCase()
        const name = (group.name || '').toLowerCase()
        const topic = (group.focus_topic?.name || '').toLowerCase()
        const purpose = (group.purpose || '').toLowerCase()
        if (!name.includes(q) && !topic.includes(q) && !purpose.includes(q)) {
          return false
        }
      }
      return true
    })
  }, [items, statusFilter, searchQuery])

  useEffect(() => {
    listScopeStudents().then((data) => {
      const list = Array.isArray(data) ? data : []
      setAllStudents(list)
      setStudents(list)
    }).catch(() => {})

    getInstructorGroups().then((data) => {
      setAcademicGroups(Array.isArray(data) ? data : [])
    }).catch(() => {})

    listTopics().then((data) => setTopics(Array.isArray(data) ? data : [])).catch(() => {})
  }, [])

  const [topicSessions, setTopicSessions] = useState([])
  const [selectedSessionIds, setSelectedSessionIds] = useState([])

  const availableToAppend = useMemo(
    () => topicSessions.filter((s) => !selectedSessionIds.includes(s.id)),
    [topicSessions, selectedSessionIds],
  )

  useEffect(() => {
    if (form.topic_id) {
      listTopicSessions(form.topic_id)
        .then((data) => {
          const list = Array.isArray(data) ? data : []
          setTopicSessions(list)
          setSelectedSessionIds([])
        })
        .catch(() => {
          setTopicSessions([])
          setSelectedSessionIds([])
        })
    } else {
      setTopicSessions([])
      setSelectedSessionIds([])
    }
  }, [form.topic_id])

  const handleGroupChange = async (groupId) => {
    setSelectedGroupId(groupId)
    setPicked([])
    if (!groupId) {
      setStudents(allStudents)
      return
    }
    const groupObj = academicGroups.find((g) => String(g.id) === String(groupId))
    if (groupObj && !form.name.trim()) {
      setForm((current) => ({
        ...current,
        name: `[${groupObj.name}] `,
      }))
    }
    setLoadingGroupStudents(true)
    try {
      const res = await getGroupStudents(groupId)
      const list = Array.isArray(res?.items) ? res.items : []
      setStudents(list.map((s) => ({ ...s, full_name: s.full_name || s.name || 'Student' })))
    } catch {
      setStudents(allStudents)
    } finally {
      setLoadingGroupStudents(false)
    }
  }

  const studentLabel = (id, fallback) =>
    fallback ||
    students.find((s) => s.id === id)?.full_name ||
    students.find((s) => s.id === id)?.name ||
    allStudents.find((s) => s.id === id)?.full_name ||
    allStudents.find((s) => s.id === id)?.name ||
    'Student'
  const topicName = useCallback(
    (id) => {
      const topic = topics.find((entry) => entry.id === id)
      return topic ? topic.name || topic.title || '' : ''
    },
    [topics],
  )
  const editing = items.find((group) => group.id === editingId) || null

  const automatic = mode === 'automatic'
  const rulePayload = useMemo(
    () => (automatic ? buildRulePayload(rule.operator, rule.conditions, form.topic_id) : null),
    [automatic, rule.operator, rule.conditions, form.topic_id],
  )
  const previewStale = automatic && previewSignature && JSON.stringify(rulePayload) !== previewSignature
  const ruleProblem = automatic ? validateRule(rule.operator, rule.conditions, form.topic_id) : ''
  const problems = useMemo(
    () => (automatic ? conditionProblems(rule.conditions, form.topic_id) : {}),
    [automatic, rule.conditions, form.topic_id],
  )

  const matchedCount = preview && !previewStale ? preview.matched_count ?? preview.count ?? 0 : null
  const canCreate = automatic
    ? Boolean(form.name.trim()) && !ruleProblem && (matchedCount === null || matchedCount >= MIN_GROUP_STUDENTS)
    : Boolean(form.name.trim() && form.topic_id && picked.length >= MIN_GROUP_STUDENTS)

  const resetForm = () => {
    setForm({ name: '', topic_id: '', purpose: '' })
    setPicked([])
    setRule({ operator: 'AND', conditions: [createCondition()] })
    setPreview(null)
    setPreviewSignature('')
    setSelectedGroupId('')
    setStudents(allStudents)
    setSelectedSessionIds([])
    setTopicSessions([])
  }

  const runPreview = async () => {
    if (ruleProblem) {
      setError(ruleProblem)
      return
    }
    setPreviewing(true)
    setError('')
    try {
      const result = await previewSmartGroup(rulePayload)
      setPreview(result)
      setPreviewSignature(JSON.stringify(rulePayload))
    } catch (failure) {
      setPreview(null)
      setPreviewSignature('')
      setError(failure.message)
    } finally {
      setPreviewing(false)
    }
  }

  const create = async () => {
    if (!canCreate) {
      setError(automatic
        ? ruleProblem || 'Name the group and build a rule that matches at least 2 students.'
        : `Enter a name, pick a topic, and add at least ${MIN_GROUP_STUDENTS} students.`)
      return
    }
    setCreating(true)
    setError('')
    try {
      const body = {
        name: form.name.trim(),
        purpose: form.purpose.trim() || null,
      }
      // topic_id is optional on the automatic path: the server copies it into any
      // condition that left one out, but a rule can also carry its own per topic.
      if (form.topic_id) body.topic_id = form.topic_id
      if (selectedSessionIds.length) body.session_ids = selectedSessionIds
      if (automatic) Object.assign(body, rulePayload)
      else body.students = picked.map((p) => p.id)

      await createSmartGroup(body)
      resetForm()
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

  // The list endpoint loads rules but not evaluations, so the run history is
  // fetched per group the first time it is opened rather than for every card.
  const loadHistory = async (groupId) => {
    setError('')
    setHistory((current) => ({ ...current, [groupId]: 'loading' }))
    try {
      const full = await getSmartGroup(groupId)
      setHistory((current) => ({
        ...current,
        [groupId]: Array.isArray(full?.evaluations) ? full.evaluations : [],
      }))
    } catch (failure) {
      setHistory((current) => ({ ...current, [groupId]: [] }))
      setError(failure.message)
    }
  }

  const toggleHistory = (group) => {
    if (expandedId === group.id) {
      setExpandedId('')
      return
    }
    setExpandedId(group.id)
    if (!history[group.id]) loadHistory(group.id)
  }

  const runEvaluate = async (group) => {
    setBusy(group.id)
    setError('')
    try {
      await evaluateSmartGroup(group.id)
      setConfirmEvaluate(null)
      await reload()
      if (history[group.id]) await loadHistory(group.id)
    } catch (failure) {
      setError(failure.message)
    } finally {
      setBusy('')
    }
  }

  const runGeneratePractice = async (group) => {
    setBusy(group.id)
    setError('')
    try {
      const result = await generateSmartGroupPracticeExam(group.id)
      setPracticeResult((current) => ({ ...current, [group.id]: Number(result?.imported_count ?? 0) }))
    } catch (failure) {
      setError(failure.message)
    } finally {
      setBusy('')
    }
  }

  const pendingCount = items.filter((group) => group.status === 'pending_approval').length
  const automaticCount = items.filter((group) => (group.rules || []).length > 0).length

  // meta.total counts every group; the two tallies above can only see the rows
  // that have been loaded, so while more remain they are described as such
  // rather than presented as totals they are not.
  const total = meta?.total ?? items.length
  const atServerLimit = items.length >= MAX_PAGE_SIZE
  const hasMore = items.length < total && !atServerLimit
  const loadedHint = hasMore ? `In the ${items.length} loaded` : null
  // meta describes the page that actually arrived, so while it reports a page
  // smaller than the one just asked for, the larger fetch is still in flight.
  const loadingMore = (meta?.per_page ?? limit) < limit

  return (
    <div className="animate-in">
      <PageIntro eyebrow="Instructor" title="Smart Group" description="Create a learning-support group by picking students yourself, or by writing a rule that selects them from mastery data. An Academic Administrator approves it before any student sees it — after approval the roster is locked." />
      {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
      {loading ? <StatGridSkeleton count={4} className="mb-6 xl:grid-cols-4" /> : (
      <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard icon={Layers3} label="Your groups" value={String(total)} hint="Manual + automatic" />
        <StatCard icon={Sparkles} label="Rule based" value={String(automaticCount)} hint={loadedHint || 'Membership from mastery'} tone="violet" />
        <StatCard icon={Users} label="Students in scope" value={String(students.length)} hint="Eligible to add" tone="blue" />
        <StatCard icon={CheckCircle2} label="Awaiting approval" value={String(pendingCount)} hint={loadedHint || 'Editable until reviewed'} tone="violet" />
      </div>
      )}
      <div className="grid gap-6 xl:grid-cols-[400px_1fr]">
        <Panel>
          <SectionHeader title="New group" subtitle="Pick students yourself, or write a rule and preview who it matches. Either way it needs at least 2 students and goes to Academic for approval." />
          <div className="space-y-3 p-5 sm:p-6">
            <div className="flex gap-2">
              <ModeTab active={!automatic} onClick={() => setMode('manual')} icon={Users} label="Choose students" hint="Search and add by name" />
              <ModeTab active={automatic} onClick={() => setMode('automatic')} icon={Sparkles} label="Build a rule" hint="Select by mastery data" />
            </div>

            {!!academicGroups.length && (
              <label className="block text-xs font-bold text-slate-700">
                Academic cohort
                <span className="ml-1 text-[11px] font-normal text-slate-400">
                  {automatic ? '(reference only)' : '(filters students below)'}
                </span>
                <select
                  value={selectedGroupId}
                  onChange={(e) => handleGroupChange(e.target.value)}
                  className={inputClass}
                  disabled={creating}
                >
                  <option value="">All groups in your teaching scope</option>
                  {academicGroups.map((group) => (
                    <option key={group.id} value={group.id}>
                      {group.name}
                    </option>
                  ))}
                </select>
              </label>
            )}

            <label className="block text-xs font-bold text-slate-700">Group name<input value={form.name} onChange={(event) => setForm((current) => ({ ...current, name: event.target.value }))} className={inputClass} /></label>
            <label className="block text-xs font-bold text-slate-700">
              Topic {automatic && <span className="font-semibold text-slate-400">(optional — used by conditions that have none)</span>}
              <select value={form.topic_id} onChange={(event) => setForm((current) => ({ ...current, topic_id: event.target.value }))} className={inputClass}>
                <option value="">Select a topic…</option>
                {topics.map((topic) => <option key={topic.id} value={topic.id}>{topic.name || topic.title || topic.id}</option>)}
              </select>
            </label>

            {!!topicSessions.length && (
              <div className="rounded-xl border border-teal-200 bg-teal-50/40 p-3.5 space-y-2.5">
                <div className="flex items-center justify-between">
                  <span className="text-xs font-bold text-teal-950">
                    Assigned Remediation Sessions
                    {selectedSessionIds.length > 0 && ` (${selectedSessionIds.length})`}
                  </span>
                  {selectedSessionIds.length > 0 && (
                    <button
                      type="button"
                      onClick={() => setSelectedSessionIds([])}
                      className="text-[11px] font-bold text-slate-500 hover:text-rose-600 hover:underline"
                    >
                      Clear all
                    </button>
                  )}
                </div>

                <div>
                  <select
                    value=""
                    onChange={(e) => {
                      const id = e.target.value
                      if (id && !selectedSessionIds.includes(id)) {
                        setSelectedSessionIds((prev) => [...prev, id])
                      }
                    }}
                    className={inputClass}
                    disabled={creating || availableToAppend.length === 0}
                  >
                    <option value="">
                      {availableToAppend.length > 0
                        ? '+ Select a session to append…'
                        : 'All sessions in this module have been added'}
                    </option>
                    {availableToAppend.map((session) => (
                      <option key={session.id} value={session.id}>
                        {session.name}
                      </option>
                    ))}
                  </select>
                </div>

                {selectedSessionIds.length > 0 ? (
                  <div className="flex flex-wrap gap-2 pt-1">
                    {selectedSessionIds.map((id) => {
                      const session = topicSessions.find((s) => s.id === id)
                      return (
                        <span
                          key={id}
                          className="inline-flex items-center gap-1.5 rounded-lg border border-teal-300 bg-white px-2.5 py-1 text-xs font-semibold text-teal-950 shadow-sm"
                        >
                          <span>{session?.name || id}</span>
                          <button
                            type="button"
                            onClick={() =>
                              setSelectedSessionIds((prev) => prev.filter((sid) => sid !== id))
                            }
                            className="grid h-4 w-4 place-items-center rounded-full text-slate-400 hover:bg-rose-100 hover:text-rose-700 transition"
                            title="Remove session"
                          >
                            <X size={12} />
                          </button>
                        </span>
                      )
                    })}
                  </div>
                ) : (
                  <p className="text-[11px] text-slate-500">
                    No remediation sessions appended yet. Select a session above to append it.
                  </p>
                )}
              </div>
            )}

            <label className="block text-xs font-bold text-slate-700">Support plan / reason<textarea rows={2} value={form.purpose} onChange={(event) => setForm((current) => ({ ...current, purpose: event.target.value }))} className={inputClass} /></label>

            {automatic ? (
              <div className="space-y-3 border-t border-slate-100 pt-3">
                <RuleBuilder
                  operator={rule.operator}
                  conditions={rule.conditions}
                  topics={topics}
                  problems={problems}
                  disabled={creating}
                  onChange={(operator, conditions) => setRule({ operator, conditions })}
                />

                <button
                  type="button"
                  disabled={previewing || creating || Boolean(ruleProblem)}
                  onClick={runPreview}
                  className="inline-flex w-full items-center justify-center gap-2 rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-700 transition hover:border-mint-400 hover:text-mint-700 disabled:opacity-50"
                >
                  <Search size={13} />{previewing ? 'Checking…' : 'Preview matches'}
                </button>

                <MatchPreview preview={preview} stale={previewStale} />
              </div>
            ) : (
              <div className="text-xs font-bold text-slate-700">
                <div className="flex items-center justify-between">
                  <span>
                    Students <span className="font-semibold text-slate-400">({picked.length} added{picked.length < MIN_GROUP_STUDENTS ? ` — need at least ${MIN_GROUP_STUDENTS}` : ''})</span>
                  </span>
                  {selectedGroupId && (
                    <span className="text-[10px] font-semibold text-mint-600">
                      {loadingGroupStudents ? 'Loading roster…' : `${students.length} in cohort`}
                    </span>
                  )}
                </div>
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
            )}

            <button disabled={creating || !canCreate} onClick={create} className="inline-flex w-full items-center justify-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white shadow-sm transition hover:-translate-y-0.5 disabled:translate-y-0 disabled:opacity-50">{creating ? 'Creating…' : 'Create group'}</button>
            {automatic && !preview && !ruleProblem && (
              <p className="text-center text-[10px] text-slate-400">Preview first to see who this rule selects.</p>
            )}
          </div>
        </Panel>
        <Panel>
          <SectionHeader title="Your groups" subtitle="Pending groups can be edited or deleted. Once Academic approves, the roster is read-only and a rule-based group can be re-evaluated against current mastery." />
          {loading && !items.length && <ListSkeleton rows={4} />}
          {!loading && !items.length && <EmptyState icon={Layers3} title="No groups yet" description="Create one from the form on the left." />}
          {!!items.length && (
            <div className="space-y-4 p-5 sm:p-6">
              <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div className="relative flex-1 max-w-sm">
                  <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
                  <input
                    value={searchQuery}
                    onChange={(e) => setSearchQuery(e.target.value)}
                    placeholder="Search by name, topic, or purpose…"
                    className="w-full rounded-xl border border-slate-200 bg-white py-2 pl-9 pr-8 text-xs outline-none transition focus:border-mint-400 focus:ring-1 focus:ring-mint-400"
                  />
                  {searchQuery && (
                    <button
                      type="button"
                      onClick={() => setSearchQuery('')}
                      className="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600"
                      aria-label="Clear search"
                    >
                      <X size={13} />
                    </button>
                  )}
                </div>
                <div className="flex flex-wrap items-center gap-1.5">
                  {[
                    { id: 'all', label: 'All' },
                    { id: 'pending_approval', label: 'Pending' },
                    { id: 'active', label: 'Approved' },
                    { id: 'rejected', label: 'Rejected' },
                  ].map((tab) => (
                    <button
                      key={tab.id}
                      type="button"
                      onClick={() => setStatusFilter(tab.id)}
                      className={`rounded-lg px-2.5 py-1.5 text-xs font-semibold transition ${
                        statusFilter === tab.id
                          ? 'bg-ink-950 text-white shadow-xs'
                          : 'bg-slate-100 text-slate-600 hover:bg-slate-200'
                      }`}
                    >
                      {tab.label}
                    </button>
                  ))}
                </div>
              </div>

              {!filteredItems.length && (
                <div className="rounded-xl border border-dashed border-slate-200 p-8 text-center text-xs text-slate-500">
                  No groups match your search or filter.
                </div>
              )}

              {filteredItems.map((group) => {
                const memberships = Array.isArray(group.memberships) ? group.memberships : []
                const rules = Array.isArray(group.rules) ? group.rules : []
                const activeRule = rules.find((entry) => entry.is_active) || rules[0] || null
                const sentence = activeRule ? describeRule(activeRule.rule_definition, topicName) : ''
                const editable = group.status === 'pending_approval'
                const canEvaluate = Boolean(activeRule) && group.status === 'active'
                // The server builds the paper from the focus topic's sessions,
                // so a group without one has nothing to generate against.
                const canGeneratePractice = group.status === 'active' && Boolean(group.focus_topic?.id)
                const practiceCount = practiceResult[group.id]
                const runs = history[group.id]
                return (
                  <div key={group.id} className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                    <div className="flex flex-wrap items-start justify-between gap-2">
                      <div>
                        <p className="text-sm font-bold text-ink-950">{group.name}</p>
                        {group.focus_topic?.name && <p className="text-[11px] font-semibold text-slate-400">Topic: {group.focus_topic.name}</p>}
                        <p className="mt-1 text-xs leading-5 text-slate-500">{group.purpose || 'Learning-support group'}</p>
                      </div>
                      <div className="flex flex-wrap gap-1.5">
                        {activeRule && <Pill tone="violet">Rule based</Pill>}
                        <Pill tone={group.source === 'ai' ? 'violet' : 'slate'}>{group.source === 'ai' ? 'AI proposed' : 'Instructor'}</Pill>
                        <Pill tone={group.status === 'active' ? 'mint' : group.status === 'pending_approval' ? 'amber' : group.status === 'rejected' ? 'rose' : 'slate'}>{group.status === 'pending_approval' ? 'Pending approval' : group.status === 'active' ? 'Approved' : group.status || 'Draft'}</Pill>
                      </div>
                    </div>

                    {sentence && (
                      <div className="mt-3 rounded-xl border border-violet-100 bg-violet-50/70 px-3 py-2">
                        <p className="text-[10px] font-bold uppercase tracking-wide text-violet-500">
                          Membership rule{activeRule.version ? ` · v${activeRule.version}` : ''}
                        </p>
                        <p className="mt-0.5 text-[11px] font-semibold leading-5 text-violet-900">{sentence}</p>
                      </div>
                    )}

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

                    <div className="mt-3 flex flex-wrap gap-2">
                      {editable && (
                        <>
                          <button disabled={busy === group.id} onClick={() => openEdit(group)} className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 px-3 py-2 text-[11px] font-bold text-slate-700 transition hover:border-mint-400 disabled:opacity-50"><Pencil size={13} />Edit</button>
                          <button disabled={busy === group.id} onClick={() => removeGroup(group)} className="inline-flex items-center gap-1.5 rounded-xl border border-rose-200 px-3 py-2 text-[11px] font-bold text-rose-700 transition hover:bg-rose-50 disabled:opacity-50"><Trash2 size={13} />Delete</button>
                        </>
                      )}
                      {canEvaluate && (
                        <button disabled={busy === group.id} onClick={() => setConfirmEvaluate(group)} className="inline-flex items-center gap-1.5 rounded-xl border border-violet-200 px-3 py-2 text-[11px] font-bold text-violet-700 transition hover:bg-violet-50 disabled:opacity-50"><RefreshCw size={13} />{busy === group.id ? 'Re-evaluating…' : 'Re-evaluate'}</button>
                      )}
                      {canGeneratePractice && (
                        <button disabled={busy === group.id} onClick={() => runGeneratePractice(group)} className="inline-flex items-center gap-1.5 rounded-xl border border-mint-300 px-3 py-2 text-[11px] font-bold text-mint-700 transition hover:bg-mint-50 disabled:opacity-50"><Sparkles size={13} />{busy === group.id ? 'Generating…' : 'Generate practice exam'}</button>
                      )}
                      {activeRule && (
                        <button onClick={() => toggleHistory(group)} className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 px-3 py-2 text-[11px] font-bold text-slate-600 transition hover:border-slate-300">
                          <ChevronDown size={13} className={`transition ${expandedId === group.id ? 'rotate-180' : ''}`} />Run history
                        </button>
                      )}
                    </div>

                    {practiceCount !== undefined && (
                      <p className={`mt-2 text-[11px] font-semibold ${practiceCount > 0 ? 'text-mint-700' : 'text-amber-700'}`}>
                        {practiceCount > 0
                          ? `${practiceCount} practice question(s) assigned to this group.`
                          : 'The AI returned no questions. Check that the focus topic is linked to a session.'}
                      </p>
                    )}

                    {!editable && (
                      <p className="mt-2 text-[11px] font-semibold text-slate-400">
                        Roster locked — {group.status === 'active' ? 'approved by Academic' : group.status === 'rejected' ? 'rejected' : 'under review'}. {memberships.length} member(s).
                        {activeRule && group.status === 'active' && ' Re-evaluating refreshes it from current mastery.'}
                      </p>
                    )}

                    {expandedId === group.id && (
                      <div className="mt-3 rounded-xl border border-slate-200 bg-slate-50/60 p-3">
                        {runs === 'loading' && <p className="text-[11px] text-slate-400">Loading run history…</p>}
                        {Array.isArray(runs) && !runs.length && <p className="text-[11px] text-slate-400">This rule has not been evaluated yet.</p>}
                        {Array.isArray(runs) && !!runs.length && (
                          <ul className="space-y-1.5">
                            {runs.map((run) => (
                              <li key={run.id} className="flex flex-wrap items-center justify-between gap-2 text-[11px]">
                                <span className="font-semibold text-slate-700">
                                  {run.trigger || 'manual'}
                                  {run.rule_version ? <span className="text-slate-400"> · rule v{run.rule_version}</span> : null}
                                </span>
                                <span className="flex items-center gap-2">
                                  <span className="font-bold text-slate-600">{run.matched_count ?? 0} matched</span>
                                  <Pill tone={evaluationTone(run.status)}>{run.status || 'pending'}</Pill>
                                </span>
                              </li>
                            ))}
                          </ul>
                        )}
                      </div>
                    )}
                  </div>
                )
              })}

              {hasMore && (
                <div className="pt-1 text-center">
                  <button
                    type="button"
                    disabled={loadingMore}
                    onClick={() => setLimit((current) => Math.min(current + PAGE_SIZE, MAX_PAGE_SIZE))}
                    className="inline-flex items-center gap-1.5 rounded-xl border border-slate-200 px-4 py-2.5 text-[11px] font-bold text-slate-700 transition hover:border-mint-400 hover:text-mint-700 disabled:opacity-50"
                  >
                    {loadingMore
                      ? 'Loading…'
                      : `Load ${Math.min(PAGE_SIZE, MAX_PAGE_SIZE - items.length, total - items.length)} more`}
                  </button>
                  <p className="mt-1.5 text-[10px] text-slate-400">Showing {items.length} of {total}</p>
                </div>
              )}

              {/* The server will not return more than MAX_PAGE_SIZE in one page,
                  so rather than a button that quietly stops working, the list
                  says where it stopped and points at the search above it. */}
              {atServerLimit && items.length < total && (
                <p className="pt-1 text-center text-[11px] leading-5 text-slate-500">
                  Showing the first <span className="font-bold text-ink-950">{items.length}</span> of {total} groups.
                  Use the search or status filter above to find a specific one.
                </p>
              )}
            </div>
          )}
        </Panel>
      </div>

      {confirmEvaluate && (
        <Modal title={`Re-evaluate: ${confirmEvaluate.name}`} onClose={() => setConfirmEvaluate(null)}>
          <div className="space-y-3">
            <p className="text-xs leading-5 text-slate-600">
              This runs the membership rule against current data and rebuilds the rule-selected part
              of the roster: students who no longer match are dropped and newly matching ones are added.
            </p>
            <p className="text-xs leading-5 text-slate-600">
              Anyone you added by hand stays — only members the rule picked are replaced.
            </p>
            <p className="text-xs leading-5 text-slate-600">
              The group currently has <span className="font-bold text-ink-950">{(confirmEvaluate.memberships || []).length}</span> member(s),
              of which <span className="font-bold text-ink-950">{(confirmEvaluate.memberships || []).filter((m) => m.source === 'manual').length}</span> were added by hand.
            </p>
            <div className="flex gap-2">
              <button onClick={() => setConfirmEvaluate(null)} className="flex-1 rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-700 transition hover:border-slate-300">Cancel</button>
              <button disabled={busy === confirmEvaluate.id} onClick={() => runEvaluate(confirmEvaluate)} className="flex-1 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50">{busy === confirmEvaluate.id ? 'Re-evaluating…' : 'Re-evaluate now'}</button>
            </div>
          </div>
        </Modal>
      )}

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
              <p className="mt-2 text-[10px] text-slate-400">At least {MIN_GROUP_STUDENTS} students required. Members added by a rule are replaced the next time it runs.</p>
            </div>
          </div>
        </Modal>
      )}
    </div>
  )
}

export default SmartGroups
