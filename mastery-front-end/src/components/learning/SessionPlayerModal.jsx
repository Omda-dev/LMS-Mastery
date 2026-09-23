import { AlertTriangle, CheckCircle2, Download, FileText, Loader2 } from 'lucide-react'
import { lazy, Suspense, useCallback, useEffect, useRef, useState } from 'react'
import {
  completeSession,
  getSessionDetails,
  getSessionVideo,
  learningPathErrorMessage,
} from '../../api/learningPath'
import { formatMaterialSize, MATERIAL_LINK_REL, materialFileUrl } from '../../api/materialLinks'
import { SessionTopicTree } from '../sessions/SessionTopicTree'
import { ListSkeleton, Modal } from '../ui'
import { useVideoProgress } from './useVideoProgress'

// The files staff attached to this session. The backend only lists what this
// student is allowed to open, so anything here is safe to link to.
function SessionMaterials({ materials }) {
  const items = Array.isArray(materials) ? materials : []
  if (!items.length) return null

  return (
    <section className="rounded-2xl border border-slate-200 bg-white p-4">
      <h3 className="mb-3 flex items-center gap-1.5 text-xs font-bold text-ink-950">
        <FileText size={14} className="text-blue-600" />
        Session materials
        <span className="font-semibold text-slate-400">({items.length})</span>
      </h3>
      <ul className="space-y-2">
        {items.map((material) => (
          <li key={material.id} className="flex items-center gap-3 rounded-xl border border-slate-100 bg-slate-50/70 px-3 py-2.5">
            <span className="grid h-8 w-8 shrink-0 place-items-center rounded-lg bg-blue-50 text-blue-600">
              <FileText size={15} />
            </span>
            <div className="min-w-0 flex-1">
              <p className="truncate text-xs font-bold text-ink-950">{material.name}</p>
              {formatMaterialSize(material.size_bytes) && (
                <p className="text-[11px] text-slate-500">{formatMaterialSize(material.size_bytes)}</p>
              )}
            </div>
            <a
              href={materialFileUrl(material.id, { inline: true })}
              target="_blank"
              rel={MATERIAL_LINK_REL}
              className="shrink-0 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-[11px] font-bold text-slate-700 transition hover:border-mint-400 hover:text-mint-700"
            >
              Open
            </a>
            <a
              href={materialFileUrl(material.id)}
              title="Download"
              className="grid h-7 w-7 shrink-0 place-items-center rounded-lg border border-slate-200 bg-white text-slate-500 transition hover:border-mint-400 hover:text-mint-700"
            >
              <Download size={13} />
            </a>
          </li>
        ))}
      </ul>
    </section>
  )
}

// The player pulls in YouTube's API, so it is only fetched once a student opens
// a session they can actually watch.
const SessionVideo = lazy(() => import('./SessionVideo').then((m) => ({ default: m.SessionVideo })))
const SessionAiPanel = lazy(() => import('./SessionAiPanel').then((m) => ({ default: m.SessionAiPanel })))

