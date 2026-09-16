import { Download, FileSpreadsheet, Upload } from 'lucide-react'
import { useState } from 'react'
import { importUsersCsv } from '../api/portal'
import { EmptyState, PageIntro, Panel, Pill, SectionHeader, StatCard } from '../components/ui'
import { CAPABILITY } from '../context/permissions'
import { useUser } from '../context/UserContext'
import { downloadUserCsvTemplate } from '../domain/userCsvTemplate'

const RESULT_KEY = 'mastery.user_csv_import.result'
const ERROR_KEY = 'mastery.user_csv_import.error'

const formatStamp = (iso) => {
  if (!iso) return { date: '—', time: '—' }
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return { date: '—', time: '—' }
  const day = String(date.getDate()).padStart(2, '0')
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const year = date.getFullYear()
  let hours = date.getHours()
  const minutes = String(date.getMinutes()).padStart(2, '0')
  const period = hours >= 12 ? 'PM' : 'AM'
  hours = hours % 12 || 12
  return {
    date: `${day}/${month}/${year}`,
    time: `${String(hours).padStart(2, '0')}:${minutes} ${period}`,
  }
}

const dash = (value) => (value && value !== '' ? value : '-')

const resultTone = (status) => {
  if (status === 'imported') return 'mint'
  if (status === 'updated') return 'violet'
  if (status === 'skipped') return 'amber'
  return 'rose'
}

const readStored = (key, fallback) => {
  try {
    const raw = sessionStorage.getItem(key)
    if (!raw) return fallback
    return JSON.parse(raw)
  } catch {
    return fallback
  }
}

const writeStored = (key, value) => {
  try {
    if (value === null || value === '') sessionStorage.removeItem(key)
    else sessionStorage.setItem(key, JSON.stringify(value))
  } catch {
    /* ignore quota */
  }
}

