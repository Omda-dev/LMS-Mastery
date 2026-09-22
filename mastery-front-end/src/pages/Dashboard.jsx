import {
  AlertCircle,
  ArrowRight,
  BookOpen,
  CalendarClock,
  CalendarDays,
  CheckCircle2,
  ChevronLeft,
  ChevronRight,
  Clock3,
  Flame,
  Lock,
  Play,
  RefreshCw,
  SlidersHorizontal,
  Sparkles,
  Target,
  TimerReset,
  Trash2,
  X,
} from 'lucide-react'
import { useCallback, useEffect, useMemo, useState } from 'react'
import {
  deletePlanItem,
  generateDailyPlan,
  getDailyPlan,
  getStudyAvailability,
  markPlanItemDone,
  shiftPlanItem,
  skipPlanItem,
  updateStudyAvailability,
} from '../api/dailyPlan'
import {
  CollectionBanner,
  EmptyState,
  ListSkeleton,
  Modal,
  PageIntro,
  Panel,
  Pill,
  SectionHeader,
  StatCard,
  StatGridSkeleton,
} from '../components/ui'
import { useUser } from '../context/UserContext'
import {
  ACTIVITY_TYPE,
  ITEM_STATUS,
  STUDY_DAYS,
  activityTypeLabel,
  calculateCapacityProgress,
  priorityLabel,
  priorityTone,
  sortDailyPlanItems,
  validateShiftDate,
  validateSkipReason,
} from '../domain/dailyPlan'

