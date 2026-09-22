import { Check, Loader2, Tag } from 'lucide-react'
import { useEffect, useState } from 'react'
import { listTopics, setSessionTopics } from '../../api/instructor'

/**
 * What a session teaches.
 *
 * Mastery is measured per topic and the daily planner picks work by topic, so
 * a session with no topic is invisible to both: it can carry a video and a full
 * set of materials and still never be scheduled, and a student's score on it
 * has nowhere to land. Until now this could only be set by a seeder — the
 * endpoint existed, and nothing in the app called it.
 */
export default function SessionTopics({ session, onSaved }) {
  const attached = Array.isArray(session.topics) ? session.topics : []
  const [options, setOptions] = useState([])
  const [selected, setSelected] = useState(() => attached.map((topic) => topic.id))
  const [editing, setEditing] = useState(false)
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => {
    setSelected(attached.map((topic) => topic.id))
    // Only when the session itself changes; a re-render must not discard a
    // selection the instructor is part-way through making.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [session.id])

  useEffect(() => {
    if (!editing || options.length) return
    listTopics()
      .then(setOptions)
      .catch(() => setError('Topics could not be loaded.'))
  }, [editing, options.length])

  const save = async () => {
    if (!selected.length) {
      setError('Pick at least one topic, or cancel.')
      return
    }
    setSaving(true)
    setError('')
    try {
      await setSessionTopics(session.id, selected)
      setEditing(false)
      onSaved?.()
    } catch (err) {
      setError(err?.message || 'The topics could not be saved.')
    } finally {
      setSaving(false)
    }
  }

  const toggle = (id) => setSelected((current) => (
    current.includes(id) ? current.filter((value) => value !== id) : [...current, id]
  ))

  if (!editing) {
    return (
      <div className="flex flex-wrap items-center gap-2">
        <span className="grid h-7 w-7 shrink-0 place-items-center rounded-lg bg-violet-50 text-violet-600">
          <Tag size={14} />
        </span>
        {attached.length ? attached.map((topic) => (
          <span key={topic.id} className="rounded-lg bg-violet-50 px-2.5 py-1 text-[11px] font-bold text-violet-700">
            {topic.name}
          </span>
        )) : (
          <span className="text-[11px] text-slate-400">
            No topic yet — this session cannot be planned or scored.
          </span>
        )}
        <button
          type="button"
          onClick={() => setEditing(true)}
          className="text-[11px] font-bold text-teal-700 hover:text-teal-800"
        >
          {attached.length ? 'Change' : 'Set topic'}
        </button>
      </div>
    )
  }

  return (
    <div className="rounded-xl border border-slate-200 p-3">
      <p className="text-[11px] font-bold uppercase tracking-wide text-slate-500">Topics this session teaches</p>

      {!options.length && !error && (
        <p className="mt-2 flex items-center gap-2 text-[11px] text-slate-500">
          <Loader2 size={12} className="animate-spin" />Loading topics…
        </p>
      )}

      <div className="mt-2 flex flex-wrap gap-1.5">
        {options.map((topic) => {
          const on = selected.includes(topic.id)
          return (
            <button
              key={topic.id}
              type="button"
              onClick={() => toggle(topic.id)}
              className={`inline-flex items-center gap-1 rounded-lg px-2.5 py-1 text-[11px] font-bold transition ${
                on ? 'bg-violet-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'}`}
            >
              {on && <Check size={11} />}{topic.name}
            </button>
          )
        })}
      </div>

      {error && <p className="mt-2 text-[11px] font-semibold text-rose-600">{error}</p>}

      <div className="mt-3 flex gap-2">
        <button
          type="button"
          onClick={save}
          disabled={saving}
          className="rounded-lg bg-teal-700 px-3 py-1.5 text-[11px] font-bold text-white transition hover:bg-teal-800 disabled:bg-slate-300"
        >
          {saving ? 'Saving…' : 'Save topics'}
        </button>
        <button
          type="button"
          onClick={() => { setEditing(false); setError(''); setSelected(attached.map((t) => t.id)) }}
          className="text-[11px] font-bold text-slate-500"
        >
          Cancel
        </button>
      </div>
    </div>
  )
}
