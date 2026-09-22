import { CheckCircle2, ChevronDown, Download, Eye, FileText, Loader2, Lock, PlayCircle, Video } from 'lucide-react'
import { useCallback, useEffect, useRef, useState } from 'react'
import {
  endGroupSession,
  getGroupSessions,
  getInstructorGroups,
  groupSessionsPath,
} from '../api/instructor'
import { MATERIAL_LINK_REL, materialFileUrl } from '../api/materialLinks'
import SessionTopics from '../components/sessions/SessionTopics'
import { EmptyState, PageIntro, Panel, Pill, SectionHeader, TableSkeleton } from '../components/ui'
import { useRemoteList } from './InstructorShared'

// The backend owns release state; this map only decides how each state looks.
const STATUS_META = {
  not_started: { label: 'Not started', tone: 'slate', icon: Lock },
  in_progress: { label: 'In progress', tone: 'amber', icon: PlayCircle },
  ended: { label: 'Released', tone: 'mint', icon: CheckCircle2 },
}

// course_sessions has no title column. The name comes from the academic node the
// session was built from, and falls back to the sequence for sessions created
// before that link was recorded.
const sessionLabel = (session) => session.title || `Session ${session.sequence ?? '—'}`

const formatBytes = (bytes) => {
  const size = Number(bytes)
  if (!Number.isFinite(size) || size <= 0) return ''
  const units = ['B', 'KB', 'MB', 'GB']
  const index = Math.min(Math.floor(Math.log(size) / Math.log(1024)), units.length - 1)
  return `${(size / 1024 ** index).toFixed(index === 0 ? 0 : 1)} ${units[index]}`
}

const formatDuration = (seconds) => {
  const total = Number(seconds)
  if (!Number.isFinite(total) || total <= 0) return ''
  const minutes = Math.floor(total / 60)
  const rest = Math.round(total % 60)
  return `${minutes}:${String(rest).padStart(2, '0')}`
}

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

// What this session hands the student: the video it plays and the files filed
// against it. Shown so the instructor can see what is about to be released
// before releasing it, rather than after a student asks.
function SessionContent({ session, onTopicsSaved }) {
  const video = session.video
  const materials = Array.isArray(session.materials) ? session.materials : []

  return (
    <div className="space-y-3">
      <SessionTopics session={session} onSaved={onTopicsSaved} />

      {!video && !materials.length && (
        <p className="text-[11px] text-slate-400">No video or materials attached to this session yet.</p>
      )}

      {video && (
        <div className="flex items-start gap-2.5">
          <span className="mt-0.5 grid h-7 w-7 shrink-0 place-items-center rounded-lg bg-rose-50 text-rose-600">
            <Video size={14} />
          </span>
          <div className="min-w-0">
            <p className="truncate text-xs font-bold text-ink-950">{video.title || 'Session video'}</p>
            <p className="text-[11px] text-slate-500">
              {[video.provider, formatDuration(video.duration_seconds)].filter(Boolean).join(' · ') || 'Video'}
            </p>
          </div>
        </div>
      )}

      {materials.map((material) => (
        <div key={material.id} className="flex items-start gap-2.5">
          <span className="mt-0.5 grid h-7 w-7 shrink-0 place-items-center rounded-lg bg-blue-50 text-blue-600">
            <FileText size={14} />
          </span>
          <div className="min-w-0 flex-1">
            <p className="truncate text-xs font-bold text-ink-950">{material.name}</p>
            <p className="text-[11px] text-slate-500">
              {[material.mime_type, formatBytes(material.size_bytes)].filter(Boolean).join(' · ')}
            </p>
          </div>
          <div className="flex shrink-0 gap-1">
            <a
              href={materialFileUrl(material.id, { inline: true })}
              target="_blank"
              rel={MATERIAL_LINK_REL}
              title="Open"
              className="grid h-7 w-7 place-items-center rounded-lg border border-slate-200 text-slate-500 transition hover:border-slate-300 hover:text-ink-950"
            >
              <Eye size={13} />
            </a>
            <a
              href={materialFileUrl(material.id)}
              title="Download"
              className="grid h-7 w-7 place-items-center rounded-lg border border-slate-200 text-slate-500 transition hover:border-slate-300 hover:text-ink-950"
            >
              <Download size={13} />
            </a>
          </div>
        </div>
      ))}
    </div>
  )
}

function SessionRow({ session, busy, expanded, onToggle, onRelease, onTopicsSaved }) {
  const meta = STATUS_META[session.instructor_status] || STATUS_META.not_started
  const Icon = meta.icon
  const released = session.instructor_status === 'ended'
  const materialCount = Array.isArray(session.materials) ? session.materials.length : 0
  const hasContent = Boolean(session.video) || materialCount > 0

  return (
    <>
      <tr>
        <td className="py-3 pr-4">
          <button
            type="button"
            onClick={onToggle}
            className="flex items-center gap-1.5 text-left font-semibold text-ink-950 transition hover:text-mint-700"
          >
            <ChevronDown size={14} className={`shrink-0 text-slate-400 transition ${expanded ? 'rotate-180' : ''}`} />
            {sessionLabel(session)}
          </button>
        </td>
        <td className="py-3 pr-4">
          <div className="flex flex-wrap items-center gap-1.5">
            {session.video && (
              <span className="inline-flex items-center gap-1 rounded-lg bg-rose-50 px-2 py-1 text-[10px] font-bold text-rose-700">
                <Video size={11} />Video
              </span>
            )}
            {materialCount > 0 && (
              <span className="inline-flex items-center gap-1 rounded-lg bg-blue-50 px-2 py-1 text-[10px] font-bold text-blue-700">
                <FileText size={11} />{materialCount} file{materialCount === 1 ? '' : 's'}
              </span>
            )}
            {!hasContent && <span className="text-[11px] text-slate-400">Empty</span>}
          </div>
        </td>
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
      {expanded && (
        <tr>
          <td colSpan={5} className="pb-4">
            <div className="rounded-xl border border-slate-200 bg-slate-50/60 p-4">
              <SessionContent session={session} onTopicsSaved={onTopicsSaved} />
            </div>
          </td>
        </tr>
      )}
    </>
  )
}

export default function SessionRelease() {
  const [groups, setGroups] = useState([])
  const [groupId, setGroupId] = useState('')
  const [loadingGroups, setLoadingGroups] = useState(true)
  const [groupsError, setGroupsError] = useState('')
  const [releaseError, setReleaseError] = useState('')
  const [releasingId, setReleasingId] = useState('')
  const [expandedId, setExpandedId] = useState('')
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
              onChange={(event) => { setGroupId(event.target.value); setReleaseError(''); setExpandedId('') }}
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
        {loading ? <TableSkeleton columns={5} /> : (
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
              <table className="mt-4 w-full min-w-[760px] text-left text-sm">
                <thead className="text-[10px] uppercase tracking-wider text-slate-400">
                  <tr>
                    <th className="pb-3 pr-4">Session</th>
                    <th className="pb-3 pr-4">Content</th>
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
                      expanded={expandedId === session.id}
                      onToggle={() => setExpandedId((current) => (current === session.id ? '' : session.id))}
                      onRelease={release}
                      onTopicsSaved={reload}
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
