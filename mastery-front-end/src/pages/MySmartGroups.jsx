import {
  ArrowRight,
  BookOpenCheck,
  CalendarDays,
  CheckCircle2,
  Circle,
  Download,
  FileText,
  Layers3,
  Lock,
  Sparkles,
} from 'lucide-react'
import { useCallback, useState } from 'react'
import { listMySmartGroups, toggleSmartGroupSessionComplete } from '../api/smartGroups'
import { EmptyState, PageIntro, Panel, SectionHeader, StatCard } from '../components/ui'
import { useRemoteList } from '../hooks/useRemoteList'

export default function MySmartGroups({ onNavigate }) {
  const load = useCallback((options) => listMySmartGroups(options), [])
  const { items, loading, error, reload } = useRemoteList(load)
  const [selectedId, setSelectedId] = useState(null)
  const [completedSessions, setCompletedSessions] = useState({})
  const [togglingSessionId, setTogglingSessionId] = useState(null)

  const selected = items.find((item) => item.id === selectedId) || null

  // The group's practice paper, sat in the exam player like any other
  // assessment. Its form holds exactly this group's questions, so nothing else
  // can reach it and nothing it contains leaks into another set.
  const practiceAssessmentId = selected?.group?.practice_assessment_id || null

  const assignedSessions = selected?.group?.assigned_sessions || []

  const isSessionDone = (sess) => {
    if (completedSessions[sess.id] !== undefined) {
      return completedSessions[sess.id]
    }
    return Boolean(sess.completed)
  }

  const completedCount = assignedSessions.filter((s) => isSessionDone(s)).length
  const allSessionsCompleted =
    assignedSessions.length === 0 || completedCount === assignedSessions.length

  const handleToggleSession = async (sessionId) => {
    if (!selected?.group?.id || togglingSessionId) return
    const currentStatus = isSessionDone(assignedSessions.find((s) => s.id === sessionId))
    const nextStatus = !currentStatus

    // Optimistic update
    setCompletedSessions((prev) => ({ ...prev, [sessionId]: nextStatus }))
    setTogglingSessionId(sessionId)

    try {
      const res = await toggleSmartGroupSessionComplete(selected.group.id, sessionId)
      if (res && typeof res.completed === 'boolean') {
        setCompletedSessions((prev) => ({ ...prev, [sessionId]: res.completed }))
      }
    } catch {
      // Rollback on failure
      setCompletedSessions((prev) => ({ ...prev, [sessionId]: currentStatus }))
    } finally {
      setTogglingSessionId(null)
    }
  }

  return (
    <div className="animate-in">
      <PageIntro
        eyebrow="Your learning support"
        title="My Smart Groups"
        description="These approved support groups help you strengthen specific topics through focused practice and revision."
      />
      {error && (
        <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">
          {error}
        </p>
      )}
      <div className="mb-6 grid gap-4 sm:grid-cols-2">
        <StatCard
          icon={Layers3}
          label="Active support groups"
          value={loading ? '…' : String(items.length)}
          hint="Approved by Academic Admin"
        />
        <StatCard
          icon={BookOpenCheck}
          label="Focused learning"
          value={
            loading
              ? '…'
              : String(new Set(items.map((item) => item.group?.topic).filter(Boolean)).size)
          }
          hint="Topics to strengthen"
          tone="violet"
        />
      </div>
      <Panel>
        <SectionHeader
          title="Your active groups"
          subtitle="You are shown only your own learning support, never other students’ information."
          action={
            <button onClick={reload} className="text-xs font-bold text-teal-700">
              Refresh
            </button>
          }
        />
        {!loading && !items.length ? (
          <EmptyState
            icon={Sparkles}
            title="No Smart Groups yet"
            description="When approved targeted support is assigned to you, it will appear here."
          />
        ) : (
          <div className="grid gap-4 p-5 sm:grid-cols-2 sm:p-6">
            {items.map((item) => (
              <button
                type="button"
                key={item.id}
                onClick={() => setSelectedId(item.id)}
                className="rounded-2xl border border-slate-200 bg-gradient-to-br from-white to-teal-50 p-5 text-left transition hover:-translate-y-0.5 hover:border-teal-300 hover:shadow-sm"
              >
                <div className="flex items-start gap-3">
                  <div className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-teal-100 text-teal-700">
                    <Sparkles size={19} />
                  </div>
                  <div>
                    <h3 className="font-bold text-ink-950">{item.group?.name}</h3>
                    <p className="mt-1 text-xs font-semibold text-teal-700">
                      Focus: {item.group?.topic || 'Personalised learning support'}
                    </p>
                  </div>
                </div>
                <p className="mt-4 text-sm leading-6 text-slate-600">
                  {item.group?.purpose || 'Practice these concepts at your pace to build confidence.'}
                </p>
                <span className="mt-4 inline-flex items-center gap-1 text-xs font-bold text-teal-700">
                  Open group <ArrowRight size={14} />
                </span>
              </button>
            ))}
          </div>
        )}
      </Panel>
      {selected && (
        <Panel className="mt-6">
          <SectionHeader
            title={selected.group?.name || 'Smart Group details'}
            subtitle="Your personal learning-support information"
          />
          <div className="grid gap-5 p-5 sm:grid-cols-2 sm:p-6">
            <div className="rounded-2xl bg-teal-50 p-5">
              <p className="text-xs font-bold uppercase tracking-wide text-teal-700">Focus topic</p>
              <p className="mt-2 text-lg font-bold text-ink-950">
                {selected.group?.topic || 'Personalised learning support'}
              </p>
              <p className="mt-4 text-sm leading-6 text-slate-600">
                {selected.group?.purpose ||
                  'This group gives you focused support to build confidence at your own pace.'}
              </p>
            </div>
            <div className="rounded-2xl border border-slate-200 p-5">
              <p className="text-xs font-bold uppercase tracking-wide text-slate-500">
                Your membership
              </p>
              <p className="mt-2 inline-flex items-center gap-2 text-sm font-bold text-ink-950">
                <CalendarDays size={16} className="text-teal-700" /> Added{' '}
                {selected.joined_at ? new Date(selected.joined_at).toLocaleDateString() : 'recently'}
              </p>
              <p className="mt-4 text-sm leading-6 text-slate-600">
                {practiceAssessmentId
                  ? 'Complete the assigned remediation materials below to unlock targeted practice.'
                  : 'Dedicated practice materials will appear here when they are assigned to this group.'}
              </p>

              {practiceAssessmentId && (
                <div className="mt-4 space-y-2">
                  {allSessionsCompleted ? (
                    <>
                      <button
                        type="button"
                        onClick={() =>
                          onNavigate?.('assessments', { assessment_id: practiceAssessmentId })
                        }
                        className="inline-flex items-center gap-2 rounded-xl bg-teal-700 px-4 py-2.5 text-xs font-bold text-white shadow-sm transition hover:bg-teal-800"
                      >
                        <BookOpenCheck size={14} />
                        Start targeted practice
                      </button>
                      <p className="text-[11px] font-medium text-slate-500">
                        Opens as an exam. You get one attempt, and it appears in your
                        Assessments and Results afterwards.
                      </p>
                    </>
                  ) : (
                    <div className="space-y-1.5">
                      <button
                        type="button"
                        disabled
                        className="inline-flex cursor-not-allowed items-center gap-2 rounded-xl border border-slate-200 bg-slate-100 px-4 py-2.5 text-xs font-bold text-slate-400"
                      >
                        <Lock size={14} />
                        Practice locked
                      </button>
                      <p className="text-[11px] font-medium text-amber-700">
                        Complete all assigned remediation sessions below to unlock practice.
                      </p>
                    </div>
                  )}
                </div>
              )}
              <button
                onClick={() => setSelectedId(null)}
                className="mt-4 block text-xs font-bold text-teal-700"
              >
                Close details
              </button>
            </div>
          </div>

          {assignedSessions.length > 0 && (
            <div className="border-t border-slate-100 px-5 pb-6 pt-5 sm:px-6">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-2">
                  <Layers3 size={16} className="text-teal-700" />
                  <p className="text-xs font-bold uppercase tracking-wide text-ink-950">
                    Assigned Sessions for Remediation
                  </p>
                </div>
                <span className="rounded-full bg-slate-100 px-3 py-1 text-xs font-bold text-slate-700">
                  {completedCount} / {assignedSessions.length} Completed
                </span>
              </div>
              <p className="mt-1.5 text-xs text-slate-500">
                Review lecture slides and mark each session as complete to unlock your practice questions.
              </p>
              <div className="mt-4 grid gap-3 sm:grid-cols-2">
                {assignedSessions.map((sess) => {
                  const isDone = isSessionDone(sess)
                  const isToggling = togglingSessionId === sess.id

                  return (
                    <div
                      key={sess.id}
                      className={`rounded-2xl border p-4 transition ${
                        isDone
                          ? 'border-emerald-200 bg-emerald-50/40'
                          : 'border-slate-200 bg-white hover:border-teal-200'
                      }`}
                    >
                      <div className="flex items-center justify-between gap-2">
                        <span className="text-sm font-bold text-ink-950 truncate">
                          {sess.name}
                        </span>
                        <button
                          type="button"
                          disabled={isToggling}
                          onClick={() => handleToggleSession(sess.id)}
                          className={`inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1 text-xs font-bold transition ${
                            isDone
                              ? 'bg-emerald-100 text-emerald-800 hover:bg-emerald-200'
                              : 'bg-slate-100 text-slate-600 hover:bg-teal-50 hover:text-teal-800'
                          }`}
                        >
                          {isDone ? (
                            <>
                              <CheckCircle2 size={13} className="text-emerald-600" />
                              <span>Completed</span>
                            </>
                          ) : (
                            <>
                              <Circle size={13} className="text-slate-400" />
                              <span>{isToggling ? 'Saving...' : 'Mark complete'}</span>
                            </>
                          )}
                        </button>
                      </div>

                      {sess.materials && sess.materials.length > 0 ? (
                        <div className="mt-3 space-y-1.5 border-t border-slate-100 pt-2.5">
                          <p className="text-[11px] font-bold text-slate-500">
                            Session Slides & Decks:
                          </p>
                          {sess.materials.map((m) => (
                            <a
                              key={m.id}
                              href={m.url}
                              target="_blank"
                              rel="noopener noreferrer"
                              className="group flex items-center justify-between rounded-lg px-2 py-1 text-xs font-semibold text-teal-800 hover:bg-teal-50"
                            >
                              <div className="flex items-center gap-2 truncate">
                                <FileText size={13} className="shrink-0 text-teal-600" />
                                <span className="truncate">{m.name}</span>
                              </div>
                              <Download
                                size={12}
                                className="shrink-0 opacity-60 transition group-hover:opacity-100"
                              />
                            </a>
                          ))}
                        </div>
                      ) : (
                        <p className="mt-2 text-xs text-slate-400">Core lecture syllabus material</p>
                      )}
                    </div>
                  )
                })}
              </div>
            </div>
          )}
        </Panel>
      )}
    </div>
  )
}
