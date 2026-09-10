import { CalendarDays, Download, KeyRound, ListChecks, RefreshCw, Search, Settings2, ShieldAlert, ShieldX, Users } from 'lucide-react'
import { useCallback, useEffect, useRef, useState } from 'react'
import { exportAuditEvents, getSecurityOverview, listAuditEvents } from '../api/assessmentCore'
import { EmptyState, Modal, PageIntro, Panel, Pill, SectionHeader, StatCard, StatGridSkeleton, TableSkeleton } from '../components/ui'

const EMPTY_FILTERS = { search: '', event_type: '', outcome: '' }
const EMPTY_APPLIED_FILTERS = { date: '', email: '', search: '', action: '', event_type: '', outcome: '' }
const EMAIL_PATTERN = /[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i
const DATE_PATTERN = /\b\d{4}-\d{2}-\d{2}\b/

const formatAuditTimestamp = (value) => {
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return '—'
  return new Intl.DateTimeFormat('en-GB', { day: '2-digit', month: '2-digit', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true }).format(date).replace(/\b(am|pm)\b/i, (period) => period.toUpperCase())
}

const label = (value) => String(value || '—').replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())
const OUTCOME_OPTIONS = [
  { value: 'success', label: 'Success', tone: 'mint', eventTypes: ['authentication', 'administrative_action'] },
  { value: 'failed', label: 'Failed', tone: 'rose', eventTypes: ['authentication'] },
  { value: 'denied', label: 'Denied', tone: 'amber', eventTypes: ['authorization_denied'] },
  { value: 'blocked', label: 'Blocked', tone: 'amber', eventTypes: ['authentication'] },
  { value: 'mfa_required', label: 'MFA required', tone: 'violet', eventTypes: ['authentication'] },
  { value: 'inactive', label: 'Inactive', tone: 'rose', eventTypes: ['authentication'] },
  { value: 'expired', label: 'Expired', tone: 'rose', eventTypes: ['authentication'] },
]
const outcomesForEventType = (eventType) => OUTCOME_OPTIONS.filter((option) => !eventType || option.eventTypes.includes(eventType))
const outcomeTone = (outcome) => OUTCOME_OPTIONS.find((option) => option.value === outcome)?.tone || 'slate'
const outcomeLabel = (outcome) => OUTCOME_OPTIONS.find((option) => option.value === outcome)?.label || label(outcome)
const auditUser = (event) => event.user?.email || (event.metadata?.email ? `Attempted: ${event.metadata.email}` : 'Unknown')

function sanitizeAuditSearch(value) {
  let next = String(value || '').replace(/[^A-Za-z0-9\u0600-\u06FF\s@_.-]/g, '').slice(0, 30)
  let dots = 0
  let symbols = 0
  next = [...next].filter((character) => {
    if (character === '.') { dots += 1; return dots <= 2 }
    if (['@', '_', '-'].includes(character)) { symbols += 1; return symbols <= 3 }
    return true
  }).join('')
  return next
}

function parseAuditSearch(value) {
  const search = String(value || '').trim()
  const email = search.match(EMAIL_PATTERN)?.[0] || ''
  const date = search.match(DATE_PATTERN)?.[0] || ''
  const name = search.replace(EMAIL_PATTERN, '').replace(DATE_PATTERN, '').trim().replace(/[,|]/g, '').trim()
  return { filters: { date, email, search: name } }
}

