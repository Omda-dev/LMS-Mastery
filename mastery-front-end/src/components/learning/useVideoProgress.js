import { useCallback, useEffect, useRef } from 'react'
import { updateSessionProgress } from '../../api/learningPath'

// A playing video reports its position several times a second. Sending each one
// would mean hundreds of writes per session, so positions are kept in a ref and
// flushed on this interval instead.
const FLUSH_INTERVAL_MS = 10000

/**
 * Reports watch position for one session, throttled.
 *
 * `report(seconds)` is safe to call as often as the player fires; it only
 * records the value. The position is written at most once per interval, and
 * once more when playback pauses or ends, or when the player goes away.
 *
 * Nothing is sent unless the position actually moved, so pausing a video twice
 * does not produce two identical writes.
 */
export function useVideoProgress(groupId, sessionId, { paused = false } = {}) {
  const latest = useRef(0)
  const lastSent = useRef(null)
  const sending = useRef(false)
  // Kept in a ref as well so the interval and the visibility listener see the
  // current value without being rebuilt.
  const pausedRef = useRef(paused)
  pausedRef.current = paused

  const flush = useCallback(async (status) => {
    // The progress endpoint defaults a status-less write to in_progress, so a
    // routine position flush after the student completed the session would
    // silently undo the completion. Once paused, nothing more is written.
    if (pausedRef.current) return
    if (!groupId || !sessionId) return
    const position = latest.current
    // A repeat of the last written position carries no new information, unless
    // this flush is also changing the status.
    if (!status && lastSent.current === position) return
    if (sending.current) return

    sending.current = true
    try {
      await updateSessionProgress(groupId, sessionId, { position, status })
      lastSent.current = position
    } catch {
      // Losing a position update is not worth interrupting playback for; the
      // next flush carries the newer value anyway.
    } finally {
      sending.current = false
    }
  }, [groupId, sessionId])

  const report = useCallback((seconds) => {
    const value = Number(seconds)
    if (Number.isFinite(value) && value >= 0) latest.current = value
  }, [])

  useEffect(() => {
    if (!groupId || !sessionId) return undefined
    const timer = setInterval(() => { flush() }, FLUSH_INTERVAL_MS)
    return () => {
      clearInterval(timer)
      // Leaving the player is the last chance to keep the position.
      flush()
    }
  }, [groupId, sessionId, flush])

  // Closing the tab skips React cleanup, so the position is written here too.
  useEffect(() => {
    const onHide = () => { if (document.visibilityState === 'hidden') flush() }
    document.addEventListener('visibilitychange', onHide)
    return () => document.removeEventListener('visibilitychange', onHide)
  }, [flush])

  return { report, flush }
}
