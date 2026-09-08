import { Boxes, CheckCircle2, Database, Play, TriangleAlert } from 'lucide-react'
import { useCallback, useEffect, useMemo, useState } from 'react'
import { assembleForms, getBankReadiness, listForms, listManagedAssessments } from '../api/assessmentCore'
import { DetailSkeleton, EmptyState, PageIntro, Panel, Pill, SectionHeader, StatCard, StatGridSkeleton } from '../components/ui'
import { CAPABILITY } from '../context/permissions'
import { useUser } from '../context/UserContext'

const inputClass = 'mt-1.5 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm outline-none focus:border-mint-400'
const TYPE_LABELS = { session_quiz: 'Session Quiz', course_exam: 'Course Exam', diploma_final_exam: 'Diploma Final Exam' }

export default function FormAssembly() {
  const { can } = useUser()
  const canAssemble = can(CAPABILITY.ASSESSMENT_ASSEMBLE)
  const [assessments, setAssessments] = useState([])
  const [selectedId, setSelectedId] = useState('')
  const [forms, setForms] = useState([])
  const [readiness, setReadiness] = useState([])
  const [options, setOptions] = useState({ form_count: 2, seed: 20260824, audience_key: 'mastery-local-default', randomize_item_order: true, randomize_option_order: true })
  const [checks, setChecks] = useState(null)
  const [gap, setGap] = useState(null)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [loading, setLoading] = useState(true)

  const loadBase = useCallback(async () => {
    setLoading(true)
    try {
      const [assessmentData, bankData] = await Promise.all([listManagedAssessments(), getBankReadiness()])
      const items = assessmentData.items || []
      const graded = items.filter((item) => item.is_graded)
      const available = graded.length ? graded : items
      setAssessments(available); setReadiness(bankData.items || [])
      setSelectedId((current) => current || available[0]?.id || '')
    } catch (failure) { setError(failure.message) }
    finally { setLoading(false) }
  }, [])
  useEffect(() => { loadBase() }, [loadBase])
  useEffect(() => { if (selectedId) listForms(selectedId).then((data) => setForms(data.items || [])).catch((failure) => setError(failure.message)) }, [selectedId])
  const selected = useMemo(() => assessments.find((item) => String(item.id) === String(selectedId)), [assessments, selectedId])
  useEffect(() => { if (selected) setOptions((current) => ({ ...current, form_count: selected.form_count, randomize_item_order: selected.randomize_item_order, randomize_option_order: selected.randomize_option_order })) }, [selected])
  const set = (key) => (event) => setOptions((current) => ({ ...current, [key]: event.target.type === 'checkbox' ? event.target.checked : event.target.value }))

  const assemble = async () => {
    if (!selectedId) return
    setBusy(true); setError(''); setGap(null); setChecks(null)
    try {
      const result = await assembleForms(selectedId, { ...options, form_count: Number(options.form_count), seed: Number(options.seed) })
      setForms(result.forms || result.items || []); setChecks(result.checks)
    } catch (failure) {
      if (failure.code === 'bank_gap') setGap(failure.details || {})
      else setError(failure.message)
    } finally { setBusy(false) }
  }

  return <div className="animate-in">
    <PageIntro title="Equivalent Form Assembly" description="Build repeatable graded forms from Approved questions using a local Mastery delivery scope—without a production CRM dependency." />
    {loading ? <StatGridSkeleton count={3} className="mb-6 xl:grid-cols-3" /> : <div className="mb-6 grid gap-4 sm:grid-cols-3"><StatCard icon={Boxes} label="Generated forms" value={String(forms.length)} /><StatCard icon={Database} label="Approved bank cells" value={String(readiness.length)} tone="blue" /><StatCard icon={CheckCircle2} label="Assembly seed" value={String(options.seed)} tone="violet" /></div>}
    {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
    {gap && <div className="mb-4 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800"><div className="flex items-center gap-2 font-bold"><TriangleAlert size={16} /> Named Question Bank gap</div><p className="mt-1">Topic: {gap.topic || '—'} · Difficulty: {gap.difficulty || '—'} · Type: {gap.type || gap.reason || '—'} · Missing: {gap.missing ?? '—'}</p>{gap.requirements && <p className="mt-1">Requirements: {gap.requirements.join(', ')}</p>}</div>}
    {loading ? <DetailSkeleton /> : !assessments.length ? <Panel><EmptyState icon={Boxes} title="No graded assessments" description="Create a Session Quiz, Course Exam or Diploma Final Exam and save its blueprint first." /></Panel> : <div className="grid gap-6 xl:grid-cols-[360px_1fr]">
      <Panel><SectionHeader title="Assembly inputs" subtitle="The same inputs and seed return the same forms." /><div className="space-y-4 p-5 sm:p-6"><label className="text-xs font-bold text-slate-700">Assessment<select value={selectedId} onChange={(event) => { setSelectedId(event.target.value); setGap(null); setChecks(null) }} className={inputClass}>{assessments.map((assessment) => <option key={assessment.id} value={assessment.id}>{assessment.title} · {TYPE_LABELS[assessment.type] || assessment.type}</option>)}</select></label><div className="grid grid-cols-2 gap-3"><label className="text-xs font-bold text-slate-700">Forms<input type="number" min="1" max="10" value={options.form_count} onChange={set('form_count')} className={inputClass} /></label><label className="text-xs font-bold text-slate-700">Seed<input type="number" min="1" value={options.seed} onChange={set('seed')} className={inputClass} /></label></div><label className="text-xs font-bold text-slate-700">Local delivery scope<input value={options.audience_key} onChange={set('audience_key')} className={inputClass} /></label><div className="space-y-2 rounded-xl bg-slate-50 p-3 text-xs font-semibold text-slate-700"><label className="flex gap-2"><input type="checkbox" checked={options.randomize_item_order} onChange={set('randomize_item_order')} />Randomize item order</label><label className="flex gap-2"><input type="checkbox" checked={options.randomize_option_order} onChange={set('randomize_option_order')} />Randomize option order</label></div>{canAssemble && <button onClick={assemble} disabled={busy || !selectedId} className="flex w-full items-center justify-center gap-2 rounded-xl bg-ink-900 px-4 py-3 text-xs font-bold text-white disabled:opacity-50"><Play size={15} />{busy ? 'Assembling…' : 'Assemble forms'}</button>}</div></Panel>
      <div className="space-y-6">
        <Panel><SectionHeader title="Approved bank readiness" subtitle="Only valid Approved question cells can satisfy a graded blueprint." />{!readiness.length ? <EmptyState icon={Database} title="Approved bank is empty" description="Approve supported questions with topic, difficulty and type before assembling forms." /> : <div className="grid gap-3 p-5 sm:grid-cols-2 sm:p-6">{readiness.map((cell, index) => { const supported = cell.question_type !== 'unknown' && cell.difficulty !== 'unknown'; return <div key={`${cell.topic_id}-${cell.difficulty}-${cell.question_type}-${index}`} className={`rounded-xl border p-4 ${supported ? 'border-emerald-200 bg-emerald-50/50' : 'border-amber-200 bg-amber-50'}`}><div className="flex items-start justify-between gap-2"><p className="text-xs font-bold text-ink-950">{cell.topic_name || 'Unnamed topic'}</p><Pill tone={supported ? 'mint' : 'amber'}>{cell.approved_count} approved</Pill></div><p className="mt-2 text-[11px] text-slate-500">{cell.difficulty} · {cell.question_type}</p>{!supported && <p className="mt-2 text-[10px] font-semibold text-amber-700">Legacy metadata must be corrected before this item can be assembled.</p>}</div> })}</div>}</Panel>
        {checks && <Panel className="p-5"><p className="mb-3 text-xs font-bold uppercase tracking-wider text-slate-400">Integrity checks</p><div className="flex flex-wrap gap-2">{Object.entries(checks).map(([name, passed]) => <Pill key={name} tone={passed ? 'mint' : 'rose'}>{name.replaceAll('_', ' ')}: {passed ? 'passed' : 'failed'}</Pill>)}</div></Panel>}
        <Panel><SectionHeader title="Generated forms" subtitle="Each form records its version, item set, order and local exposure scope." />{!forms.length ? <EmptyState icon={Boxes} title="No forms generated" description="Run assembly after the Approved bank can satisfy every blueprint cell." /> : <div className="grid gap-3 p-5 sm:grid-cols-2 sm:p-6">{forms.map((form) => <div key={form.id} className="rounded-2xl border border-slate-200 p-4 shadow-sm"><div className="flex items-center justify-between"><h3 className="font-bold text-ink-950">Form {form.version ?? form.form_index}</h3><Pill tone="mint">{form.status || 'generated'}</Pill></div><p className="mt-3 text-xs text-slate-500">{form.item_count ?? form.items?.length ?? 0} items · {form.total_marks ?? '—'} marks</p><p className="mt-1 text-[10px] text-slate-400">Seed {form.seed ?? form.deterministic_seed ?? '—'} · {form.audience_key || options.audience_key}</p></div>)}</div>}</Panel>
      </div>
    </div>}
  </div>
}