const formatDateKey = (date) => {
  const d = new Date(date)
  const year = d.getFullYear()
  const month = String(d.getMonth() + 1).padStart(2, '0')
  const day = String(d.getDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}

const addDaysToKey = (dateStr, days) => {
  const [y, m, d] = dateStr.split('-').map(Number)
  const date = new Date(y, m - 1, d)
  date.setDate(date.getDate() + days)
  return formatDateKey(date)
}

const formatHumanDate = (dateStr) => {
  if (!dateStr) return ''
  const [y, m, d] = dateStr.split('-').map(Number)
  const date = new Date(y, m - 1, d)
  return date.toLocaleDateString(undefined, {
    weekday: 'long',
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  })
}

export default function Dashboard({ onNavigate }) {
  const { profile } = useUser()
  const todayKey = useMemo(() => formatDateKey(new Date()), [])

  const [selectedDate, setSelectedDate] = useState(todayKey)
  const [plan, setPlan] = useState(null)
  const [loading, setLoading] = useState(true)
  const [regenerating, setRegenerating] = useState(false)
  const [error, setError] = useState(null)
  const [actionMessage, setActionMessage] = useState(null)

  // Study Availability state
  const [availabilityModalOpen, setAvailabilityModalOpen] = useState(false)
  const [availability, setAvailability] = useState({
    available_minutes_per_day: 120,
    available_study_days: [...STUDY_DAYS],
  })
  const [savingAvailability, setSavingAvailability] = useState(false)
  const [availabilityError, setAvailabilityError] = useState(null)

  // Skip Modal state
  const [skipItem, setSkipItem] = useState(null)
  const [skipReason, setSkipReason] = useState('')
  const [skipError, setSkipError] = useState(null)
  const [skipping, setSkipping] = useState(false)

  // Shift Modal state
  const [shiftItem, setShiftItem] = useState(null)
  const [shiftDate, setShiftDate] = useState('')
  const [shiftError, setShiftError] = useState(null)
  const [shifting, setShifting] = useState(false)
  const [deleteItem, setDeleteItem] = useState(null)
  const [deleteError, setDeleteError] = useState(null)
  const [deleting, setDeleting] = useState(false)
  const [regenerateOpen, setRegenerateOpen] = useState(false)

  // A plan for a day that has not arrived is there to be read, not worked on.
  // Date keys are YYYY-MM-DD, so comparing them as strings orders them correctly.
  const isFutureDate = selectedDate > todayKey

  // Fetch plan for selected date
  const loadPlan = useCallback(async (date) => {
    setLoading(true)
    setError(null)
    try {
      const data = await getDailyPlan(date)
      setPlan(data)
    } catch (err) {
      setError(err?.message || 'Failed to load study plan.')
    } finally {
      setLoading(false)
    }
  }, [])

  // Initial load & date changes
  useEffect(() => {
    loadPlan(selectedDate)
  }, [loadPlan, selectedDate])

  // Load availability settings
  useEffect(() => {
    getStudyAvailability()
      .then((data) => {
        if (data) {
          setAvailability({
            available_minutes_per_day: data.available_minutes_per_day || 120,
            available_study_days: Array.isArray(data.available_study_days) && data.available_study_days.length
              ? data.available_study_days
              : [...STUDY_DAYS],
          })
        }
      })
      .catch(() => {})
  }, [])

  // Force regenerate plan
  // Regenerating replaces the whole plan for the date, so the work already
  // recorded on it — items marked done, skipped with a reason, shifted here
  // from another day — goes with it. One misplaced click was enough to lose
  // all of it, hence the confirmation.
  const handleRegenerate = async () => {
    setRegenerating(true)
    setError(null)
    setActionMessage(null)
    try {
      const data = await generateDailyPlan(selectedDate)
      setPlan(data)
      setRegenerateOpen(false)
      setActionMessage('Plan regenerated successfully for ' + formatHumanDate(selectedDate))
      setTimeout(() => setActionMessage(null), 4000)
    } catch (err) {
      setError(err?.message || 'Failed to regenerate study plan.')
      setRegenerateOpen(false)
    } finally {
      setRegenerating(false)
    }
  }

  // Handle Mark Done
  const handleMarkDone = async (item) => {
    if (item.status === ITEM_STATUS.COMPLETED) return
    try {
      const updatedItem = await markPlanItemDone(item.id)
      setPlan((prev) => {
        if (!prev) return prev
        const items = (prev.items || []).map((it) => (it.id === item.id ? { ...it, ...updatedItem, status: ITEM_STATUS.COMPLETED } : it))
        const completedCount = items.filter((it) => it.status === ITEM_STATUS.COMPLETED).length
        return {
          ...prev,
          items,
          completed_items_count: completedCount,
        }
      })
    } catch (err) {
      setError(err?.message || 'Could not mark item as completed.')
    }
  }

  // Handle Open Skip Modal
  const openSkipModal = (item) => {
    if (item.is_pinned) return
    setSkipItem(item)
    setSkipReason('')
    setSkipError(null)
  }

  // Submit Skip Item
  const handleSkipSubmit = async (e) => {
    e.preventDefault()
    if (!skipItem) return

    const validation = validateSkipReason(skipReason)
    if (!validation.valid) {
      setSkipError(validation.error)
      return
    }

    setSkipping(true)
    setSkipError(null)
    try {
      const updatedItem = await skipPlanItem(skipItem.id, skipReason.trim())
      setPlan((prev) => {
        if (!prev) return prev
        const items = (prev.items || []).map((it) => (it.id === skipItem.id ? { ...it, ...updatedItem, status: ITEM_STATUS.SKIPPED } : it))
        return { ...prev, items }
      })
      setSkipItem(null)
      setSkipReason('')
    } catch (err) {
      setSkipError(err?.message || 'Could not skip this item.')
    } finally {
      setSkipping(false)
    }
  }

  // Handle Open Shift Modal
  const openShiftModal = (item) => {
    setShiftItem(item)
    setShiftDate(addDaysToKey(selectedDate, 1))
    setShiftError(null)
  }

  // Submit Shift Item
  const handleShiftSubmit = async (e) => {
    e.preventDefault()
    if (!shiftItem) return

    const validation = validateShiftDate(shiftDate, selectedDate)
    if (!validation.valid) {
      setShiftError(validation.error)
      return
    }

    setShifting(true)
    setShiftError(null)
    try {
      const updatedItem = await shiftPlanItem(shiftItem.id, shiftDate)
      setPlan((prev) => {
        if (!prev) return prev
        const items = (prev.items || []).map((it) => (it.id === shiftItem.id ? { ...it, ...updatedItem, status: ITEM_STATUS.SHIFTED } : it))
        return { ...prev, items }
      })
      setShiftItem(null)
      setShiftDate('')
      setActionMessage(`Item shifted to ${formatHumanDate(shiftDate)}.`)
      setTimeout(() => setActionMessage(null), 4000)
    } catch (err) {
      setShiftError(err?.message || 'Could not shift this item.')
    } finally {
      setShifting(false)
    }
  }

  // Handle Open Delete Modal
  //
  // Pinned items are refused by DailyPlanItemPolicy::delete, so the button is
  // never offered for one. This guard is the second line, for a plan that was
  // pinned after the list was rendered.
  const openDeleteModal = (item) => {
    if (item.is_pinned) return
    setDeleteItem(item)
    setDeleteError(null)
  }

  // Confirm Delete Item
  //
  // Removing the row locally rather than refetching: the endpoint answers with
  // an empty body, and a refetch would cost a round trip to learn what we
  // already know. Totals are recomputed from the rows that remain.
  const handleDeleteConfirm = async () => {
    if (!deleteItem || deleting) return

    setDeleting(true)
    setDeleteError(null)
    try {
      await deletePlanItem(deleteItem.id)
      setPlan((prev) => {
        if (!prev) return prev
        const items = (prev.items || []).filter((it) => it.id !== deleteItem.id)
        return {
          ...prev,
          items,
          completed_items_count: items.filter((it) => it.status === ITEM_STATUS.COMPLETED).length,
          total_minutes: items.reduce((sum, it) => sum + (Number(it.estimated_minutes) || 0), 0),
        }
      })
      setDeleteItem(null)
      setActionMessage('Item removed from your plan.')
      setTimeout(() => setActionMessage(null), 4000)
    } catch (err) {
      setDeleteError(err?.status === 403
        ? 'This item was pinned by your instructor, so it cannot be removed.'
        : err?.message || 'Could not remove this item.')
    } finally {
      setDeleting(false)
    }
  }

  // Save Availability Settings
  const handleSaveAvailability = async (e) => {
    e.preventDefault()
    setSavingAvailability(true)
    setAvailabilityError(null)
    try {
      const updated = await updateStudyAvailability(availability)
      setAvailability({
        available_minutes_per_day: updated.available_minutes_per_day,
        available_study_days: updated.available_study_days,
      })
      setPlan((prev) => prev ? { ...prev, capacity_minutes: updated.available_minutes_per_day } : prev)
      setAvailabilityModalOpen(false)
      setActionMessage('Study availability saved successfully.')
      setTimeout(() => setActionMessage(null), 4000)
    } catch (err) {
      setAvailabilityError(err?.message || 'Failed to update study availability.')
    } finally {
      setSavingAvailability(false)
    }
  }

  // Launch item activity
  const openItemActivity = (item) => {
    if (item.activity_type === ACTIVITY_TYPE.PRACTICE) {
      // A day's practice is published as one assessment per priority tier, so
      // a plan carrying several of them opens each on its own paper holding
      // only its own questions — and each lands in Assessments and Results
      // afterwards. Tiers planned before this, or ones the AI returned empty,
      // have no paper and still open the topic-filtered player below.
      if (item.practice_assessment_id) {
        onNavigate('assessments', { assessment_id: item.practice_assessment_id })
        return
      }

      // Only a real topic id, and only as a filter. The old chain fell back to
      // the module id and then to the plan item's own id — neither is a topic,
      // and the practice endpoint now filters strictly, so either would have
      // opened an empty player. Without a topic, practice opens unfiltered.
      // The plan travels with the topic: it is what lets the backend include
      // the practice set the AI generated for this day, which is held as
      // drafts and is otherwise unreachable.
      onNavigate('practice', {
        ...(item.topic_id ? { topic_id: item.topic_id } : {}),
        ...(item.plan_id ? { plan_id: item.plan_id } : {}),
      })
      return
    }

    if (item.activity_type === ACTIVITY_TYPE.EXAM_PREP || item.activity_type === 'exam') {
      onNavigate('assessments', {
        assessment_id: item.assessment_id || item.id,
      })
      return
    }

    if (item.session_id || item.session?.id) {
      onNavigate('my-learning', {
        session_id: item.session_id || item.session?.id,
      })
      return
    }

    onNavigate('my-learning')
  }

  // Computed metrics
  const items = useMemo(() => plan?.items || [], [plan])
  const sortedItems = useMemo(() => sortDailyPlanItems(items), [items])

  const capacityMinutes = plan?.capacity_minutes ?? availability.available_minutes_per_day ?? 120
  const plannedMinutes = plan?.total_minutes ?? plan?.planned_minutes ?? items.reduce((sum, it) => sum + (Number(it.estimated_minutes) || 0), 0)
  const capacityProgress = useMemo(() => calculateCapacityProgress(plannedMinutes, capacityMinutes), [plannedMinutes, capacityMinutes])

  const completedCount = useMemo(() => items.filter((it) => it.status === ITEM_STATUS.COMPLETED).length, [items])
  const pendingCount = useMemo(() => items.filter((it) => it.status === ITEM_STATUS.PENDING).length, [items])
  const urgentCount = useMemo(() => items.filter((it) => it.priority === 0 || it.priority === '0').length, [items])
  const completionPercentage = items.length ? Math.round((completedCount / items.length) * 100) : 0

  return (
    <div className="animate-in pb-12">
      {/* Page Header */}
      <PageIntro
        eyebrow={formatHumanDate(selectedDate)}
        title={profile.firstName ? `Welcome, ${profile.firstName}` : 'Today’s Plan'}
        description={`Your personalized daily plan fits your configured ${capacityMinutes}-minute study capacity.`}
        action={
          profile.track ? (
            <div className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-right">
              <p className="text-[10px] font-semibold text-slate-400">{profile.track}</p>
              {profile.cohort && <p className="text-xs font-bold text-ink-950">{profile.cohort}</p>}
            </div>
          ) : null
        }
      />

      {/* Date Navigation & Controls Toolbar */}
      <div className="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white p-3.5 shadow-sm sm:p-4">
        <div className="flex items-center gap-2">
          <button
            type="button"
            onClick={() => setSelectedDate((curr) => addDaysToKey(curr, -1))}
            className="grid h-9 w-9 place-items-center rounded-xl border border-slate-200 text-slate-600 transition hover:bg-slate-50 hover:text-ink-950"
            title="Previous Day"
          >
            <ChevronLeft size={18} />
          </button>

          <div className="flex items-center gap-2">
            <input
              type="date"
              value={selectedDate}
              onChange={(e) => e.target.value && setSelectedDate(e.target.value)}
              className="rounded-xl border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs font-bold text-ink-950 outline-none transition focus:border-teal-500 focus:bg-white"
            />

            {selectedDate !== todayKey && (
              <button
                type="button"
                onClick={() => setSelectedDate(todayKey)}
                className="rounded-xl bg-teal-50 px-3 py-1.5 text-xs font-bold text-teal-800 transition hover:bg-teal-100"
              >
                Today
              </button>
            )}
          </div>

          <button
            type="button"
            onClick={() => setSelectedDate((curr) => addDaysToKey(curr, 1))}
            className="grid h-9 w-9 place-items-center rounded-xl border border-slate-200 text-slate-600 transition hover:bg-slate-50 hover:text-ink-950"
            title="Next Day"
          >
            <ChevronRight size={18} />
          </button>
        </div>

        <div className="flex items-center gap-2.5">
          <button
            type="button"
            onClick={() => setAvailabilityModalOpen(true)}
            className="flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-xs font-bold text-slate-700 transition hover:border-teal-400 hover:text-teal-800"
          >
            <SlidersHorizontal size={14} />
            Study Availability
          </button>

          <button
            type="button"
            onClick={() => setRegenerateOpen(true)}
            disabled={regenerating || loading}
            className="flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2 text-xs font-bold text-white shadow-sm transition hover:bg-black disabled:opacity-50"
          >
            <RefreshCw size={14} className={regenerating ? 'animate-spin' : ''} />
            {regenerating ? 'Regenerating…' : 'Regenerate Plan'}
          </button>
        </div>
      </div>

      {/* Notifications & Error Banners */}
      {actionMessage && (
        <div className="mb-5 flex items-center justify-between rounded-xl bg-emerald-50 px-4 py-3 text-xs font-semibold text-emerald-800 border border-emerald-200">
          <span>{actionMessage}</span>
          <button onClick={() => setActionMessage(null)} className="text-emerald-600 hover:text-emerald-900">
            <X size={16} />
          </button>
        </div>
      )}

      {isFutureDate && (
        <div className="mb-5 flex items-start gap-2.5 rounded-xl border border-blue-200 bg-blue-50 px-4 py-3">
          <Lock size={15} className="mt-0.5 shrink-0 text-blue-600" />
          <p className="text-xs leading-5 text-blue-900">
            <span className="font-bold">This day has not arrived yet.</span> You can see what is
            planned for {formatHumanDate(selectedDate)}, but it unlocks on the day itself.
          </p>
        </div>
      )}

      <CollectionBanner error={error} onRetry={() => loadPlan(selectedDate)} />

      {/* Hero Card & Capacity Progress */}
      <div className="relative mb-5 overflow-hidden rounded-2xl bg-ink-900 p-6 text-white shadow-xl shadow-slate-900/10 soft-grid sm:p-7">
        <div className="relative z-10 flex flex-col gap-6 md:flex-row md:items-center md:justify-between">
          <div className="max-w-xl">
            <div className="flex items-center gap-2">
              <span className="text-[10px] font-bold uppercase tracking-[0.18em] text-amber-300">
                Single-Day Study Plan
              </span>
              {selectedDate === todayKey && (
                <span className="rounded bg-teal-800/80 px-2 py-0.5 text-[9px] font-black uppercase text-teal-200">
                  Today
                </span>
              )}
            </div>

            <h2 className="mt-2 text-2xl font-bold">
              {loading ? 'Loading plan…' : `${pendingCount} active activities planned`}
            </h2>

            {/* Study Capacity Progress Meter */}
            <div className="mt-4 max-w-md">
              <div className="mb-1.5 flex items-center justify-between text-xs">
                <span className="text-rose-100/80">Planned study time</span>
                <span className="font-bold text-amber-200">
                  {capacityProgress.planned} / {capacityProgress.capacity} mins
                </span>
              </div>

              <div className="h-2.5 w-full overflow-hidden rounded-full bg-white/15">
                <div
                  className={`h-2.5 rounded-full transition-all duration-500 ${
                    capacityProgress.isOverCapacity
                      ? 'bg-rose-400'
                      : capacityProgress.isNearCapacity
                        ? 'bg-amber-400'
                        : 'bg-emerald-400'
                  }`}
                  style={{ width: `${capacityProgress.percentage}%` }}
                />
              </div>

              <p className="mt-1.5 text-[11px] text-rose-100/70">
                {capacityProgress.isOverCapacity
                  ? '⚠️ Planned study time exceeds your daily capacity.'
                  : capacityProgress.isNearCapacity
                    ? '✨ Plan is close to your maximum daily capacity.'
                    : '🎯 Plan comfortably fits inside your study budget.'}
              </p>
            </div>
          </div>

          {/* Radial Completion Percentage */}
          <div className="relative grid h-24 w-24 shrink-0 place-items-center rounded-full bg-white/10 self-start md:self-auto">
            <svg className="absolute inset-1.5 h-[84px] w-[84px] -rotate-90" viewBox="0 0 36 36">
              <path
                d="M18 2.8a15.2 15.2 0 1 1 0 30.4 15.2 15.2 0 1 1 0-30.4"
                fill="none"
                stroke="rgba(255,255,255,.15)"
                strokeWidth="3"
              />
              <path
                d="M18 2.8a15.2 15.2 0 1 1 0 30.4 15.2 15.2 0 1 1 0-30.4"
                fill="none"
                stroke="#d7b34a"
                strokeWidth="3"
                strokeDasharray={`${completionPercentage},100`}
                strokeLinecap="round"
              />
            </svg>
            <div className="text-center">
              <p className="text-xl font-black">{completionPercentage}%</p>
              <p className="text-[9px] uppercase tracking-wider text-rose-100/70">Done</p>
            </div>
          </div>
        </div>

        <div className="absolute -bottom-16 -right-10 h-56 w-56 rounded-full bg-white/5 blur-2xl" />
      </div>

      {/* Stat Grid */}
      {loading ? (
        <StatGridSkeleton className="mb-6" />
      ) : (
        <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
          <StatCard
            icon={Clock3}
            label="Planned Study Time"
            value={`${capacityProgress.planned} min`}
            hint={`${capacityProgress.capacity} min capacity`}
          />
          <StatCard
            icon={Flame}
            label="Urgent Tasks"
            value={String(urgentCount)}
            hint={urgentCount ? 'Requires immediate focus' : 'No urgent tasks today'}
            tone="rose"
          />
          <StatCard
            icon={CheckCircle2}
            label="Completed Tasks"
            value={`${completedCount} / ${items.length}`}
            hint={`${completionPercentage}% finished`}
            tone="mint"
          />
          <StatCard
            icon={Target}
            label="Daily Plan Status"
            value={plan?.status || 'Active'}
            hint={formatHumanDate(selectedDate)}
            tone="blue"
          />
        </div>
      )}

      {/* Why the day looks like this. Only present when a planner produced the
          plan — the deterministic engine explains itself through the priority
          badges instead, and an invented sentence would be worse than none. */}
      {plan?.ai_rationale && (
        <div className="mb-5 rounded-2xl border border-indigo-200 bg-indigo-50/70 p-4">
          <p className="flex items-center gap-1.5 text-xs font-bold text-indigo-900">
            <Sparkles size={14} className="text-indigo-600" />
            Why today looks like this
          </p>
          <p className="mt-1.5 text-xs leading-5 text-indigo-900/90">{plan.ai_rationale}</p>

          {plan.priority_budgets && Object.keys(plan.priority_budgets).length > 0 && (
            <div className="mt-3 flex flex-wrap gap-2">
              {Object.entries(plan.priority_budgets).map(([name, budget]) => (
                <div key={name} className="rounded-xl border border-indigo-100 bg-white px-3 py-2">
                  <p className="text-[10px] font-bold uppercase tracking-wide text-slate-500">
                    {name}
                    {budget?.percentage_label ? ` · ${budget.percentage_label}` : ''}
                  </p>
                  <p className="text-xs font-bold text-indigo-700">
                    {budget?.time_label || `${budget?.allocated_minutes ?? 0} mins`}
                  </p>
                </div>
              ))}
            </div>
          )}
        </div>
      )}

      {/* Plan Items Panel */}
      <Panel>
        <SectionHeader
          title="Daily Study Items"
          subtitle="Activities prioritized strictly for this date based on upcoming exams, weakness areas, and active sessions."
          action={
            <span className="text-xs font-semibold text-slate-500">
              {items.length} {items.length === 1 ? 'item' : 'items'}
            </span>
          }
        />

        {loading ? (
          <ListSkeleton rows={4} />
        ) : (
          <div className="divide-y divide-slate-100 px-5 pb-4 pt-2 sm:px-6">
            {!sortedItems.length && (
              <div className="py-12 text-center">
                <EmptyState
                  icon={CalendarDays}
                  title="No items scheduled for this date"
                  description="There are no study activities currently planned for this day. You can generate a plan or pick another date."
                  action={
                    <button
                      type="button"
                      onClick={handleRegenerate}
                      disabled={regenerating}
                      className="mt-4 inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2 text-xs font-bold text-white shadow hover:bg-black"
                    >
                      <RefreshCw size={13} className={regenerating ? 'animate-spin' : ''} />
                      Generate Daily Plan
                    </button>
                  }
                />
              </div>
            )}

            {sortedItems.map((item) => {
              const isCompleted = item.status === ITEM_STATUS.COMPLETED
              const isSkipped = item.status === ITEM_STATUS.SKIPPED
              const isShifted = item.status === ITEM_STATUS.SHIFTED
              const isPending = item.status === ITEM_STATUS.PENDING

              // An item that was moved to another day, or refused, is no longer
              // today's work — opening it would be acting on something the
              // student already settled. A completed one stays open so it can be
              // reviewed. On a future date nothing is actionable yet.
              const isSettledElsewhere = isShifted || isSkipped
              const launchLocked = isFutureDate || isSettledElsewhere
              const launchReason = isFutureDate
                ? `Available on ${formatHumanDate(selectedDate)}`
                : isShifted
                  ? 'Moved to another day'
                  : isSkipped
                    ? 'You skipped this item'
                    : ''

              const sessionTitle =
                item.session?.title ||
                item.session_title ||
                item.title ||
                (item.session?.sequence ? `Session ${item.session.sequence} · ${activityTypeLabel(item.activity_type)}` : null) ||
                activityTypeLabel(item.activity_type)

              return (
                <div
                  key={item.id}
                  className={`flex flex-col gap-4 py-4 transition sm:flex-row sm:items-center ${
                    isCompleted || isSkipped || isShifted ? 'opacity-65' : ''
                  }`}
                >
                  {/* Mark Done Toggle Button */}
                  <button
                    type="button"
                    onClick={() => handleMarkDone(item)}
                    disabled={isFutureDate || isCompleted || isSkipped || isShifted}
                    className={`grid h-11 w-11 shrink-0 place-items-center rounded-xl transition ${
                      isCompleted
                        ? 'bg-emerald-100 text-emerald-700'
                        : isSkipped
                          ? 'bg-amber-100 text-amber-700'
                          : isShifted
                            ? 'bg-blue-100 text-blue-700'
                            : 'bg-teal-50 text-teal-700 hover:bg-teal-100 hover:text-teal-900'
                    }`}
                    title={isCompleted ? 'Completed' : 'Click to mark complete'}
                  >
                    {isCompleted ? (
                      <CheckCircle2 size={20} />
                    ) : item.activity_type === ACTIVITY_TYPE.PRACTICE ? (
                      <Target size={19} />
                    ) : item.activity_type === ACTIVITY_TYPE.EXAM_PREP ? (
                      <CalendarClock size={19} />
                    ) : (
                      <BookOpen size={19} />
                    )}
                  </button>

                  {/* Title & Metadata */}
                  <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                      <h3
                        className={`text-sm font-bold text-ink-950 ${
                          isCompleted ? 'line-through text-slate-400' : ''
                        }`}
                      >
                        {sessionTitle}
                      </h3>

                      {/* Instructor Pinned Badge */}
                      {item.is_pinned && (
                        <span
                          className="inline-flex items-center gap-1 rounded-md border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[11px] font-bold text-indigo-700"
                          title="Instructor pinned: this mandatory session cannot be skipped or removed"
                        >
                          <Lock size={12} /> Mandatory (Pinned)
                        </span>
                      )}

                      {/* Priority Badge */}
                      <Pill tone={priorityTone(item.priority)}>
                        {priorityLabel(item.priority)}
                      </Pill>
                    </div>

                    <div className="mt-1.5 flex flex-wrap items-center gap-3 text-xs text-slate-500">
                      <span>{item.estimated_minutes || 30} mins</span>
                      <span>•</span>
                      <span className="capitalize">{activityTypeLabel(item.activity_type)}</span>

                      {isSkipped && item.skip_reason && (
                        <>
                          <span>•</span>
                          <span className="italic text-amber-700">
                            Skipped: &ldquo;{item.skip_reason}&rdquo;
                          </span>
                        </>
                      )}

                      {isShifted && item.shifted_to_date && (
                        <>
                          <span>•</span>
                          <span className="font-semibold text-blue-700">
                            Shifted to {formatHumanDate(item.shifted_to_date)}
                          </span>
                        </>
                      )}
                    </div>

                    {/* Why this item is on the plan. The planner writes one per
                        item; the deterministic engine does not, so the line is
                        simply absent rather than filled with a guess. */}
                    {(item.description || item.notes) && (
                      <p className="mt-1.5 text-[11px] leading-5 text-slate-500">
                        {item.description || item.notes}
                      </p>
                    )}
                  </div>

                  {/* Actions Column */}
                  <div className="flex flex-wrap items-center gap-2 self-end sm:self-center">
                    {/* Launch Activity Button */}
                    <button
                      type="button"
                      onClick={() => openItemActivity(item)}
                      disabled={launchLocked}
                      title={launchReason || undefined}
                      className="flex items-center justify-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3.5 py-2 text-xs font-bold text-slate-700 transition hover:border-teal-500 hover:text-teal-800 disabled:cursor-not-allowed disabled:border-slate-100 disabled:bg-slate-50 disabled:text-slate-400 disabled:hover:border-slate-100 disabled:hover:text-slate-400"
                    >
                      {item.activity_type === ACTIVITY_TYPE.PRACTICE ? 'Practice' : 'Open'}
                      {launchLocked ? (
                        <Lock size={13} />
                      ) : item.activity_type === ACTIVITY_TYPE.PRACTICE ? (
                        <Play size={13} />
                      ) : (
                        <ArrowRight size={13} />
                      )}
                    </button>

                    {/* Skip Button (Disabled if pinned or not pending) */}
                    {item.is_pinned ? (
                      <button
                        type="button"
                        disabled
                        title="Pinned items cannot be skipped"
                        className="cursor-not-allowed rounded-xl border border-slate-100 bg-slate-50 px-3 py-2 text-xs font-semibold text-slate-400"
                      >
                        Skip
                      </button>
                    ) : (
                      <button
                        type="button"
                        disabled={!isPending || isFutureDate}
                        onClick={() => openSkipModal(item)}
                        className="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-bold text-slate-600 transition hover:border-rose-300 hover:text-rose-700 disabled:opacity-40"
                      >
                        Skip
                      </button>
                    )}

                    {/* Shift Button */}
                    <button
                      type="button"
                      disabled={!isPending || isFutureDate}
                      onClick={() => openShiftModal(item)}
                      className="rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs font-bold text-slate-600 transition hover:border-blue-300 hover:text-blue-700 disabled:opacity-40"
                    >
                      Shift
                    </button>

                    {/* Remove Button — absent on pinned items, which the API refuses */}
                    {!item.is_pinned && !isFutureDate && (
                      <button
                        type="button"
                        title="Remove from plan"
                        aria-label={`Remove ${item.title || 'item'} from your plan`}
                        onClick={() => openDeleteModal(item)}
                        className="rounded-xl border border-slate-200 bg-white px-2.5 py-2 text-slate-400 transition hover:border-rose-300 hover:text-rose-700"
                      >
                        <Trash2 size={14} />
                      </button>
                    )}
                  </div>
                </div>
              )
            })}
          </div>
        )}
      </Panel>

      {/* Bottom Advice & Mastery Link */}
      <div className="mt-6 grid gap-4 sm:grid-cols-2">
        <div className="rounded-2xl bg-gradient-to-r from-teal-700 to-teal-900 p-5 text-white">
          <TimerReset size={22} className="text-amber-300" />
          <h3 className="mt-3 font-bold">Need a lighter or heavier plan?</h3>
          <p className="mt-1 text-xs text-teal-50/80">
            Adjust your daily study availability anytime and regenerate to automatically rebalance your workload.
          </p>
        </div>

        <button
          type="button"
          onClick={() => onNavigate('mastery')}
          className="flex items-center justify-between rounded-2xl border border-slate-200 bg-white p-5 text-left transition hover:border-teal-400"
        >
          <div>
            <p className="text-xs font-bold text-ink-950">View Mastery Evidence</p>
            <p className="mt-1 text-[11px] text-slate-500">
              Inspect topic mastery scores and confidence metrics driving your plan.
            </p>
          </div>
          <ArrowRight className="text-teal-600" size={19} />
        </button>
      </div>

      {/* Study Availability Modal */}
      {availabilityModalOpen && (
        <Modal
          title="Configure Study Availability"
          onClose={() => setAvailabilityModalOpen(false)}
        >
          <form onSubmit={handleSaveAvailability} className="flex flex-col gap-5">
            <div>
              <div className="flex items-center justify-between">
                <label className="text-xs font-bold text-ink-950">
                  Daily Study Capacity (minutes)
                </label>
                <span className="rounded-lg bg-teal-50 px-2.5 py-1 text-xs font-black text-teal-800">
                  {availability.available_minutes_per_day} mins (
                  {Math.floor(availability.available_minutes_per_day / 60)}h{' '}
                  {availability.available_minutes_per_day % 60}m)
                </span>
              </div>
              <input
                type="range"
                min="15"
                max="720"
                step="15"
                value={availability.available_minutes_per_day}
                onChange={(e) =>
                  setAvailability((prev) => ({
                    ...prev,
                    available_minutes_per_day: Number(e.target.value),
                  }))
                }
                className="mt-3 w-full accent-teal-600"
              />
              <div className="mt-1 flex justify-between text-[10px] text-slate-400">
                <span>15 mins</span>
                <span>4 hours</span>
                <span>8 hours</span>
                <span>12 hours</span>
              </div>
            </div>

            <div>
              <label className="text-xs font-bold text-ink-950">
                Available Study Days
              </label>
              <p className="mt-0.5 text-[11px] text-slate-500">
                Choose the days you plan to study.
              </p>

              <div className="mt-2.5 grid grid-cols-2 gap-2 sm:grid-cols-4">
                {STUDY_DAYS.map((day) => {
                  const isChecked = availability.available_study_days.includes(day)
                  return (
                    <label
                      key={day}
                      className={`flex cursor-pointer items-center gap-2 rounded-xl border p-2.5 text-xs font-semibold capitalize transition ${
                        isChecked
                          ? 'border-teal-500 bg-teal-50/70 text-teal-900'
                          : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'
                      }`}
                    >
                      <input
                        type="checkbox"
                        checked={isChecked}
                        onChange={(e) => {
                          const updated = e.target.checked
                            ? [...availability.available_study_days, day]
                            : availability.available_study_days.filter((d) => d !== day)
                          setAvailability((prev) => ({
                            ...prev,
                            available_study_days: updated,
                          }))
                        }}
                        className="rounded accent-teal-600"
                      />
                      {day}
                    </label>
                  )
                })}
              </div>
            </div>

            {availabilityError && (
              <div className="rounded-xl bg-rose-50 p-3 text-xs font-semibold text-rose-800 border border-rose-200">
                {availabilityError}
              </div>
            )}

            <div className="flex items-center justify-end gap-2.5 border-t border-slate-100 pt-4">
              <button
                type="button"
                onClick={() => setAvailabilityModalOpen(false)}
                className="rounded-xl border border-slate-200 px-4 py-2 text-xs font-bold text-slate-600 hover:bg-slate-50"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={savingAvailability}
                className="rounded-xl bg-ink-900 px-5 py-2 text-xs font-bold text-white transition hover:bg-black disabled:opacity-50"
              >
                {savingAvailability ? 'Saving…' : 'Save Availability'}
              </button>
            </div>
          </form>
        </Modal>
      )}

      {/* Skip Item Modal */}
      {skipItem && (
        <Modal
          title="Skip Study Item"
          onClose={() => {
            setSkipItem(null)
            setSkipReason('')
            setSkipError(null)
          }}
        >
          <form onSubmit={handleSkipSubmit} className="flex flex-col gap-4">
            <div>
              <p className="text-xs text-slate-500">
                Skipping task:
              </p>
              <p className="mt-1 text-sm font-bold text-ink-950">
                {skipItem.session?.title || skipItem.session_title || skipItem.title || activityTypeLabel(skipItem.activity_type)}
              </p>
            </div>

            <div>
              <label className="text-xs font-bold text-ink-950">
                Reason for skipping <span className="text-rose-500">*</span>
              </label>
              <textarea
                rows={3}
                required
                value={skipReason}
                onChange={(e) => setSkipReason(e.target.value)}
                placeholder="e.g. Doctor appointment, emergency, or scheduled overtime..."
                className="mt-2 w-full rounded-xl border border-slate-200 p-3 text-xs outline-none focus:border-teal-500 focus:ring-1 focus:ring-teal-500"
              />
              <p className="mt-1 text-[11px] text-slate-400">
                A valid reason is mandatory so the system can recalibrate future recommendations.
              </p>
            </div>

            {skipError && (
              <div className="rounded-xl bg-rose-50 p-3 text-xs font-semibold text-rose-800 border border-rose-200">
                {skipError}
              </div>
            )}

            <div className="flex items-center justify-end gap-2.5 border-t border-slate-100 pt-3">
              <button
                type="button"
                onClick={() => {
                  setSkipItem(null)
                  setSkipReason('')
                  setSkipError(null)
                }}
                className="rounded-xl border border-slate-200 px-4 py-2 text-xs font-bold text-slate-600 hover:bg-slate-50"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={skipping || !skipReason.trim()}
                className="rounded-xl bg-rose-600 px-5 py-2 text-xs font-bold text-white transition hover:bg-rose-700 disabled:opacity-50"
              >
                {skipping ? 'Skipping…' : 'Confirm Skip'}
              </button>
            </div>
          </form>
        </Modal>
      )}

      {/* Shift Item Modal */}
      {shiftItem && (
        <Modal
          title="Shift Item to Another Date"
          onClose={() => {
            setShiftItem(null)
            setShiftDate('')
            setShiftError(null)
          }}
        >
          <form onSubmit={handleShiftSubmit} className="flex flex-col gap-4">
            <div>
              <p className="text-xs text-slate-500">
                Rescheduling task:
              </p>
              <p className="mt-1 text-sm font-bold text-ink-950">
                {shiftItem.session?.title || shiftItem.session_title || shiftItem.title || activityTypeLabel(shiftItem.activity_type)}
              </p>
            </div>

            <div>
              <label className="text-xs font-bold text-ink-950">
                Target Date <span className="text-rose-500">*</span>
              </label>
              <input
                type="date"
                required
                min={addDaysToKey(selectedDate, 1)}
                value={shiftDate}
                onChange={(e) => setShiftDate(e.target.value)}
                className="mt-2 w-full rounded-xl border border-slate-200 p-2.5 text-xs font-bold text-ink-950 outline-none focus:border-teal-500 focus:ring-1 focus:ring-teal-500"
              />
              <p className="mt-1 text-[11px] text-slate-400">
                Target date must be tomorrow or later.
              </p>
            </div>

            {shiftError && (
              <div className="rounded-xl bg-rose-50 p-3 text-xs font-semibold text-rose-800 border border-rose-200">
                {shiftError}
              </div>
            )}

            <div className="flex items-center justify-end gap-2.5 border-t border-slate-100 pt-3">
              <button
                type="button"
                onClick={() => {
                  setShiftItem(null)
                  setShiftDate('')
                  setShiftError(null)
                }}
                className="rounded-xl border border-slate-200 px-4 py-2 text-xs font-bold text-slate-600 hover:bg-slate-50"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={shifting || !shiftDate}
                className="rounded-xl bg-teal-600 px-5 py-2 text-xs font-bold text-white transition hover:bg-teal-700 disabled:opacity-50"
              >
                {shifting ? 'Shifting…' : 'Confirm Shift'}
              </button>
            </div>
          </form>
        </Modal>
      )}

      {regenerateOpen && (
        <Modal title="Rebuild This Plan?" onClose={() => setRegenerateOpen(false)}>
          <div className="flex flex-col gap-4">
            <p className="text-xs leading-5 text-slate-600">
              This rebuilds <span className="font-bold text-ink-950">{formatHumanDate(selectedDate)}</span> from
              your current sessions, upcoming exams and weak topics.
            </p>

            {(() => {
              // Measured against the endpoint rather than assumed: a rebuild
              // leaves completed items completed, keeps a skip and its reason,
              // and keeps pinned items. Only pending work is recalculated. The
              // count is named so the reassurance is about this plan, not a
              // general promise.
              const items = plan?.items || []
              const settled = items.filter((it) => (
                it.status === ITEM_STATUS.COMPLETED || it.status === ITEM_STATUS.SKIPPED || it.is_pinned
              )).length

              if (!settled) {
                return (
                  <p className="rounded-xl bg-slate-50 px-3 py-2 text-xs leading-5 text-slate-600">
                    Nothing on this plan has been marked yet, so there is nothing to keep or lose.
                  </p>
                )
              }

              return (
                <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-2.5">
                  <p className="text-xs font-bold text-emerald-900">
                    Your progress is kept.
                  </p>
                  <p className="mt-1 text-[11px] leading-5 text-emerald-800">
                    {settled} item{settled === 1 ? '' : 's'} you have already completed, skipped, or that
                    your instructor pinned {settled === 1 ? 'stays' : 'stay'} exactly as {settled === 1 ? 'it is' : 'they are'}.
                    Only the work still pending is recalculated.
                  </p>
                </div>
              )
            })()}

            <div className="flex justify-end gap-2">
              <button
                type="button"
                onClick={() => setRegenerateOpen(false)}
                className="rounded-xl border border-slate-200 px-4 py-2 text-xs font-bold text-slate-600 hover:bg-slate-50"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={regenerating}
                onClick={handleRegenerate}
                className="rounded-xl bg-ink-900 px-5 py-2 text-xs font-bold text-white transition hover:bg-black disabled:opacity-50"
              >
                {regenerating ? 'Rebuilding…' : 'Rebuild Plan'}
              </button>
            </div>
          </div>
        </Modal>
      )}

      {deleteItem && (
        <Modal
          title="Remove This Item?"
          onClose={() => {
            setDeleteItem(null)
            setDeleteError(null)
          }}
        >
          <div className="flex flex-col gap-4">
            <div>
              <p className="text-xs text-slate-500">Removing from today&rsquo;s plan:</p>
              <p className="mt-1 text-sm font-bold text-ink-950">{deleteItem.title || 'Study activity'}</p>
              {deleteItem.estimated_minutes && (
                <p className="mt-0.5 text-[11px] text-slate-500">{deleteItem.estimated_minutes} minutes</p>
              )}
            </div>

            <p className="text-xs leading-5 text-slate-600">
              It will not come back when this plan is regenerated. If you only want to put
              it off, use <span className="font-bold">Shift</span> instead — that keeps it
              and moves it to another day.
            </p>

            {deleteError && (
              <p className="rounded-xl bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">{deleteError}</p>
            )}

            <div className="flex justify-end gap-2">
              <button
                type="button"
                onClick={() => {
                  setDeleteItem(null)
                  setDeleteError(null)
                }}
                className="rounded-xl border border-slate-200 px-4 py-2 text-xs font-bold text-slate-600 hover:bg-slate-50"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={deleting}
                onClick={handleDeleteConfirm}
                className="rounded-xl bg-rose-600 px-5 py-2 text-xs font-bold text-white transition hover:bg-rose-700 disabled:opacity-50"
              >
                {deleting ? 'Removing…' : 'Remove Item'}
              </button>
            </div>
          </div>
        </Modal>
      )}
    </div>
  )
}
