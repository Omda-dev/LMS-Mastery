import { ArrowRight, CheckCircle2, CirclePlay, Lock, PlayCircle } from 'lucide-react'
import { memo, useCallback, useEffect, useState } from 'react'
import useSWR from 'swr'
import {
  getLearningPath,
  getStudentGroups,
  learningPathErrorMessage,
  learningPathPath,
} from '../../api/learningPath'
import { EmptyState, ListSkeleton, Panel, Pill, ProgressBar, SectionHeader } from '../ui'
import { useUser } from '../../context/UserContext'
import { SessionPlayerModal } from './SessionPlayerModal'

// The backend decides every one of these states. Nothing here is computed from a
// session's position in the list or from what the student finished before it.
const PROGRESS_META = {
  locked: { label: 'Locked', tone: 'slate', icon: Lock },
  available: { label: 'Available', tone: 'blue', icon: CirclePlay },
  in_progress: { label: 'In progress', tone: 'amber', icon: PlayCircle },
  completed: { label: 'Completed', tone: 'mint', icon: CheckCircle2 },
}

const CHECKPOINT_META = {
  passed: { label: 'Checkpoint passed', tone: 'mint' },
  available: { label: 'Checkpoint to pass', tone: 'amber' },
  locked: { label: 'Checkpoint locked', tone: 'slate' },
}

// course_sessions has no title column — sequence is the only identity a session has.
const sessionLabel = (session) => session.title || `Session ${session.sequence ?? '—'}`

// Memoised because opening or closing the player re-renders the panel, and a
// long path would otherwise rebuild every row for a change that touched one.
const SessionRow = memo(function SessionRow({ session, onOpen, onTakeCheckpoint }) {
  const locked = session.availability !== 'available'
  const meta = PROGRESS_META[session.progress_status] || (locked ? PROGRESS_META.locked : PROGRESS_META.available)
  const Icon = meta.icon
  const checkpointMeta = session.checkpoint
    ? (CHECKPOINT_META[session.checkpoint.status] || CHECKPOINT_META.locked)
    : null
  const canTakeCheckpoint = Boolean(
    onTakeCheckpoint && session.checkpoint?.assessment_id && session.checkpoint.status === 'available',
  )

  return (
    <div className="flex flex-col gap-3 py-4 sm:flex-row sm:items-center">
      <div className={`grid h-10 w-10 shrink-0 place-items-center rounded-xl ${locked ? 'bg-slate-100 text-slate-400' : 'bg-teal-50 text-teal-600'}`}>
        <Icon size={17} />
      </div>
      <div className="min-w-0 flex-1">
        <div className="flex flex-wrap items-center gap-2">
          <p className={`truncate text-xs font-bold ${locked ? 'text-slate-500' : 'text-ink-950'}`}>{sessionLabel(session)}</p>
          <Pill tone={meta.tone}>{meta.label}</Pill>
          {checkpointMeta && (
            // The checkpoint quiz is an ordinary assessment, so it opens the
            // existing assessment flow rather than a second quiz system.
            canTakeCheckpoint ? (
              <button
                type="button"
                onClick={() => onTakeCheckpoint(session.checkpoint)}
                className="rounded-full bg-amber-50 px-2.5 py-1 text-[10px] font-bold text-amber-700 underline-offset-2 hover:underline"
              >
                {checkpointMeta.label} · {session.checkpoint.pass_percentage}%
              </button>
            ) : <Pill tone={checkpointMeta.tone}>{checkpointMeta.label}</Pill>
          )}
        </div>
        <p className="mt-1 text-[10px] text-slate-500">
          {session.course_title ? `${session.course_title}${Array.isArray(session.topics) && session.topics.length ? ' · ' : ''}` : ''}
          {Array.isArray(session.topics) && session.topics.length
            ? `Topics: ${session.topics.map((topic) => topic.name).join(', ')}`
            : (!session.course_title && (locked
              ? (session.instructor_status === 'ended'
                ? 'Pass the checkpoint to open this session.'
                : 'Not released for your group yet.')
              : (session.video?.title || 'Released to your group.')))}
        </p>
      </div>
      {/* A locked session has no button at all — there is nothing to open, and
          the backend would refuse it anyway. */}
      {!locked && (
        <button
          type="button"
          onClick={() => onOpen(session)}
          className="flex items-center justify-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white"
        >
          {session.last_watched_position > 0 && session.progress_status !== 'completed' ? 'Resume' : 'Open'}
          <ArrowRight size={13} />
        </button>
      )}
    </div>
  )
})

