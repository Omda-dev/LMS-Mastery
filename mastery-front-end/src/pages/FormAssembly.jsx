import { Boxes, CheckCircle2, ChevronDown, ChevronRight, Database, Play, RefreshCw, TriangleAlert } from 'lucide-react'
import { useCallback, useEffect, useMemo, useState } from 'react'
import { assembleForms, getBankReadiness, getBlueprint, listForms, listManagedAssessments } from '../api/assessmentCore'
import { QuestionAnswerKey } from '../components/question-bank'
import { DetailSkeleton, EmptyState, PageIntro, Panel, Pill, SectionHeader, StatCard, StatGridSkeleton } from '../components/ui'
import { CAPABILITY } from '../context/permissions'
import { useUser } from '../context/UserContext'
import { applyOptionOrder, DIFFICULTY_LABELS, QUESTION_TYPE_LABELS } from '../domain/assessment'
import { computePoolCoverage } from '../domain/assessmentCoverage'

const inputClass = 'mt-1.5 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm outline-none focus:border-mint-400'
const ASSESSMENT_TYPE_LABELS = {
  diagnostic_placement: 'Diagnostic Placement', practice_quiz: 'Practice Quiz', session_quiz: 'Session Quiz',
  course_exam: 'Course Exam', diploma_final_exam: 'Diploma Final Exam',
}
const DIFF_ORDER = ['easy', 'medium', 'hard']
const typeLabel = (type) => QUESTION_TYPE_LABELS[type] || type || '—'
const diffLabel = (difficulty) => DIFFICULTY_LABELS[difficulty] || difficulty || '—'
const formName = (form) => `Form ${form.version || form.form_index || '?'}`

function DistributionBlock({ distribution }) {
  if (!distribution) return null
  const topics = (distribution.topics || []).filter((t) => t.count > 0)
  const difficulties = DIFF_ORDER.filter((d) => (distribution.difficulties?.[d] || 0) > 0)
  const types = Object.entries(distribution.types || {}).filter(([, count]) => count > 0)

  return (
    <div className="grid gap-3 sm:grid-cols-3">
      <div>
        <p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Topics</p>
        <ul className="mt-1 space-y-0.5 text-[11px] text-slate-600">
          {topics.length ? topics.map((t) => (
            <li key={t.topic_id || t.topic_name} className="flex justify-between gap-3">
              <span className="truncate">{t.topic_name || (t.topic_id ? `Module #${t.topic_id}` : 'Unknown')}</span>
              <span className="font-bold text-ink-950">{t.count}</span>
            </li>
          )) : <li className="text-slate-400">—</li>}
        </ul>
      </div>
      <div>
        <p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Difficulty</p>
        <ul className="mt-1 space-y-0.5 text-[11px] text-slate-600">
          {difficulties.length ? difficulties.map((d) => (
            <li key={d} className="flex justify-between gap-3"><span>{diffLabel(d)}</span><span className="font-bold text-ink-950">{distribution.difficulties[d]}</span></li>
          )) : <li className="text-slate-400">—</li>}
        </ul>
      </div>
      <div>
        <p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Question types</p>
        <ul className="mt-1 space-y-0.5 text-[11px] text-slate-600">
          {types.length ? types.map(([type, count]) => (
            <li key={type} className="flex justify-between gap-3"><span>{typeLabel(type)}</span><span className="font-bold text-ink-950">{count}</span></li>
          )) : <li className="text-slate-400">—</li>}
        </ul>
      </div>
    </div>
  )
}