export default function UserCsvImport() {
  const { can } = useUser()
  const canImport = can(CAPABILITY.USER_IMPORT)
  const [file, setFile] = useState(null)
  const [password, setPassword] = useState('')
  const [error, setError] = useState(() => readStored(ERROR_KEY, ''))
  const [submitting, setSubmitting] = useState(false)
  const [result, setResult] = useState(() => readStored(RESULT_KEY, null))

  const resetFile = () => {
    setFile(null)
    setPassword('')
    setError('')
    writeStored(ERROR_KEY, '')
  }

  const applyError = (message) => {
    setError(message)
    writeStored(ERROR_KEY, message || '')
  }

  const applyResult = (payload) => {
    setResult(payload)
    writeStored(RESULT_KEY, payload)
  }

  const submit = async (event) => {
    event.preventDefault()
    if (!canImport || submitting) return
    if (!file) {
      applyError('Choose a CSV or Excel file first.')
      return
    }
    const fileName = file.name.toLowerCase()
    if (!fileName.endsWith('.csv') && !fileName.endsWith('.xlsx')) {
      applyError('Only .csv and .xlsx files are accepted.')
      return
    }

    setSubmitting(true)
    applyError('')
    const formData = new FormData()
    formData.append('file', file)
    formData.append('csv', file)
    if (password.trim()) formData.append('password', password.trim())

    try {
      const payload = await importUsersCsv(formData)
      applyResult(payload)
      if (!payload.imported_count && (payload.errors || []).length) {
        applyError(payload.message || 'No users were imported. Check the row details below.')
      }
    } catch (failure) {
      applyError(failure.message || 'User CSV import failed. Check the file and try again.')
    } finally {
      setSubmitting(false)
    }
  }

  if (!canImport) {
    return (
      <div className="animate-in">
        <PageIntro title="CSV user import" description="Only Academic Administrators and System Administrators can import users." />
        <EmptyState icon={FileSpreadsheet} title="No import access" description="Your role cannot upload a user CSV." />
      </div>
    )
  }

  const summary = result || {
    total_rows: 0,
    imported_count: 0,
    updated_count: 0,
    skipped_count: 0,
    duplicate_count: 0,
    failed_count: 0,
    status: '',
  }
  const rows = result?.results?.length
    ? result.results
    : (result?.errors || []).map((item) => ({
      row: item.row,
      email: item.email,
      status: 'failed',
      message: item.message,
    }))

  return (
    <div className="animate-in">
      <PageIntro
        title="CSV user import"
        description="Create users from a CSV or Excel file, or update existing accounts (status, role, password, and academic scope)."
        action={(
          <button type="button" onClick={downloadUserCsvTemplate} className="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700">
            <Download size={14} /> Download template
          </button>
        )}
      />

      <Panel className="mb-6">
        <SectionHeader title="Upload file" subtitle="Required headers: name, email, role. Optional: status, password, diploma, academic_scope (group or diploma name, or UUID). Accepts .csv and .xlsx." />
        <form onSubmit={submit} className="space-y-4 px-5 pb-5 sm:px-6">
          <label className="block text-xs font-bold text-slate-600">
            users.csv / users.xlsx
            <input
              type="file"
              accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
              disabled={submitting}
              onChange={(event) => {
                setFile(event.target.files?.[0] || null)
                applyError('')
              }}
              className="mt-1.5 w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-teal-50 file:px-3 file:py-2 file:text-xs file:font-bold file:text-teal-800 disabled:opacity-60"
            />
          </label>
          {file && <p className="text-[11px] font-semibold text-slate-500">{file.name}</p>}
          <label className="block text-xs font-bold text-slate-600">
            Default password (optional)
            <input
              type="password"
              value={password}
              disabled={submitting}
              autoComplete="new-password"
              onChange={(event) => setPassword(event.target.value)}
              className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2 text-sm text-ink-950 disabled:opacity-60"
              placeholder="Used when the file has no password column"
            />
          </label>
          <p className="text-[11px] leading-5 text-slate-500">
            Roles: student, instructor, content reviewer, Academic Administrator, System Administrator.
            Status: active or inactive. Existing emails are updated. Students and instructors may set diploma and academic_scope (group name like Cohort A, group UUID, or a diploma name).
            Password: 8–15 characters with uppercase, lowercase, number, and a symbol (@$!%*?&#). Leave blank to generate a password for new users or keep the current password when updating.
          </p>
          {error && <p className="text-xs font-semibold text-rose-600">{error}</p>}
          <div className="flex flex-wrap justify-end gap-2 pt-1">
            <button type="button" onClick={resetFile} disabled={submitting} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-600 disabled:opacity-60">Clear</button>
            <button type="submit" disabled={submitting || !file} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:cursor-not-allowed disabled:opacity-60">
              <Upload size={14} /> {submitting ? 'Importing…' : 'Validate & import'}
            </button>
          </div>
        </form>
      </Panel>

      <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-6">
        <StatCard icon={FileSpreadsheet} label="Total rows" value={String(summary.total_rows || 0)} hint={summary.status || 'Data rows excluding header'} />
        <StatCard icon={Upload} label="Imported" value={String(summary.imported_count || 0)} hint="New accounts created" tone="violet" />
        <StatCard icon={FileSpreadsheet} label="Updated" value={String(summary.updated_count || 0)} hint="Existing accounts changed" tone="violet" />
        <StatCard icon={FileSpreadsheet} label="Skipped" value={String(summary.skipped_count || 0)} hint="Intentionally skipped rows" tone="amber" />
        <StatCard icon={FileSpreadsheet} label="Duplicates" value={String(summary.duplicate_count || 0)} hint="Repeated emails in this file" tone="amber" />
        <StatCard icon={FileSpreadsheet} label="Failed" value={String(summary.failed_count || 0)} hint="Validation or save errors" tone="blue" />
      </div>
      <Panel>
        <SectionHeader title="Row results" subtitle="Each CSV data row is reported independently. Passwords are never shown." />
        {!rows.length ? (
          <p className="px-5 pb-5 text-sm text-slate-500 sm:px-6">
            {result ? 'Every processed row was imported.' : 'Import a file to see row-level results here.'}
          </p>
        ) : (
          <div className="overflow-x-auto px-5 pb-5 sm:px-6">
            <table className="min-w-full text-left text-xs">
              <thead>
                <tr className="border-b border-slate-200 text-[10px] font-bold uppercase tracking-wide text-slate-500">
                  <th className="py-2 pr-3">#</th>
                  <th className="py-2 pr-3">CSV row</th>
                  <th className="py-2 pr-3">Email</th>
                  <th className="py-2 pr-3">Role</th>
                  <th className="py-2 pr-3">Status</th>
                  <th className="py-2 pr-3">Diploma</th>
                  <th className="py-2 pr-3">Academic scope</th>
                  <th className="py-2 pr-3">Result</th>
                  <th className="py-2 pr-3">Reason</th>
                  <th className="py-2 pr-3">Date</th>
                  <th className="py-2">Time</th>
                </tr>
              </thead>
              <tbody>
                {rows.map((item, index) => {
                  const stamp = formatStamp(item.processed_at)
                  return (
                    <tr key={`${item.row}-${item.email}-${index}`} className="border-b border-slate-100">
                      <td className="py-2.5 pr-3 font-bold text-ink-950">{index + 1}</td>
                      <td className="py-2.5 pr-3 font-bold text-ink-950">{item.row}</td>
                      <td className="py-2.5 pr-3 text-slate-700">{item.email || '—'}</td>
                      <td className="py-2.5 pr-3 text-slate-700">{dash(item.role)}</td>
                      <td className="py-2.5 pr-3 text-slate-700">{dash(item.account_status)}</td>
                      <td className="py-2.5 pr-3 text-slate-700">{dash(item.diploma)}</td>
                      <td className="py-2.5 pr-3 text-slate-700">{dash(item.academic_scope)}</td>
                      <td className="py-2.5 pr-3"><Pill tone={resultTone(item.status)}>{item.status}</Pill></td>
                      <td className="py-2.5 pr-3 text-slate-600">{item.message || (item.status === 'imported' ? 'created Successfully' : '—')}</td>
                      <td className="py-2.5 pr-3 text-slate-600">{stamp.date}</td>
                      <td className="py-2.5 text-slate-600">{stamp.time}</td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
        )}
      </Panel>
    </div>
  )
}