/**
 * The student's group-isolated learning path. Sessions open as the instructor
 * releases them for that student's own group, so every request here is scoped by
 * group id — including the cache key.
 */
export function LearningPathPanel({ onNavigate }) {
  const { profile } = useUser() || {}
  const [groups, setGroups] = useState([])
  const [groupId, setGroupId] = useState(() => profile?.groupId || '')
  const [groupsError, setGroupsError] = useState('')
  const [loadingGroups, setLoadingGroups] = useState(true)

  useEffect(() => {
    let cancelled = false
    getStudentGroups()
      .then((items) => {
        if (cancelled) return
        setGroups(items)
        const matched = items.find((g) => String(g.id) === String(profile?.groupId))
          || items.find((g) => profile?.group && (g.name === profile.group || g.title === profile.group))
          || items[0]
        setGroupId(matched?.id || profile?.groupId || '')
      })
      .catch((failure) => { if (!cancelled) setGroupsError(learningPathErrorMessage(failure)) })
      .finally(() => { if (!cancelled) setLoadingGroups(false) })
    return () => { cancelled = true }
  }, [profile?.groupId, profile?.group])

  const [openSession, setOpenSession] = useState(null)

  // Keyed on the group-scoped URL.
  const { data: path, error, isLoading, mutate } = useSWR(
    learningPathPath(groupId),
    () => getLearningPath(groupId),
  )

  // Stable identities, or every row's props would change on each render and the
  // memo above would never hold.
  const openSession_ = useCallback((session) => setOpenSession(session), [])
  const takeCheckpoint = useCallback(
    (checkpoint) => onNavigate?.('assessments', { assessment_id: checkpoint.assessment_id }),
    [onNavigate],
  )

  const sessions = path?.sessions || []
  const problem = groupsError || (error ? learningPathErrorMessage(error) : '')
  const loading = loadingGroups || isLoading
  const activeGroup = groups.find((g) => String(g.id) === String(groupId)) || (groups.length ? groups[0] : null)
  const groupLabel = activeGroup?.name || activeGroup?.title || profile?.group || profile?.cohort || ''

  return (
    <Panel>
      <SectionHeader
        title="My learning path"
        subtitle="Sessions open as your instructor releases them for your group."
        action={groupLabel ? (
          <Pill tone="slate">{groupLabel}</Pill>
        ) : null}
      />

      {problem && (
        <p className="mx-5 mb-4 rounded-xl bg-rose-50 px-4 py-3 text-xs font-semibold text-rose-700 sm:mx-6">{problem}</p>
      )}

      {loading ? <ListSkeleton rows={3} /> : (
        !sessions.length ? (
          <EmptyState
            icon={Lock}
            title="Nothing released yet"
            description="Your instructor has not released a session for your group. This updates as soon as they do."
          />
        ) : (
          <div className="px-5 pb-3 pt-4 sm:px-6">
            {path.totalSessions > 0 && (
              <div className="mb-4">
                <div className="mb-1.5 flex items-center justify-between text-[10px] font-bold text-slate-500">
                  <span>{path.completedSessions} of {path.totalSessions} completed · {path.releasedSessions} released to you</span>
                  <span>{path.progressPercentage}%</span>
                </div>
                <ProgressBar value={path.progressPercentage} />
              </div>
            )}
            <div className="divide-y divide-slate-100">
              {sessions.map((session) => (
                <SessionRow
                  key={session.id}
                  session={session}
                  onOpen={openSession_}
                  onTakeCheckpoint={onNavigate ? takeCheckpoint : undefined}
                />
              ))}
            </div>
          </div>
        )
      )}
      {openSession && (
        <SessionPlayerModal
          groupId={groupId}
          session={openSession}
          onClose={() => { setOpenSession(null); mutate() }}
          onCompleted={mutate}
        />
      )}
    </Panel>
  )
}