export default function SecurityAudit({ pageParams = {} }) {
  const [overview, setOverview] = useState({})
  const [events, setEvents] = useState([])
  const [filters, setFilters] = useState(EMPTY_FILTERS)
  const [applied, setApplied] = useState(EMPTY_APPLIED_FILTERS)
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [loadedPage, setLoadedPage] = useState(1)
  const [overviewError, setOverviewError] = useState('')
  const [auditError, setAuditError] = useState('')
  const [overviewLoading, setOverviewLoading] = useState(true)
  const [auditLoading, setAuditLoading] = useState(true)
  const [loadingMore, setLoadingMore] = useState(false)
  const [exporting, setExporting] = useState(false)
  const [selectedEvent, setSelectedEvent] = useState(null)
  const datePickerRef = useRef(null)

  const loadOverview = useCallback(async () => {
    setOverviewLoading(true)
    setOverviewError('')
    try { setOverview(await getSecurityOverview()) } catch (failure) { setOverviewError(failure.message || 'Unable to load the security overview.') } finally { setOverviewLoading(false) }
  }, [])

  const loadEvents = useCallback(async (nextFilters, pageNumber = 1, append = false) => {
    if (append) setLoadingMore(true)
    else setAuditLoading(true)
    setAuditError('')
    try {
      const audit = await listAuditEvents({ ...nextFilters, page: pageNumber, per_page: 10 })
      const nextItems = Array.isArray(audit?.items) ? audit.items : []
      setEvents((current) => append ? [...current, ...nextItems] : nextItems)
      setMeta(audit?.meta || { current_page: 1, last_page: 1, total: 0 })
      setLoadedPage(pageNumber)
    } catch (failure) {
      setAuditError(failure.message || 'Unable to load audit events.')
      setEvents([])
    } finally {
      setAuditLoading(false)
      setLoadingMore(false)
    }
  }, [])

  useEffect(() => { loadOverview() }, [loadOverview])
  useEffect(() => { loadEvents(applied) }, [applied, loadEvents])
  useEffect(() => {
    if (!pageParams.event_type && !pageParams.action) return
    setFilters((current) => ({ ...current, event_type: pageParams.event_type || '', outcome: '' }))
    setApplied({ ...EMPTY_APPLIED_FILTERS, event_type: pageParams.event_type || '', action: pageParams.action || '' })
  }, [pageParams.action, pageParams.event_type])

  const applyFilters = (event) => {
    event.preventDefault()
    const parsed = parseAuditSearch(filters.search)
    if (parsed.error) {
      setAuditError(parsed.error)
      return
    }
    setAuditError('')
    setApplied({ ...parsed.filters, event_type: filters.event_type, outcome: filters.outcome })
  }
  const resetFilters = () => { setFilters(EMPTY_FILTERS); setApplied(EMPTY_APPLIED_FILTERS) }
  const refresh = () => { loadOverview(); loadEvents(applied) }
  const showMore = () => loadEvents(applied, loadedPage + 1, true)
  const showLess = () => {
    setEvents((current) => current.slice(0, 10))
    setLoadedPage(1)
    setMeta((current) => ({ ...current, current_page: 1 }))
  }
  const setSearchDate = (date) => {
    setFilters((current) => {
      const currentDate = current.search.match(DATE_PATTERN)?.[0]
      const search = currentDate
        ? current.search.replace(currentDate, date)
        : [current.search.trim(), date].filter(Boolean).join(' ')

      return { ...current, search: sanitizeAuditSearch(search.trim()) }
    })
  }
  const openCalendar = () => {
    const picker = datePickerRef.current
    if (!picker) return
    if (typeof picker.showPicker === 'function') picker.showPicker()
    else picker.click()
  }

  const downloadPdf = async () => {
    setExporting(true)
    setAuditError('')
    try {
      const response = await exportAuditEvents(applied, 'pdf')
      const url = URL.createObjectURL(new Blob([response.data], { type: 'application/pdf' }))
      const anchor = document.createElement('a')
      anchor.href = url
      anchor.download = `mastery-audit-${new Date().toISOString().slice(0, 10)}.pdf`
      document.body.appendChild(anchor)
      anchor.click()
      anchor.remove()
      URL.revokeObjectURL(url)
    } catch (failure) {
      setAuditError(failure.response?.data?.message || 'Unable to export audit events.')
    } finally { setExporting(false) }
  }

  return (
    <div className="animate-in">
      <PageIntro title="Security & Audit" action={<button type="button" onClick={refresh} className="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold"><RefreshCw size={14} /> Refresh</button>} />
      {overviewLoading ? <StatGridSkeleton count={6} className="mb-6 xl:grid-cols-3" /> : <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-3"><StatCard icon={Users} label="Privileged users" value={String(overview.privileged_users || 0)} /><StatCard icon={KeyRound} label="MFA enrolled" value={String(overview.mfa_enrolled || 0)} tone="blue" /><StatCard icon={ListChecks} label="Authentication events · 24h" value={String(overview.authentication_events_24h || 0)} tone="violet" /><StatCard icon={ShieldAlert} label="Denied events · 24h" value={String(overview.denied_events_24h || 0)} tone="amber" /><StatCard icon={Settings2} label="Admin actions · 24h" value={String(overview.administrative_actions_24h || 0)} tone="violet" /><StatCard icon={ShieldX} label="Failed events · 24h" value={String(overview.failed_events_24h || 0)} tone="amber" /></div>}
      {overviewError && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{overviewError}</p>}

      <Panel className="mb-6"><details className="group"><summary className="cursor-pointer list-none px-5 py-5 sm:px-6"><SectionHeader title="Understanding audit data" subtitle="Every field supports an investigation. Open to see what each column means." /></summary><div className="grid gap-3 border-t border-slate-100 p-5 sm:grid-cols-2 lg:grid-cols-3 sm:p-6"><AuditField name="Timestamp" detail="The exact server time when the event occurred." /><AuditField name="User" detail="The account that performed the action, or attempted email when sign-in failed." /><AuditField name="Event type" detail="Authentication, denied access, or an administrative change." /><AuditField name="Attempted action" detail="The login, MFA, protected route, or admin change requested." /><AuditField name="Source IP" detail="The network address observed by the server." /><AuditField name="Outcome" detail="The final result: success, failed, denied, blocked, or another state." /></div></details></Panel>

      <Panel>
        <SectionHeader title="Audit events" subtitle={`Search the retained evidence${meta.total ? ` · ${meta.total} matching event${meta.total === 1 ? '' : 's'}` : ''}.`} action={<button type="button" onClick={downloadPdf} disabled={exporting} className="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-bold text-slate-700 disabled:opacity-50"><Download size={14} /> {exporting ? 'Preparing…' : 'Export PDF'}</button>} />
        <form onSubmit={applyFilters} className="grid gap-3 border-y border-slate-100 bg-slate-50 px-5 py-4 sm:grid-cols-2 xl:grid-cols-[minmax(0,1.6fr)_minmax(150px,.7fr)_minmax(150px,.7fr)_auto_auto] sm:px-6">
          <FilterLabel label="Search audit events"><div className="relative"><input type="search" maxLength={30} placeholder="Email" value={filters.search} onChange={(event) => setFilters((current) => ({ ...current, search: sanitizeAuditSearch(event.target.value) }))} className="filter-input pr-11" /><input ref={datePickerRef} type="date" value={filters.search.match(DATE_PATTERN)?.[0] || ''} min={overview.audit_min_date || undefined} max={overview.audit_max_date || undefined} onChange={(event) => setSearchDate(event.target.value)} className="sr-only" tabIndex={-1} /><button type="button" onClick={openCalendar} title="Choose date" aria-label="Choose audit date" className="absolute bottom-0 right-0 grid h-10 w-10 place-items-center rounded-r-lg text-slate-500 transition hover:bg-slate-100 hover:text-ink-950"><CalendarDays size={16} /></button></div></FilterLabel>
          <FilterLabel label="Event type"><select value={filters.event_type} onChange={(event) => { const eventType = event.target.value; setFilters((current) => ({ ...current, event_type: eventType, outcome: outcomesForEventType(eventType).some((option) => option.value === current.outcome) ? current.outcome : '' })) }} className="filter-input"><option value="">All types</option><option value="authentication">Authentication</option><option value="authorization_denied">Access denied</option><option value="administrative_action">Admin action</option></select></FilterLabel>
          <FilterLabel label="Outcome"><select value={filters.outcome} onChange={(event) => setFilters((current) => ({ ...current, outcome: event.target.value }))} className="filter-input"><option value="">All outcomes</option>{outcomesForEventType(filters.event_type).map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}</select></FilterLabel>
          <button type="submit" className="mt-auto inline-flex h-10 items-center justify-center gap-2 rounded-lg bg-ink-900 px-4 text-xs font-bold text-white"><Search size={14} /> Search</button><button type="button" onClick={resetFilters} className="mt-auto h-10 rounded-lg border border-slate-200 bg-white px-4 text-xs font-bold text-slate-700">Reset</button>
        </form>
        {auditError && <p className="mx-5 mt-5 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700 sm:mx-6">{auditError}</p>}
        {auditLoading ? <TableSkeleton rows={10} columns={7} className="p-5 sm:p-6" /> : !events.length ? <EmptyState icon={ListChecks} title="No matching audit events" description="No events match these filters yet. Try a wider date range or clear the filters." /> : <><div className="overflow-x-auto p-5 sm:p-6"><table className="w-full min-w-[960px] text-left text-xs"><thead className="uppercase tracking-wider text-slate-400"><tr><th className="pb-3">#</th><th className="pb-3">Timestamp</th><th className="pb-3">User</th><th className="pb-3">Event type</th><th className="pb-3">Attempted action</th><th className="pb-3">Source IP</th><th className="pb-3">Outcome</th></tr></thead><tbody className="divide-y divide-slate-100">{events.map((event, index) => <tr key={event.id} onClick={() => setSelectedEvent(event)} className="cursor-pointer transition hover:bg-slate-50"><td className="py-3 font-bold text-slate-400">{index + 1}</td><td className="whitespace-nowrap py-3 text-slate-500">{formatAuditTimestamp(event.timestamp)}</td><td className="py-3 font-semibold text-ink-950">{auditUser(event)}</td><td className="py-3 text-slate-600">{label(event.event_type)}</td><td className="py-3 text-slate-600">{event.action}</td><td className="py-3 text-slate-500">{event.source_address || '—'}</td><td className="py-3"><Pill tone={outcomeTone(event.outcome)}>{outcomeLabel(event.outcome)}</Pill></td></tr>)}</tbody></table></div>{(loadedPage > 1 || loadedPage < meta.last_page) && <div className="flex justify-center gap-2 border-t border-slate-100 px-5 py-4 sm:px-6">{loadedPage > 1 && <button type="button" onClick={showLess} className="inline-flex h-10 items-center gap-2 rounded-lg border border-slate-200 bg-white px-5 text-xs font-bold text-slate-700 transition hover:bg-slate-50">Show less</button>}{loadedPage < meta.last_page && <button type="button" disabled={loadingMore} onClick={showMore} className="inline-flex h-10 items-center gap-2 rounded-lg border border-slate-200 bg-white px-5 text-xs font-bold text-slate-700 transition hover:bg-slate-50 disabled:opacity-50">{loadingMore ? 'Loading…' : 'Show more'}</button>}</div>}</>}
      </Panel>
      <AuditDetailModal event={selectedEvent} onClose={() => setSelectedEvent(null)} />
    </div>
  )
}

function FilterLabel({ label: title, children }) { return <label className="text-xs font-bold text-slate-600">{title}{children}</label> }
function AuditField({ name, detail }) { return <div className="rounded-xl border border-slate-100 bg-white p-4"><p className="text-xs font-bold text-ink-950">{name}</p><p className="mt-1 text-[11px] leading-5 text-slate-500">{detail}</p></div> }
function AuditDetailModal({ event, onClose }) { if (!event) return null; const metadata = event.metadata && typeof event.metadata === 'object' ? Object.entries(event.metadata) : []; return <Modal title="Audit event details" onClose={onClose} maxWidth="max-w-2xl"><div className="grid gap-4 sm:grid-cols-2"><Detail label="Timestamp" value={formatAuditTimestamp(event.timestamp)} /><Detail label="User" value={auditUser(event)} /><Detail label="Event type" value={label(event.event_type)} /><Detail label="Outcome" value={outcomeLabel(event.outcome)} /><Detail label="Attempted action" value={event.action} /><Detail label="Source IP" value={event.source_address || '—'} /></div>{metadata.length > 0 && <div className="mt-5 rounded-xl border border-slate-100 bg-slate-50 p-4"><p className="text-xs font-bold text-ink-950">Additional event details</p><dl className="mt-3 grid gap-3 sm:grid-cols-2">{metadata.map(([key, value]) => <div key={key}><dt className="text-[11px] font-bold uppercase tracking-wide text-slate-400">{label(key)}</dt><dd className="mt-1 break-words text-xs font-medium text-slate-700">{typeof value === 'object' ? JSON.stringify(value) : String(value)}</dd></div>)}</dl></div>}<div className="mt-6 flex justify-end"><button type="button" onClick={onClose} className="rounded-lg bg-ink-900 px-4 py-2 text-xs font-bold text-white">Close</button></div></Modal> }
function Detail({ label: title, value }) { return <div className="rounded-xl border border-slate-100 p-3"><p className="text-[11px] font-bold uppercase tracking-wide text-slate-400">{title}</p><p className="mt-1 break-words text-sm font-semibold text-ink-950">{value || '—'}</p></div> }
