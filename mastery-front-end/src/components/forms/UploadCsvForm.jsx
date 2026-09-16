import { useState } from 'react'
import { importUsersCsv } from '../../api/portal'
import { downloadUserCsvTemplate } from '../../domain/userCsvTemplate'
import { Modal } from '../ui'

export const UploadCsvForm = ({ open, onClose, onImported }) => {
  const [file, setFile] = useState(null)
  const [password, setPassword] = useState('')
  const [error, setError] = useState('')
  const [summary, setSummary] = useState('')
  const [rowErrors, setRowErrors] = useState([])
  const [submitting, setSubmitting] = useState(false)

  if (!open) return null

  const resetAndClose = () => {
    setFile(null)
    setPassword('')
    setError('')
    setSummary('')
    setRowErrors([])
    setSubmitting(false)
    onClose()
  }

  const submit = async (event) => {
    event.preventDefault()
    if (submitting) return
    if (!file) {
      setError('Choose a CSV or Excel file first.')
      return
    }
    const fileName = file.name.toLowerCase()
    if (!fileName.endsWith('.csv') && !fileName.endsWith('.xlsx')) {
      setError('Only .csv and .xlsx files are accepted.')
      return
    }

    setSubmitting(true)
    setError('')
    setSummary('')
    setRowErrors([])
    const formData = new FormData()
    formData.append('file', file)
    formData.append('csv', file)
    if (password.trim()) formData.append('password', password.trim())

    try {
      const result = await importUsersCsv(formData)
      const errors = result.errors || []
      setRowErrors(errors)
      if (!result.items.length) {
        setError(result.message || 'No users were imported. Check name, email, and role columns.')
        setSubmitting(false)
        return
      }
      onImported?.(result.items)
      const imported = Number(result.imported_count || 0)
      const updated = Number(result.updated_count || 0)
      const skipped = Number(result.skipped_count || 0)
      const duplicates = Number(result.duplicate_count || skipped)
      const failed = Number(result.failed_count || 0)
      if (skipped || failed || updated) {
        setSummary(`${imported} imported. ${updated} updated. ${skipped} skipped. ${duplicates} duplicates. ${failed} failed.`)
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
          users.csv / users.xlsx
          <input type="file" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" disabled={submitting} onChange={(event) => setFile(event.target.files?.[0] || null)} className="mt-1.5 w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-teal-50 file:px-3 file:py-2 file:text-xs file:font-bold file:text-teal-800 disabled:opacity-60" />
        </label>
        <label className="block text-xs font-bold text-slate-600">
          Default password (optional)
          <input type="password" value={password} disabled={submitting} autoComplete="new-password" onChange={(event) => setPassword(event.target.value)} className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm text-ink-950 disabled:opacity-60" placeholder="Used when the file has no password column" />
        </label>
        <p className="text-[11px] text-slate-500">Expected columns: name, email, role, status, password, diploma, academic_scope. Existing emails are updated. Group names like Cohort A are matched to groups in the system.</p>
        <button type="button" onClick={downloadUserCsvTemplate} className="text-[11px] font-bold text-teal-700">
          Download CSV template
        </button>
        {error && <p className="text-xs font-semibold text-rose-600">{error}</p>}
        {summary && <p className="text-xs font-semibold text-teal-700">{summary}</p>}
        {!!rowErrors.length && (
          <ul className="max-h-40 space-y-1 overflow-auto rounded-xl bg-rose-50 px-3 py-2 text-[11px] font-semibold text-rose-700">
            {rowErrors.map((item) => (
              <li key={`${item.row}-${item.email}`}>Row {item.row}{item.email ? ` (${item.email})` : ''}: {item.message}</li>
            ))}
          </ul>
        )}
        <div className="flex justify-end gap-2 pt-1">
          <button type="button" onClick={resetAndClose} disabled={submitting} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-600 disabled:opacity-60">Cancel</button>
          <button type="submit" disabled={submitting || !file} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:cursor-not-allowed disabled:opacity-60">{submitting ? 'Importing…' : 'Validate & import'}</button>
        </div>
      </form>
    </Modal>
  )
}