function FormQuestion({ item }) {
  const options = applyOptionOrder(item.options, item.option_order)
  const showDeliveredOrder = Array.isArray(item.option_order) && item.option_order.length > 0 && options.length > 0
  const nonApproved = item.snapshot_status && item.snapshot_status !== 'approved'

  return (
    <div className="rounded-xl border border-slate-200 bg-white p-3">
      <div className="flex flex-wrap items-start justify-between gap-2">
        <p className="text-sm font-semibold leading-5 text-ink-950">
          <span className="mr-2 text-xs font-bold text-slate-400">{item.position}.</span>
          {item.content || '(no content frozen)'}
        </p>
        <span className="shrink-0 text-[11px] font-bold text-slate-500">{item.points} {item.points === 1 ? 'mark' : 'marks'}</span>
      </div>
      <div className="mt-2 flex flex-wrap gap-1.5 text-[10px]">
        <Pill tone="slate">{typeLabel(item.type)}</Pill>
        <Pill tone="slate">{diffLabel(item.difficulty)}</Pill>
        {item.topic_name && <Pill tone="slate">{item.topic_name}</Pill>}
        {item.source && <Pill tone={item.source === 'ai' ? 'violet' : 'slate'}>{item.source}</Pill>}
        {nonApproved && <Pill tone="rose">snapshot: {item.snapshot_status}</Pill>}
      </div>

      {showDeliveredOrder && (
        <div className="mt-2">
          <p className="text-[10px] font-bold uppercase tracking-wider text-slate-400">Options as delivered</p>
          <ol className="mt-1 list-decimal space-y-0.5 pl-5 text-xs text-slate-600">
            {options.map((option, index) => <li key={`${index}-${String(option)}`}>{String(option)}</li>)}
          </ol>
        </div>
      )}

      {'answer' in item && (
        <div className="mt-3 border-t border-slate-100 pt-3">
          <QuestionAnswerKey type={item.type} answer={item.answer} explanation={item.explanation} />
          {item.type === 'code' && (
            <p className="mt-1 text-[10px] text-slate-400">Code reference/rubric is not captured in the form snapshot.</p>
          )}
        </div>
      )}
    </div>
  )
}

function FormCard({ form, expanded, onToggle }) {
  const nonApprovedCount = (form.items || []).filter((i) => i.snapshot_status && i.snapshot_status !== 'approved').length

  return (
    <div className="rounded-2xl border border-slate-200 bg-white shadow-sm">
      <button type="button" onClick={onToggle} className="flex w-full items-start justify-between gap-3 p-4 text-left">
        <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-2">
            <h3 className="text-sm font-bold text-ink-950">{formName(form)}</h3>
            <Pill tone="mint">{form.status || 'ready'}</Pill>
            {nonApprovedCount > 0 && <Pill tone="rose">{nonApprovedCount} not approved</Pill>}
          </div>
          <p className="mt-1 text-[11px] text-slate-500">
            {/* UX-2C correction: Seed is backend-owned (Phase S-1) and must not
                be surfaced anywhere in normal Academic UX, including here. */}
            {form.item_count ?? form.items?.length ?? 0} questions · {form.total_marks ?? '—'} marks · {form.audience_key || '—'}
          </p>
        </div>
        {expanded ? <ChevronDown size={18} className="mt-0.5 shrink-0 text-slate-400" /> : <ChevronRight size={18} className="mt-0.5 shrink-0 text-slate-400" />}
      </button>

      <div className="border-t border-slate-100 p-4">
        <DistributionBlock distribution={form.distribution} />
      </div>

      {expanded && (
        <div className="space-y-2 border-t border-slate-100 bg-slate-50/40 p-4">
          {(form.items || []).length
            ? (form.items || []).map((item) => <FormQuestion key={item.id || item.position} item={item} />)
            : <p className="text-xs text-slate-400">No question items on this form.</p>}
        </div>
      )}
    </div>
  )
}