export function SessionPlayerModal({ groupId, session, onClose, onCompleted }) {
  const [details, setDetails] = useState(null)
  const [error, setError] = useState('')
  const [loading, setLoading] = useState(true)
  const [completing, setCompleting] = useState(false)
  const [completed, setCompleted] = useState(session.progress_status === 'completed')
  // Completing twice would be a second POST for the same session.
  const inFlight = useRef(false)

  // Once the session is completed, position writes must stop: the progress
  // endpoint would default them back to in_progress and undo the completion.
  const { report, flush } = useVideoProgress(groupId, session.id, { paused: completed })

  useEffect(() => {
    // Switching sessions quickly must not leave the previous request racing the
    // new one, so the old one is aborted rather than merely ignored.
    const controller = new AbortController()
    setLoading(true)
    setError('')

    // Details and video are asked for together: the video route re-checks access
    // on its own, so a session that locks between listing and pressing play is
    // refused here instead of being played from the list's stale copy.
    Promise.all([
      getSessionDetails(groupId, session.id, { signal: controller.signal }),
      getSessionVideo(groupId, session.id, { signal: controller.signal }).catch((failure) => {
        // A session with no video answers 404; that is not an error to show.
        if (failure?.status === 404) return null
        throw failure
      }),
    ])
      .then(([detail, video]) => {
        if (controller.signal.aborted) return
        setDetails({ ...detail, video: video ?? detail?.video ?? null })
      })
      .catch((failure) => {
        // An abort is this component's own doing, never something to report.
        if (controller.signal.aborted) return
        setError(learningPathErrorMessage(failure))
      })
      .finally(() => { if (!controller.signal.aborted) setLoading(false) })

    return () => controller.abort()
  }, [groupId, session.id])

  // Reaching the end of the video is worth writing immediately rather than
  // waiting for the next interval.
  const handleEnded = useCallback(() => { flush('in_progress') }, [flush])

  const markComplete = async () => {
    if (inFlight.current) return
    inFlight.current = true
    setCompleting(true)
    setError('')
    try {
      await completeSession(groupId, session.id)
      setCompleted(true)
      onCompleted?.()
    } catch (failure) {
      setError(learningPathErrorMessage(failure))
    } finally {
      inFlight.current = false
      setCompleting(false)
    }
  }

  const close = () => {
    // Keep the position the student reached before the player disappears.
    flush()
    onClose()
  }

  const resumeAt = Number(session.last_watched_position) || 0

  return (
    <Modal title={session.title || `Session ${session.sequence ?? ''}`} onClose={close} maxWidth="max-w-4xl">
      <div className="space-y-4">
        {error && (
          <div className="flex items-start gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-xs font-semibold leading-5 text-rose-700">
            <AlertTriangle size={15} className="mt-0.5 shrink-0" />
            <span>{error}</span>
          </div>
        )}

        {loading ? <ListSkeleton rows={3} /> : (
          <>
            <Suspense fallback={<div className="grid h-64 place-items-center rounded-xl border border-slate-200 bg-slate-50"><Loader2 size={20} className="animate-spin text-slate-400" /></div>}>
              <SessionVideo
                video={details?.video}
                startAt={resumeAt}
                onPosition={report}
                onEnded={handleEnded}
              />
            </Suspense>

            <div className="flex flex-wrap items-center justify-between gap-3">
              <p className="text-xs font-semibold text-slate-500">
                {details?.video?.title || 'This session has no video attached.'}
                {resumeAt > 0 && !completed && (
                  <span className="block text-[11px] font-bold text-mint-500">
                    Resuming where you stopped.
                  </span>
                )}
              </p>

              {completed ? (
                <span className="inline-flex items-center gap-1.5 rounded-xl bg-emerald-50 px-4 py-2.5 text-xs font-bold text-emerald-700">
                  <CheckCircle2 size={14} /> Completed
                </span>
              ) : (
                <button
                  type="button"
                  disabled={completing}
                  onClick={markComplete}
                  className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60"
                >
                  {completing
                    ? <><Loader2 size={14} className="animate-spin" /> Saving…</>
                    : 'Mark session complete'}
                </button>
              )}
            </div>

            {(details?.topic_groups?.length || details?.topics?.length) ? (
              <section className="rounded-2xl border border-slate-200 bg-white p-4">
                <h3 className="mb-2 text-xs font-bold text-ink-950">Topics in this session</h3>
                <SessionTopicTree topicGroups={details.topic_groups} topics={details.topics} />
              </section>
            ) : null}

            <SessionMaterials materials={details?.materials} />

            {/* The modal only opens for a session the student may access, so the
                assistant is never offered for a locked one. The backend checks
                again on every question regardless. */}
            <Suspense fallback={null}>
              <SessionAiPanel groupId={groupId} session={session} />
            </Suspense>
          </>
        )}
      </div>
    </Modal>
  )
}
