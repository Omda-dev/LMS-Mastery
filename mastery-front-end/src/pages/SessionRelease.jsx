import { CheckCircle2, Loader2, Lock, PlayCircle } from 'lucide-react'
import { useCallback, useEffect, useRef, useState } from 'react'
import {
  endGroupSession,
  getGroupSessions,
  getInstructorGroups,
  groupSessionsPath,
} from '../api/instructor'
import { EmptyState, PageIntro, Panel, Pill, SectionHeader, TableSkeleton } from '../components/ui'
import { useRemoteList } from './InstructorShared'

// The backend owns release state; this map only decides how each state looks.
const STATUS_META = {
  not_started: { label: 'Not started', tone: 'slate', icon: Lock },
  in_progress: { label: 'In progress', tone: 'amber', icon: PlayCircle },
  ended: { label: 'Released', tone: 'mint', icon: CheckCircle2 },
}

// course_sessions has no title column — a session is identified by its sequence.
const sessionLabel = (session) => `Session ${session.sequence ?? '—'}`

const formatEndedAt = (value) => {
  if (!value) return '—'
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? '—' : date.toLocaleString()
}

// Anything the API layer could not turn into a sentence gets a plain one here,
// and server internals never reach the screen.
const releaseErrorMessage = (failure) => {
  if (failure?.status === 403) return 'You do not manage this group, so its sessions cannot be released.'
  if (failure?.status === 401) return 'Your session expired. Sign in again to release sessions.'
  if (failure?.status === 409) return 'This session was already changed elsewhere. Reload and try again.'
  if (failure?.status === 422) return failure.message || 'This session cannot be released yet.'
  if (failure?.status >= 500) return 'The server could not release this session. Try again shortly.'
  return failure?.message || 'Unable to release this session.'
}

function SessionRow({ session, busy, onRelease }) {
  const meta = STATUS_META[session.instructor_status] || STATUS_META.not_started
  const Icon = meta.icon
  const released = session.instructor_status === 'ended'

  return (
    <tr>
      <td className="py-3 pr-4 font-semibold text-ink-950">{sessionLabel(session)}</td>
      <td className="py-3 text-center">
        <Pill tone={meta.tone}>
          <span className="inline-flex items-center gap-1"><Icon size={11} /> {meta.label}</span>
        </Pill>
      </td>
      <td className="py-3 text-center text-xs text-slate-500">{formatEndedAt(session.ended_at)}</td>
      <td className="py-3 text-right">
        {released ? (
          <span className="text-[11px] font-bold text-emerald-600">Available to this group</span>
        ) : (
          <button
            type="button"
            disabled={busy}
            onClick={() => onRelease(session)}
            className="inline-flex items-center gap-1.5 rounded-lg bg-ink-900 px-3 py-2 text-xs font-bold text-white transition disabled:opacity-50"
          >
            {busy ? <><Loader2 size={13} className="animate-spin" /> Releasing…</> : 'End session'}
          </button>
        )}
      </td>
    </tr>
  )
}

export default function SessionRelease() {
  const [groups, setGroups] = useState([])
  const [groupId, setGroupId] = useState('')
  const [loadingGroups, setLoadingGroups] = useState(true)
  const [groupsError, setGroupsError] = useState('')
  const [releaseError, setReleaseError] = useState('')
  const [releasingId, setReleasingId] = useState('')
  // Guards the POST itself: a second click must not release twice before React
  // has re-rendered with the disabled button.
  const inFlight = useRef(false)

  useEffect(() => {
    let cancelled = false
    getInstructorGroups()
      .then((items) => {
        if (cancelled) return
        setGroups(items)
        setGroupId((current) => current || items[0]?.id || '')
      })
      .catch((failure) => { if (!cancelled) setGroupsError(failure.message) })
      .finally(() => { if (!cancelled) setLoadingGroups(false) })
    return () => { cancelled = true }
  }, [])

  // The SWR key is the group-scoped URL, so switching groups swaps cache entries
  // instead of showing one group's sessions under another's name.
  const loadSessions = useCallback(() => getGroupSessions(groupId), [groupId])
  const { items: sessions, loading, error, reload } = useRemoteList(groupSessionsPath(groupId), loadSessions)

  const release = async (session) => {
    if (inFlight.current) return
    inFlight.current = true
    setReleasingId(session.id)
    setReleaseError('')
    try {
      await endGroupSession(groupId, session.id)
      // Revalidate only this group's sessions — no other group is affected.
      await reload()
    } catch (failure) {
      setReleaseError(releaseErrorMessage(failure))
    } finally {
      inFlight.current = false
      setReleasingId('')
    }
  }

  const selectedGroup = groups.find((group) => String(group.id) === String(groupId))
  const problem = groupsError || error || releaseError

  return (
    <div className="animate-in">
      <PageIntro
        title="Session release"
        description="Release sessions to one group at a time. Each group moves at its own pace — releasing here never affects another group."
      />

      <Panel className="mb-4">
        <div className="p-5 sm:p-6">
          <label className="block text-xs font-bold text-slate-700 sm:max-w-sm">
            Group
            <select
              disabled={loadingGroups || !groups.length}
              value={groupId}
              onChange={(event) => { setGroupId(event.target.value); setReleaseError('') }}
              className="mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400 disabled:opacity-60"
            >
              {loadingGroups && <option value="">Loading groups…</option>}
              {!loadingGroups && !groups.length && <option value="">No groups assigned to you</option>}
              {groups.map((group) => (
                <option key={group.id} value={group.id}>{group.name || group.title}</option>
              ))}
            </select>
          </label>
        </div>
      </Panel>

      {problem && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{problem}</p>}

      <Panel>
        <SectionHeader
          title={selectedGroup ? `Sessions — ${selectedGroup.name || selectedGroup.title}` : 'Sessions'}
          subtitle="Ending a session makes it available to this group's students. It does not mark anyone as having completed it."
        />
        {loading ? <TableSkeleton columns={4} /> : (
          !sessions.length ? (
            // Course sessions live in `course_sessions`, which is populated by
            // the seeder or a CRM sync — not by the diploma/course/session tree
            // built in Academic Structure. A group whose course has no rows
            // there shows nothing here, and that reads as a broken screen unless
            // it is spelled out.
            <EmptyState
              icon={Lock}
              title="No sessions to release for this group"
              description="This group's course has no sessions recorded yet. Sessions come from the course catalogue, not from the diploma structure — ask whoever set up the environment to load them before releasing."
            />
          ) : (
            <div className="overflow-x-auto px-5 pb-5 sm:px-6">
              <table className="mt-4 w-full min-w-[620px] text-left text-sm">
                <thead className="text-[10px] uppercase tracking-wider text-slate-400">
                  <tr>
                    <th className="pb-3 pr-4">Session</th>
                    <th className="pb-3 text-center">Status</th>
                    <th className="pb-3 text-center">Released at</th>
                    <th className="pb-3 text-right">Action</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {sessions.map((session) => (
                    <SessionRow
                      key={session.id}
                      session={session}
                      busy={releasingId === session.id}
                      onRelease={release}
                    />
                  ))}
                </tbody>
              </table>
            </div>
          )
        )}
      </Panel>
    </div>
  )
}
