import { useState } from 'react'
import { importUsersCsv } from '../../api/portal'
import { Modal } from '../ui'

export const UploadCsvForm = ({ open, onClose, onImported }) => {
  const [file, setFile] = useState(null)
  const [error, setError] = useState('')
  const [summary, setSummary] = useState('')
  const [submitting, setSubmitting] = useState(false)

  if (!open) return null

  const resetAndClose = () => {
    setFile(null)
    setError('')
    setSummary('')
    setSubmitting(false)
    onClose()
  }

  const submit = async (event) => {
    event.preventDefault()
    if (!file) {
      setError('Choose a CSV file first.')
      return
    }
    if (!file.name.toLowerCase().endsWith('.csv')) {
      setError('Only .csv files are accepted.')
      return
    }

    setSubmitting(true)
    setError('')
    setSummary('')
    const formData = new FormData()
    formData.append('file', file)
    formData.append('csv', file)

    try {
      const result = await importUsersCsv(formData)
      const skippedNotes = (result.errors || []).slice(0, 3).map((item) => `Row ${item.row}: ${item.message}`).join(' ')
      if (!result.items.length) {
        setError(result.message || skippedNotes || 'No users were imported. Check name, email, and role columns.')
        setSubmitting(false)
        return
      }
      onImported?.(result.items)
      if (result.skipped_count) {
        setSummary(`${result.imported_count} imported. ${result.skipped_count} skipped. ${skippedNotes}`)
        setSubmitting(false)
        return
      }
      resetAndClose()
    } catch (failure) {
      setError(failure.message || 'User CSV import is not available on the server. Add users from System Users instead.')
      setSubmitting(false)
    }
  }

  return (
    <Modal title="Import users from CSV" onClose={resetAndClose}>
      <form onSubmit={submit} className="space-y-4">
        <label className="block text-xs font-bold text-slate-600">
          users.csv
          <input type="file" accept=".csv,text/csv" onChange={(event) => setFile(event.target.files?.[0] || null)} className="mt-1.5 w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-teal-50 file:px-3 file:py-2 file:text-xs file:font-bold file:text-teal-800" />
        </label>
        <p className="text-[11px] text-slate-500">Expected columns: name, email, role, status, academic_scope. Invalid rows are skipped and valid rows are still imported.</p>
        {error && <p className="text-xs font-semibold text-rose-600">{error}</p>}
        {summary && <p className="text-xs font-semibold text-teal-700">{summary}</p>}
        <div className="flex justify-end gap-2 pt-1">
          <button type="button" onClick={resetAndClose} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-600">Cancel</button>
          <button type="submit" disabled={submitting} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60">{submitting ? 'Importing…' : 'Validate & import'}</button>
        </div>
      </form>
    </Modal>
  )
}
