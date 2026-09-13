import { useEffect, useRef, useState } from 'react'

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

// Session material is not meant to be a full day of footage. Anything past this
// is treated as the wrong thing to embed in a study session and is offered as a
// link instead.
export const MAX_VIDEO_SECONDS = 4 * 60 * 60

const hours = (seconds) => Math.round((seconds / 3600) * 10) / 10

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
  const tooLong = duration > MAX_VIDEO_SECONDS

  useEffect(() => {
    if (!isYouTube || tooLong || !containerRef.current) return undefined

    let player = null
    let poll = null
    let cancelled = false

    // YT.Player REPLACES the element it is given with an iframe, and destroy()
    // then removes it. Handing it a node React owns leaves React holding a
    // reference to something no longer in the DOM, and the next unmount throws
    // removeChild — which blanks the page. So the player gets a child element
    // created here, which React never knows about and this effect removes.
    const mount = document.createElement('div')
    mount.className = 'h-full w-full'
    containerRef.current?.appendChild(mount)

    loadYouTubeApi()
      .then((YT) => {
        if (cancelled || !mount.isConnected) return
        // A playlist is handed to the API as listType/list; a single video as
        // videoId. Either way playback stays inside this modal.
        const base = { rel: 0, modestbranding: 1, start: Math.max(0, Math.round(startAt)) }
        player = new YT.Player(mount, {
          ...(playlistId
            ? { playerVars: { ...base, listType: 'playlist', list: playlistId } }
            : { videoId: video.video_id, playerVars: base }),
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
              if (event.data === window.YT?.PlayerState?.ENDED) onEnded?.()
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
      // Whatever the API left behind is ours to clear, not React's.
      if (containerRef.current) containerRef.current.innerHTML = ''
    }
    // startAt is deliberately not a dependency: it seeds the player once, and
    // re-running on every position change would restart playback.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isYouTube, tooLong, playlistId, video?.video_id, onPosition, onEnded])

  if (!video) {
    return (
      <div className="grid h-64 place-items-center rounded-xl border border-slate-200 bg-slate-50 text-xs font-semibold text-slate-400">
        No video is attached to this session.
      </div>
    )
  }

  // Checked before every player branch so the cap holds for a direct media file
  // and a playlist just as much as for a single YouTube video.
  if (tooLong) {
    return (
      <div className="grid h-64 place-items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 px-6 text-center">
        <p className="text-xs font-semibold text-slate-500">
          This video is {hours(duration)} hours long. Sessions play videos up to {MAX_VIDEO_SECONDS / 3600} hours here.
        </p>
        <a href={video.url} target="_blank" rel="noopener" className="text-xs font-bold text-mint-500">
          Open it in a new tab
        </a>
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
    return <div className="aspect-video w-full overflow-hidden rounded-xl border border-slate-200 bg-black"><div ref={containerRef} className="h-full w-full" /></div>
  }

  return (
    <div className="grid h-64 place-items-center gap-2 rounded-xl border border-slate-200 bg-slate-50 px-6 text-center">
      <p className="text-xs font-semibold text-slate-500">This video cannot be played in the portal.</p>
      <a href={video.url} target="_blank" rel="noopener" className="text-xs font-bold text-mint-500">Open it in a new tab</a>
    </div>
  )
}
