import { ArrowRight, BookOpenCheck, CalendarDays, FileText, Layers3, Sparkles } from 'lucide-react'
import { useCallback, useState } from 'react'
import { listMySmartGroups, listSmartGroupPracticeExams } from '../api/smartGroups'
import PracticeExamPanel from '../components/smart-groups/PracticeExamPanel'
import { EmptyState, PageIntro, Panel, SectionHeader, StatCard } from '../components/ui'
import { useRemoteList } from '../hooks/useRemoteList'

export default function MySmartGroups({ onNavigate }) {
  const load = useCallback((options) => listMySmartGroups(options), [])
  const { items, loading, error, reload } = useRemoteList(load)
  const [selectedId, setSelectedId] = useState(null)
  const selected = items.find((item) => item.id === selectedId) || null

  // Papers the AI proposed for this student's groups. Loaded for all groups at
  // once and filtered per group below: there are only ever a handful, and a
  // request per group card would be worse.
  const loadExams = useCallback((options) => listSmartGroupPracticeExams(options), [])
  const { items: exams } = useRemoteList(loadExams)
  const [openExamId, setOpenExamId] = useState(null)
  const examsForSelected = exams.filter((exam) => exam.group?.id === selected?.group?.id)

  // The practice player filters by topic id. `topic` on this response is the
  // topic's name, which would filter to nothing, so only focus_topic_id will do.
  const practiceTopicId = selected?.group?.focus_topic_id || null

  return <div className="animate-in">
    <PageIntro eyebrow="Your learning support" title="My Smart Groups" description="These approved support groups help you strengthen specific topics through focused practice and revision." />
    {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
    <div className="mb-6 grid gap-4 sm:grid-cols-2">
      <StatCard icon={Layers3} label="Active support groups" value={loading ? '…' : String(items.length)} hint="Approved by Academic Admin" />
      <StatCard icon={BookOpenCheck} label="Focused learning" value={loading ? '…' : String(new Set(items.map((item) => item.group?.topic).filter(Boolean)).size)} hint="Topics to strengthen" tone="violet" />
    </div>
    <Panel>
      <SectionHeader title="Your active groups" subtitle="You are shown only your own learning support, never other students’ information." action={<button onClick={reload} className="text-xs font-bold text-teal-700">Refresh</button>} />
      {!loading && !items.length ? <EmptyState icon={Sparkles} title="No Smart Groups yet" description="When approved targeted support is assigned to you, it will appear here." /> : (
        <div className="grid gap-4 p-5 sm:grid-cols-2 sm:p-6">
          {items.map((item) => <button type="button" key={item.id} onClick={() => setSelectedId(item.id)} className="rounded-2xl border border-slate-200 bg-gradient-to-br from-white to-teal-50 p-5 text-left transition hover:-translate-y-0.5 hover:border-teal-300 hover:shadow-sm"><div className="flex items-start gap-3"><div className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-teal-100 text-teal-700"><Sparkles size={19} /></div><div><h3 className="font-bold text-ink-950">{item.group?.name}</h3><p className="mt-1 text-xs font-semibold text-teal-700">Focus: {item.group?.topic || 'Personalised learning support'}</p></div></div><p className="mt-4 text-sm leading-6 text-slate-600">{item.group?.purpose || 'Practice these concepts at your pace to build confidence.'}</p><span className="mt-4 inline-flex items-center gap-1 text-xs font-bold text-teal-700">Open group <ArrowRight size={14} /></span></button>)}
        </div>
      )}
    </Panel>
    {selected && <Panel className="mt-6">
      <SectionHeader title={selected.group?.name || 'Smart Group details'} subtitle="Your personal learning-support information" />
      <div className="grid gap-5 p-5 sm:grid-cols-2 sm:p-6">
        <div className="rounded-2xl bg-teal-50 p-5"><p className="text-xs font-bold uppercase tracking-wide text-teal-700">Focus topic</p><p className="mt-2 text-lg font-bold text-ink-950">{selected.group?.topic || 'Personalised learning support'}</p><p className="mt-4 text-sm leading-6 text-slate-600">{selected.group?.purpose || 'This group gives you focused support to build confidence at your own pace.'}</p></div>
        <div className="rounded-2xl border border-slate-200 p-5"><p className="text-xs font-bold uppercase tracking-wide text-slate-500">Your membership</p><p className="mt-2 inline-flex items-center gap-2 text-sm font-bold text-ink-950"><CalendarDays size={16} className="text-teal-700" /> Added {selected.joined_at ? new Date(selected.joined_at).toLocaleDateString() : 'recently'}</p><p className="mt-4 text-sm leading-6 text-slate-600">{practiceTopicId ? 'Practise this group’s topic whenever you like. Nothing here is graded.' : 'Dedicated practice materials will appear here when they are assigned to this group.'}</p>
          {practiceTopicId && (
            <button
              type="button"
              onClick={() => onNavigate?.('practice', { topic_id: practiceTopicId })}
              className="mt-4 inline-flex items-center gap-2 rounded-xl bg-teal-700 px-4 py-2.5 text-xs font-bold text-white transition hover:bg-teal-800"
            >
              <BookOpenCheck size={14} />Start targeted practice
            </button>
          )}
          <button onClick={() => setSelectedId(null)} className="mt-4 block text-xs font-bold text-teal-700">Close details</button></div>
      </div>

      {examsForSelected.length > 0 && (
        <div className="border-t border-slate-100 px-5 pb-5 pt-4 sm:px-6">
          <p className="text-xs font-bold uppercase tracking-wide text-slate-500">Practice exams for this group</p>
          <div className="mt-3 grid gap-3 sm:grid-cols-2">
            {examsForSelected.map((exam) => (
              <button
                key={exam.id}
                type="button"
                onClick={() => setOpenExamId(openExamId === exam.id ? null : exam.id)}
                className={`rounded-2xl border p-4 text-left transition ${
                  openExamId === exam.id
                    ? 'border-teal-400 bg-teal-50'
                    : 'border-slate-200 hover:border-teal-300 hover:bg-slate-50'}`}
              >
                <span className="flex items-center gap-2 text-sm font-bold text-ink-950">
                  <FileText size={15} className="text-teal-700" />
                  {exam.aim || 'Targeted practice'}
                </span>
                <span className="mt-2 block text-xs font-semibold text-slate-500">
                  {exam.questions_count} question{exam.questions_count === 1 ? '' : 's'} · not graded
                </span>
              </button>
            ))}
          </div>
        </div>
      )}
    </Panel>}

    {openExamId && <Panel className="mt-6">
      <SectionHeader title="Practice exam" subtitle="Answer at your own pace. Nothing here counts towards a grade." />
      <PracticeExamPanel examId={openExamId} onClose={() => setOpenExamId(null)} />
    </Panel>}
  </div>
}
