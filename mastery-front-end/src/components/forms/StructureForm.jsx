import { ChevronDown, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { createAcademicStructure, notifyAcademicStructureChanged } from '../../api/portal'
import { Modal } from '../ui'

export const StructureForm = ({ open, onClose, onCreated }) => {
  const [diploma, setDiploma] = useState('')
  const [sessions, setSessions] = useState([''])
  const [showSessions, setShowSessions] = useState(false)
  const [error, setError] = useState('')
  const [submitting, setSubmitting] = useState(false)

  if (!open) return null

  const resetAndClose = () => {
    setDiploma('')
    setSessions([''])
    setShowSessions(false)
    setError('')
    setSubmitting(false)
    onClose()
  }

  const submit = async (event) => {
    event.preventDefault()
    const name = diploma.trim()
    const sessionNames = sessions.map((item) => item.trim()).filter(Boolean)
    if (!name) {
      setError('Enter the diploma name.')
      return
    }
    if (name.length > 25 || sessionNames.some((sessionName) => sessionName.length > 25)) {
      setError('Diploma and session names cannot exceed 25 characters.')
      return
    }
    if (showSessions && !sessionNames.length) {
      setError('Add at least one session, or hide sessions and save the diploma only.')
      return
    }

    setSubmitting(true)
    setError('')
    const payload = {
      name,
      title: name,
      type: 'diploma',
      sessions: sessionNames.map((title, index) => ({ title, order: index + 1 })),
    }

    try {
      const response = await createAcademicStructure(payload)
      const created = response?.data?.data ?? response?.data
      if (created) onCreated(created)
      notifyAcademicStructureChanged()
      resetAndClose()
    } catch (requestError) {
      setError(requestError.message || 'Unable to create this diploma.')
      setSubmitting(false)
    }
  }

  return (
    <Modal title="Add diploma" onClose={resetAndClose}>
      <form onSubmit={submit} className="space-y-4 bg-white">
        <label className="block text-xs font-bold text-slate-700">
          Diploma name
          <input required maxLength={25} value={diploma} onChange={(event) => setDiploma(event.target.value)} placeholder="e.g. Data Analysis Diploma" className="mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400" />
          <span className="mt-1 block text-[10px] font-medium text-slate-400">{diploma.length}/25 characters</span>
        </label>
        <button type="button" onClick={() => setShowSessions((value) => !value)} className="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-xs font-bold text-slate-700">
          <ChevronDown size={14} className={showSessions ? 'rotate-180' : ''} />
          {showSessions ? 'Hide sessions' : 'Show sessions'}
        </button>
        {showSessions && (
          <div className="space-y-2">
            <div className="mb-1 flex items-center justify-between">
              <p className="text-xs font-bold text-slate-700">Sessions to teach</p>
              <button type="button" onClick={() => setSessions((current) => [...current, ''])} className="inline-flex items-center gap-1 text-[11px] font-bold text-slate-700">
                <Plus size={13} /> Add session
              </button>
            </div>
            {sessions.map((session, index) => (
              <div key={index} className="flex gap-2">
                <input
                  maxLength={25}
                  value={session}
                  onChange={(event) => setSessions((current) => current.map((item, itemIndex) => itemIndex === index ? event.target.value : item))}
                  placeholder={`Session ${String(index + 1).padStart(2, '0')} title`}
                  className="h-10 flex-1 rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-slate-400"
                />
                {sessions.length > 1 && (
                  <button type="button" onClick={() => setSessions((current) => current.filter((_, itemIndex) => itemIndex !== index))} className="grid h-10 w-10 place-items-center rounded-xl border border-slate-200 bg-white text-slate-400 hover:text-slate-700" aria-label="Remove session">
                    <Trash2 size={14} />
                  </button>
                )}
              </div>
            ))}
          </div>
        )}
        {error && <p className="text-xs font-semibold text-rose-600">{error}</p>}
        <div className="flex justify-end gap-2 pt-1">
          <button type="button" onClick={resetAndClose} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700">Cancel</button>
          <button type="submit" disabled={submitting} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60">{submitting ? 'Saving…' : 'Save diploma'}</button>
        </div>
      </form>
    </Modal>
  )
}