function ComparisonTable({ forms }) {
  const rows = useMemo(() => {
    const topicIds = new Map()
    const types = new Set()
    for (const form of forms) {
      for (const t of form.distribution?.topics || []) {
        if (t.count > 0) topicIds.set(String(t.topic_id ?? t.topic_name), t.topic_name || `Module #${t.topic_id}`)
      }
      for (const [type, count] of Object.entries(form.distribution?.types || {})) {
        if (count > 0) types.add(type)
      }
    }
    return {
      topics: [...topicIds.entries()],
      types: [...types],
      difficulties: DIFF_ORDER.filter((d) => forms.some((f) => (f.distribution?.difficulties?.[d] || 0) > 0)),
    }
  }, [forms])

  const cell = (form, getter) => <td key={form.id} className="px-3 py-1.5 text-right tabular-nums">{getter(form)}</td>

  return (
    <div className="overflow-x-auto">
      <table className="w-full min-w-[420px] text-left text-[11px]">
        <thead className="text-slate-400">
          <tr>
            <th className="px-3 py-1.5">Metric</th>
            {forms.map((f) => <th key={f.id} className="px-3 py-1.5 text-right">{formName(f)}</th>)}
          </tr>
        </thead>
        <tbody className="text-slate-600">
          <tr className="border-t border-slate-100"><td className="px-3 py-1.5 font-semibold text-ink-950">Total questions</td>{forms.map((f) => cell(f, (x) => x.item_count ?? x.items?.length ?? 0))}</tr>
          <tr className="border-t border-slate-100"><td className="px-3 py-1.5 font-semibold text-ink-950">Total marks</td>{forms.map((f) => cell(f, (x) => x.total_marks ?? '—'))}</tr>
          {rows.topics.map(([id, name]) => (
            <tr key={`t-${id}`} className="border-t border-slate-100">
              <td className="px-3 py-1.5">{name}</td>
              {forms.map((f) => cell(f, (x) => (x.distribution?.topics || []).find((t) => String(t.topic_id ?? t.topic_name) === id)?.count ?? 0))}
            </tr>
          ))}
          {rows.difficulties.map((d) => (
            <tr key={`d-${d}`} className="border-t border-slate-100">
              <td className="px-3 py-1.5">{diffLabel(d)}</td>
              {forms.map((f) => cell(f, (x) => x.distribution?.difficulties?.[d] ?? 0))}
            </tr>
          ))}
          {rows.types.map((type) => (
            <tr key={`q-${type}`} className="border-t border-slate-100">
              <td className="px-3 py-1.5">{typeLabel(type)}</td>
              {forms.map((f) => cell(f, (x) => x.distribution?.types?.[type] ?? 0))}
            </tr>
          ))}
        </tbody>
      </table>
      <p className="mt-2 text-[10px] text-slate-400">Forms may legitimately share questions when the approved pool is small — that is not an error.</p>
    </div>
  )
}

