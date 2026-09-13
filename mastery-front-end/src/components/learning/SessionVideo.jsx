import { useEffect, useMemo, useRef, useState } from 'react'

const YT_API_SRC = 'https://www.youtube.com/iframe_api'

// One shared load of YouTube's player API. It is fetched the first time a video
// is actually opened — never on page load — so a student who only reads the
// session list pays nothing for it.
let ytApiPromise = null

function loadYouTubeApi() {
  if (window.YT?.Player) return Promise.resolve(window.YT)
  if (ytApiPromise) return ytApiPromise

  ytApiPromise = new Promise((resolve, reject) => {
    const previous = window.onYouTubeIframeAPIReady
    window.onYouTubeIframeAPIReady = () => {
      previous?.()
      resolve(window.YT)
    }
    const script = document.createElement('script')
    script.src = YT_API_SRC
    script.async = true
    script.onerror = () => reject(new Error('player-unavailable'))
    document.head.appendChild(script)
  })

  return ytApiPromise
}

const FILE_PATTERN = /\.(mp4|webm|ogg|ogv|m4v)(\?|#|$)/i

// A single sitting is capped at four hours. Longer material is not refused —
// it is cut into parts of at most this length, the way a course splits a long
// recording into lectures.
export const MAX_VIDEO_SECONDS = 4 * 60 * 60

const clock = (seconds) => {
  const total = Math.max(0, Math.round(seconds))
  const h = Math.floor(total / 3600)
  const m = Math.floor((total % 3600) / 60)
  return h > 0 ? `${h}h ${String(m).padStart(2, '0')}m` : `${m}m`
}

/**
 * Splits a duration into consecutive parts of at most MAX_VIDEO_SECONDS.
 * A video within the cap yields a single part covering the whole thing, so
 * callers never need a separate path for short videos.
 */
export function videoParts(durationSeconds) {
  const total = Number(durationSeconds) || 0
  if (total <= 0) return [{ index: 0, start: 0, end: 0 }]

  const count = Math.ceil(total / MAX_VIDEO_SECONDS)
  return Array.from({ length: count }, (_, index) => ({
    index,
    start: index * MAX_VIDEO_SECONDS,
    end: Math.min((index + 1) * MAX_VIDEO_SECONDS, total),
  }))
}

// Which part a resume position falls inside.
export const partForPosition = (parts, position) => {
  const at = Number(position) || 0
  const found = parts.findIndex((part) => at >= part.start && at < part.end)
  return found === -1 ? 0 : found
}

// A playlist URL carries its id in ?list=. Reading it here means a playlist
// plays inside the session like any other video, instead of sending the student
// out to YouTube.
export function playlistIdFrom(value) {
  const raw = String(value || '')
  if (!raw) return ''
  const match = raw.match(/[?&]list=([A-Za-z0-9_-]+)/)
  return match ? match[1] : ''
}

/**
 * Plays one session video — or a whole playlist — and reports how far it has
 * been watched.
 *
 * `onPosition` fires often while playing — the caller is expected to throttle
 * before writing anything. `onEnded` fires once when playback finishes.
 */
export function SessionVideo({ video, startAt = 0, onPosition, onEnded }) {
  const containerRef = useRef(null)
  const [failed, setFailed] = useState(false)

  const playlistId = playlistIdFrom(video?.url) || (video?.playlist_id ?? '')
  const isYouTube = String(video?.provider || '').toLowerCase() === 'youtube'
    && (video?.video_id || playlistId)
  const isFile = !isYouTube && FILE_PATTERN.test(String(video?.url || ''))
  const duration = Number(video?.duration_seconds) || 0
  const parts = useMemo(() => videoParts(duration), [duration])
  const split = parts.length > 1
  const [activePart, setActivePart] = useState(() => partForPosition(parts, startAt))
  const part = parts[activePart] || parts[0]

  useEffect(() => {
    if (!isYouTube || !containerRef.current) return undefined

    let player = null
    let poll = null
    let cancelled = false

    // YT.Player REPLACES the element it is given with an iframe, and destroy()
    // then removes it. Handing it a node React owns leaves React holding a
    // reference to something no longer in the DOM, and the next unmount throws
    // removeChild — which blanks the page. So the player gets a child element
    // created here, which React never knows about and this effect removes.
    // StrictMode runs this effect twice in development. Clearing the container
    // first means the second run cannot leave the first run's iframe behind as
    // a second, half-dead player.
    containerRef.current.innerHTML = ''
    const mount = document.createElement('div')
    mount.className = 'h-full w-full'
    containerRef.current.appendChild(mount)

    loadYouTubeApi()
      .then((YT) => {
        if (cancelled || !mount.isConnected) return
        // A playlist is handed to the API as listType/list; a single video as
        // videoId. Either way playback stays inside this modal.
        // A split video is the same source played between two offsets, so the
        // part boundaries go straight to the player. Resuming inside a part
        // starts there; otherwise the part starts at its own beginning.
        const resumeInPart = startAt > part.start && startAt < part.end ? startAt : part.start
        const base = {
          rel: 0,
          modestbranding: 1,
          start: Math.max(0, Math.round(resumeInPart)),
          ...(split && part.end ? { end: Math.round(part.end) } : {}),
        }
        // With a known video id, play that video and pass `list` so the playlist
        // stays available beside it. listType is only for the case where there
        // is no video to start from — combining the two gives a black player.
        const playerVars = video.video_id
          ? { ...base, ...(playlistId ? { list: playlistId } : {}) }
          : { ...base, listType: 'playlist', list: playlistId }

        player = new YT.Player(mount, {
          ...(video.video_id ? { videoId: video.video_id } : {}),
          playerVars,
          events: {
            onReady: () => {
              // The API exposes no timeupdate event, so position is sampled.
              // The hook above decides how rarely that reaches the server.
              poll = setInterval(() => {
                const seconds = player?.getCurrentTime?.()
                if (typeof seconds === 'number') onPosition?.(seconds)
              }, 1000)
            },
            onStateChange: (event) => {
              if (event.data !== window.YT?.PlayerState?.ENDED) return
              // Finishing a part moves to the next one; finishing the last part
              // is what actually ends the video.
              if (activePart < parts.length - 1) setActivePart(activePart + 1)
              else onEnded?.()
            },
            // A removed, private or mistyped video reports an error rather than
            // failing to load, so it falls back here instead of leaving the
            // student looking at YouTube's own error screen.
            onError: () => { if (!cancelled) setFailed(true) },
          },
        })
      })
      .catch(() => { if (!cancelled) setFailed(true) })

    return () => {
      cancelled = true
      if (poll) clearInterval(poll)
      try { player?.destroy?.() } catch { /* already gone */ }
      // Remove only this run's mount. Whatever the API left behind is ours to
      // clear, not React's — React never knew about this node.
      mount.remove()
    }
    // startAt is deliberately not a dependency: it seeds the player once, and
    // re-running on every position change would restart playback.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isYouTube, playlistId, video?.video_id, activePart, part.start, part.end, split, parts.length, onPosition, onEnded])

  if (!video) {
    return (
      <div className="grid h-64 place-items-center rounded-xl border border-slate-200 bg-slate-50 text-xs font-semibold text-slate-400">
        No video is attached to this session.
      </div>
    )
  }

  if (isFile) {
    return (
      <video
        src={video.url}
        controls
        className="w-full rounded-xl border border-slate-200 bg-black"
        onLoadedMetadata={(event) => { if (startAt > 0) event.currentTarget.currentTime = startAt }}
        onTimeUpdate={(event) => onPosition?.(event.currentTarget.currentTime)}
        onEnded={() => onEnded?.()}
      />
    )
  }

  if (failed) {
    return (
      <div className="grid h-64 place-items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 px-6 text-center">
        <p className="text-xs font-semibold text-slate-500">This video could not be loaded here.</p>
        {/* noopener only: noreferrer would strip the Referer that sanctum needs
            if the link ever points back at our own API. */}
        <a href={video.url} target="_blank" rel="noopener" className="text-xs font-bold text-mint-500">
          Open it in a new tab
        </a>
      </div>
    )
  }

  if (isYouTube) {
    return (
      <div className="space-y-2">
        <div className="aspect-video w-full overflow-hidden rounded-xl border border-slate-200 bg-black">
          <div ref={containerRef} className="h-full w-full" />
        </div>

        {/* Only shown when the material actually had to be cut up; a video
            inside the cap is one part and needs no chooser. */}
        {split && (
          <div className="flex flex-wrap gap-1.5">
            {parts.map((entry) => (
              <button
                key={entry.index}
                type="button"
                onClick={() => setActivePart(entry.index)}
                className={`rounded-lg border px-2.5 py-1.5 text-[11px] font-bold transition ${
                  entry.index === activePart
                    ? 'border-mint-400 bg-teal-50 text-mint-600'
                    : 'border-slate-200 bg-white text-slate-600 hover:border-slate-300'
                }`}
              >
                Part {entry.index + 1}
                <span className="ml-1 font-semibold text-slate-400">
                  {clock(entry.start)}–{clock(entry.end)}
                </span>
              </button>
            ))}
          </div>
        )}
      </div>
    )
  }

  return (
    <div className="grid h-64 place-items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 px-6 text-center">
      <p className="text-xs font-semibold text-slate-500">This video cannot be played in the portal.</p>
      <a href={video.url} target="_blank" rel="noopener" className="text-xs font-bold text-mint-500">Open it in a new tab</a>
    </div>
  )
}