export default function FormAssembly({ onNavigate, pageParams }) {
  const { can } = useUser()
  const canAssemble = can(CAPABILITY.ASSESSMENT_ASSEMBLE)
  const [assessments, setAssessments] = useState([])
  const [selectedId, setSelectedId] = useState(pageParams?.assessmentId || pageParams?.assessment_id || '')
  const [forms, setForms] = useState([])
  const [blueprint, setBlueprint] = useState(null)
  const [readiness, setReadiness] = useState([])
  const [expanded, setExpanded] = useState(() => new Set())
  // Phase S-1: seed is backend-owned — the Academic never enters or sees it
  // as a control. The backend resolves/persists it internally; the assembled
  // forms still surface it read-only (FormCard) as technical/audit metadata.
  const [options, setOptions] = useState({ form_count: 2, audience_key: 'mastery-local-default', randomize_item_order: true, randomize_option_order: true })
  const [checks, setChecks] = useState(null)
  const [gap, setGap] = useState(null)
  const [lockError, setLockError] = useState('')
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')
  const [busy, setBusy] = useState(false)
  const [loading, setLoading] = useState(true)

  const loadBase = useCallback(async () => {
    setLoading(true)
    try {
      const [assessmentData, bankData] = await Promise.all([listManagedAssessments(), getBankReadiness().catch(() => ({ items: [] }))])
      const items = assessmentData.items || []
      const graded = items.filter((item) => item.is_graded)
      const available = graded.length ? graded : items
      setAssessments(available)
      setReadiness(Array.isArray(bankData?.items) ? bankData.items : [])
      setSelectedId((current) => (current && available.some((a) => String(a.id) === String(current))) ? current : available[0]?.id || '')
    } catch (failure) { setError(failure.message) }
    finally { setLoading(false) }
  }, [])
  useEffect(() => { loadBase() }, [loadBase])

  const loadForms = useCallback(async (id) => {
    if (!id) { setForms([]); return }
    try {
      const data = await listForms(id)
      setForms(data.items || [])
    } catch (failure) { setError(failure.message) }
  }, [])

  const refreshReadiness = useCallback(async () => {
    try {
      const data = await getBankReadiness()
      setReadiness(Array.isArray(data?.items) ? data.items : [])
    } catch { /* keep stale */ }
  }, [])

  useEffect(() => {
    if (!selectedId) { setForms([]); setBlueprint(null); return }
    setGap(null); setChecks(null); setLockError(''); setMessage('')
    loadForms(selectedId)
    getBlueprint(selectedId).then((data) => setBlueprint(data && Array.isArray(data.rows) && data.rows.length ? data : null)).catch(() => setBlueprint(null))
  }, [selectedId, loadForms])

  useEffect(() => {
    const onFocus = () => refreshReadiness()
    window.addEventListener('focus', onFocus)
    return () => window.removeEventListener('focus', onFocus)
  }, [refreshReadiness])

  const selected = useMemo(() => assessments.find((item) => String(item.id) === String(selectedId)), [assessments, selectedId])

  useEffect(() => {
    if (selected) setOptions((current) => ({ ...current, form_count: selected.form_count ?? current.form_count, randomize_item_order: selected.randomize_item_order, randomize_option_order: selected.randomize_option_order }))
  }, [selected])

  const resolveTopicName = useCallback((topicId) => (blueprint?.rows || []).find((r) => String(r.topic_id) === String(topicId))?.topic_name, [blueprint])
  const coverage = useMemo(() => computePoolCoverage(blueprint, readiness, { resolveTopicName }), [blueprint, readiness, resolveTopicName])

  const set = (key) => (event) => setOptions((current) => ({ ...current, [key]: event.target.type === 'checkbox' ? event.target.checked : event.target.value }))
  const toggleForm = (id) => setExpanded((current) => {
    const next = new Set(current)
    if (next.has(id)) next.delete(id); else next.add(id)
    return next
  })

  const assemble = async () => {
    if (!selectedId) return
    setBusy(true); setError(''); setGap(null); setChecks(null); setLockError(''); setMessage('')
    try {
      const result = await assembleForms(selectedId, { ...options, form_count: Number(options.form_count) })
      setForms(result.forms || result.items || [])
      setChecks(result.checks || null)
      if (result.created === 0 && result.repeatable) {
        setMessage('Same inputs — the existing deterministic form set was reused. No new forms were generated.')
      } else if (result.created > 0) {
        setMessage(`${result.created} equivalent form${result.created === 1 ? '' : 's'} assembled from the approved Question Bank.`)
      }
      refreshReadiness()
    } catch (failure) {
      if (failure.code === 'bank_gap') {
        const details = failure.details || {}
        if (details.reason === 'forms_in_use') {
          setLockError(details.message || 'These forms already have student attempts and cannot be regenerated.')
        } else {
          setGap(details)
        }
      } else {
        setError(failure.message)
      }
    } finally { setBusy(false) }
  }

  const deliverableForms = forms.filter((f) => (f.item_count ?? f.items?.length ?? 0) > 0).length

  return (
    <div className="animate-in">
      <PageIntro
        title="Form Assembly"
        description="Assemble and preview the equivalent graded forms a student will actually receive — built deterministically from the Approved Question Bank."
      />

      {loading ? <StatGridSkeleton count={3} className="mb-6 xl:grid-cols-3" /> : (
        <div className="mb-6 grid gap-4 sm:grid-cols-3">
          <StatCard icon={Boxes} label="Forms assembled" value={String(deliverableForms)} />
          <StatCard icon={Database} label="Requested forms" value={String(selected?.form_count ?? '—')} tone="blue" />
          <StatCard icon={CheckCircle2} label="Blueprint marks" value={String(blueprint?.total_marks ?? '—')} tone="violet" />
        </div>
      )}

      {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
      {message && <p className="mb-4 rounded-xl bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-700">{message}</p>}

      {lockError && (
        <div className="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
          <div className="flex items-center gap-2 font-bold"><TriangleAlert size={16} /> Forms are locked</div>
          <p className="mt-1">{lockError}</p>
        </div>
      )}
      {gap && (
        <div className="mb-4 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
          <div className="flex items-center gap-2 font-bold"><TriangleAlert size={16} /> Approved Question Bank gap</div>
          {gap.reason === 'incomplete_blueprint'
            ? <p className="mt-1">The blueprint is incomplete: {(gap.requirements || []).join(', ') || 'unknown'}. Fix it in Assessment Builder.</p>
            : <p className="mt-1">Need {gap.missing ?? '?'} more approved <strong>{typeLabel(gap.type) !== '—' ? typeLabel(gap.type) : (gap.type || 'any type')}</strong> question(s) for <strong>{gap.topic || 'a topic'}</strong>{gap.difficulty && gap.difficulty !== 'any' ? ` · ${diffLabel(gap.difficulty)}` : ''}. Approve or generate more, then assemble again.</p>}
        </div>
      )}

      {loading ? <DetailSkeleton /> : !assessments.length ? (
        <Panel><EmptyState icon={Boxes} title="No graded assessments" description="Create a Session Quiz, Course Exam or Diploma Final Exam and save its blueprint in Assessment Builder first." /></Panel>
      ) : (
        <div className="grid gap-6 xl:grid-cols-[360px_1fr]">
          <Panel>
            <SectionHeader title="Assembly inputs" subtitle="The same assessment and inputs always return the same forms." />
            <div className="space-y-4 p-5 sm:p-6">
              <label className="text-xs font-bold text-slate-700">Assessment
                <select value={selectedId} onChange={(event) => setSelectedId(event.target.value)} className={inputClass}>
                  {assessments.map((assessment) => (
                    <option key={assessment.id} value={assessment.id}>{assessment.title} · {ASSESSMENT_TYPE_LABELS[assessment.type] || assessment.type}</option>
                  ))}
                </select>
              </label>

              {selected && (
                <div className="rounded-xl bg-slate-50 p-3 text-[11px] text-slate-600">
                  <p><strong>Type:</strong> {ASSESSMENT_TYPE_LABELS[selected.type] || selected.type}</p>
                  <p><strong>Requested forms:</strong> {selected.form_count} · <strong>ready:</strong> {deliverableForms}</p>
                  <p><strong>Randomize items:</strong> {selected.randomize_item_order ? 'yes' : 'no'} · <strong>options:</strong> {selected.randomize_option_order ? 'yes' : 'no'}</p>
                  {blueprint?.total_marks ? <p><strong>Blueprint marks:</strong> {blueprint.total_marks}</p> : <p className="text-amber-700">No saved blueprint — set one in Assessment Builder.</p>}
                </div>
              )}

              <label className="text-xs font-bold text-slate-700">Forms<input type="number" min="1" max="10" value={options.form_count} onChange={set('form_count')} className={inputClass} /></label>
              <label className="text-xs font-bold text-slate-700">Local delivery scope<input value={options.audience_key} onChange={set('audience_key')} className={inputClass} /></label>
              <div className="space-y-2 rounded-xl bg-slate-50 p-3 text-xs font-semibold text-slate-700">
                <label className="flex gap-2"><input type="checkbox" checked={options.randomize_item_order} onChange={set('randomize_item_order')} />Randomize item order</label>
                <label className="flex gap-2"><input type="checkbox" checked={options.randomize_option_order} onChange={set('randomize_option_order')} />Randomize option order</label>
              </div>

              {canAssemble
                ? <button onClick={assemble} disabled={busy || !selectedId} className="flex w-full items-center justify-center gap-2 rounded-xl bg-ink-900 px-4 py-3 text-xs font-bold text-white disabled:opacity-50"><Play size={15} />{busy ? 'Assembling…' : 'Assemble forms'}</button>
                : <p className="rounded-xl bg-amber-50 px-3 py-2 text-[11px] font-semibold text-amber-700">Only an Academic Administrator can assemble forms.</p>}

              {onNavigate && (
                <button type="button" onClick={() => onNavigate('assessment-builder', { assessmentId: selectedId })} className="flex w-full items-center justify-center gap-2 rounded-xl border border-slate-200 px-4 py-2.5 text-[11px] font-bold text-slate-600 hover:border-slate-300"><RefreshCw size={13} /> Open in Assessment Builder</button>
              )}
            </div>
          </Panel>

          <div className="space-y-6">
            <Panel>
              <SectionHeader title="Approved pool coverage" subtitle="Checked for this assessment's saved blueprint only." />
              <div className="space-y-3 p-5 sm:p-6">
                {!blueprint ? (
                  <EmptyState icon={Database} title="No saved blueprint" description="Save a complete blueprint for this assessment in Assessment Builder to check approved pool coverage." />
                ) : !coverage ? (
                  <p className="text-[11px] font-semibold text-slate-400">Blueprint has no rows yet.</p>
                ) : (
                  <>
                    <div className="flex flex-wrap items-center gap-2 text-[11px]">
                      <span className="rounded-lg border border-slate-200 px-2 py-1 font-bold text-slate-600">Requested: {coverage.totalRequested}</span>
                      <span className={`rounded-lg border px-2 py-1 font-bold ${coverage.covered ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-amber-200 bg-amber-50 text-amber-700'}`}>
                        {coverage.covered ? 'Approved pool covers every blueprint requirement' : `${coverage.gapCount} coverage gap${coverage.gapCount === 1 ? '' : 's'}`}
                      </span>
                    </div>

                    {coverage.topicDifficultyGaps.length > 0 && (
                      <div className="overflow-x-auto">
                        <p className="mb-1 text-[10px] font-bold uppercase tracking-wider text-slate-400">Shortage by topic &amp; difficulty</p>
                        <table className="w-full min-w-[420px] text-left text-[11px]">
                          <thead className="text-slate-400"><tr><th className="pb-1 pr-3">Topic</th><th className="pb-1 pr-3">Difficulty</th><th className="pb-1 pr-3 text-right">Requested</th><th className="pb-1 pr-3 text-right">Approved</th><th className="pb-1 text-right">Missing</th></tr></thead>
                          <tbody>{coverage.topicDifficultyGaps.map((r) => (
                            <tr key={`${r.topicId}-${r.difficulty}`} className="border-t border-slate-100">
                              <td className="py-1 pr-3 font-semibold text-ink-950">{r.topicName}</td>
                              <td className="py-1 pr-3 text-slate-600">{diffLabel(r.difficulty)}</td>
                              <td className="py-1 pr-3 text-right text-slate-600">{r.requested}</td>
                              <td className="py-1 pr-3 text-right text-slate-600">{r.available}</td>
                              <td className="py-1 text-right font-bold text-rose-600">{r.missing}</td>
                            </tr>
                          ))}</tbody>
                        </table>
                      </div>
                    )}

                    {coverage.typeGaps.length > 0 && (
                      <div className="overflow-x-auto">
                        <p className="mb-1 text-[10px] font-bold uppercase tracking-wider text-slate-400">Shortage by question type</p>
                        <table className="w-full min-w-[360px] text-left text-[11px]">
                          <thead className="text-slate-400"><tr><th className="pb-1 pr-3">Question type</th><th className="pb-1 pr-3 text-right">Requested</th><th className="pb-1 pr-3 text-right">Approved</th><th className="pb-1 text-right">Missing</th></tr></thead>
                          <tbody>{coverage.typeGaps.map((r) => (
                            <tr key={r.questionType} className="border-t border-slate-100">
                              <td className="py-1 pr-3 font-semibold text-ink-950">{typeLabel(r.questionType)}</td>
                              <td className="py-1 pr-3 text-right text-slate-600">{r.requested}</td>
                              <td className="py-1 pr-3 text-right text-slate-600">{r.available}</td>
                              <td className="py-1 text-right font-bold text-rose-600">{r.missing}</td>
                            </tr>
                          ))}</tbody>
                        </table>
                      </div>
                    )}

                    <p className="text-[10px] leading-4 text-slate-400">
                      Coverage checks approved questions per topic/difficulty and per question type — the assembler's own preflight. Final assembly also needs a question combination matching the exact total marks and slot/quota interaction; the assembler is authoritative.
                    </p>
                  </>
                )}
              </div>
            </Panel>

            {checks && (
              <Panel className="p-5">
                <p className="mb-3 text-xs font-bold uppercase tracking-wider text-slate-400">Integrity checks</p>
                <div className="flex flex-wrap gap-2">
                  {Object.entries(checks).map(([name, passed]) => (
                    <Pill key={name} tone={passed ? 'mint' : 'rose'}>{name.replaceAll('_', ' ')}: {passed ? 'passed' : 'failed'}</Pill>
                  ))}
                </div>
                <p className="mt-2 text-[10px] text-slate-400">approved_only guarantees no draft / in-review / rejected question is on any assembled form.</p>
              </Panel>
            )}

            {forms.length > 1 && (
              <Panel className="p-5">
                <p className="mb-3 text-xs font-bold uppercase tracking-wider text-slate-400">Form comparison</p>
                <ComparisonTable forms={forms} />
              </Panel>
            )}

            <Panel>
              <SectionHeader title="Generated forms" subtitle="Expand a form to preview the exact frozen questions, options and answer keys a student will receive." />
              {!forms.length
                ? <EmptyState icon={Boxes} title="No forms assembled yet" description="Run assembly once the approved pool can satisfy the blueprint." />
                : <div className="space-y-3 p-5 sm:p-6">
                    {forms.map((form) => (
                      <FormCard key={form.id} form={form} expanded={expanded.has(form.id)} onToggle={() => toggleForm(form.id)} />
                    ))}
                  </div>}
            </Panel>
          </div>
        </div>
      )}
    </div>
  )
}
