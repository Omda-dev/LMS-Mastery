import { Check, Edit3, Filter, HeartPulse, History, RefreshCw, Search, Settings2, Shield, Users, X } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { listAdminUsers, updateAdminUserProfile, updateAdminUserRole, updateAdminUserStatus } from '../../api/auth'
import { portalPaths, updatePlatformSettings } from '../../api/portal'
import { CollectionBanner, EmptyState, ListSkeleton, Modal, PageIntro, Panel, Pill, SectionHeader, StatCard, StatGridSkeleton, TableSkeleton } from '../../components/ui'
import { CAPABILITY } from '../../context/permissions'
import { normalizeRoleId, ROLES } from '../../context/roles'
import { useUser } from '../../context/UserContext'
import { useCollection } from '../../hooks/useCollection'

export const SystemOverview = ({ onNavigate }) => {
  const { items: health, loading, error, reload } = useCollection(portalPaths.systemHealth)
  const { items: settings } = useCollection(portalPaths.platformSettings)
  const crmConnected = [true, 1, '1'].includes(settings.find((item) => item.key === 'crm_connected')?.value)

  return (
    <div className="animate-in">
      <PageIntro
        eyebrow="System administrator"
        title="Platform overview"
        description="Own auth, roles, service health and platform settings. Academic content stays with academic administrators."
        action={<button type="button" onClick={() => onNavigate('system-health')} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white">Open health</button>}
      />
      <CollectionBanner error={error} onRetry={reload} />
      {loading ? <StatGridSkeleton count={3} className="mb-6 xl:grid-cols-3" /> : <div className="mb-6 grid gap-4 sm:grid-cols-3">
        <StatCard icon={HeartPulse} label="Services reported" value={loading ? '…' : String(health.length)} hint="Health API" />
        <StatCard icon={Shield} label="Role model" value="5" hint="Student to system admin" tone="violet" />
        <button type="button" onClick={() => onNavigate('system-settings')} className="w-full text-left">
          <StatCard icon={Settings2} label="CRM" value={crmConnected ? 'On' : 'Off'} hint="Intentional isolation" tone="amber" />
        </button>
      </div>}
      <Panel>
        <SectionHeader title="Failure behaviour" subtitle="Keep login and academic tools usable if AI is down." />
        <div className="grid gap-3 px-5 py-5 sm:px-6 lg:grid-cols-3">
          <div className="rounded-2xl border border-blue-100 bg-blue-50 p-4 text-sm text-blue-800"><strong className="block text-blue-950">AI provider unavailable</strong><span className="mt-2 block text-xs leading-5">Chat shows a clear unavailable state. Login, structure and materials remain usable.</span></div>
          <div className="rounded-2xl border border-rose-100 bg-rose-50 p-4 text-sm text-rose-800"><strong className="block text-rose-950">Indexing failure</strong><span className="mt-2 block text-xs leading-5">The material becomes failed and retryable while the web process stays online.</span></div>
          <div className="rounded-2xl border border-amber-100 bg-amber-50 p-4 text-sm text-amber-800"><strong className="block text-amber-950">CRM unavailable</strong><span className="mt-2 block text-xs leading-5">No current impact while CRM integration is intentionally disconnected.</span></div>
        </div>
      </Panel>
    </div>
  )
}

const userRole = (item) => normalizeRoleId(item.role || item.roles?.[0] || item.current_role) || 'student'

const userStatus = (item) => {
  const raw = String(item.status || (item.is_active === false || item.active === false ? 'inactive' : 'active')).toLowerCase()
  return raw.includes('inact') || raw === 'disabled' || raw === '0' ? 'inactive' : 'active'
}

const LOCATIONS = ['Maadi', 'Nasr City']
const BOOLEAN_PLATFORM_SETTINGS = new Set(['self_registration', 'notifications_enabled', 'crm_connected', 'ai_enabled'])

const PLATFORM_SETTING_GROUPS = [
  {
    id: 'authentication',
    title: 'Authentication & access',
    description: 'Control account creation and the protection applied to repeated sign-in failures.',
    keys: ['self_registration', 'login_lock_minutes'],
  },
  {
    id: 'notifications',
    title: 'Notifications',
    description: 'Control delivery of in-app notifications across the platform.',
    keys: ['notifications_enabled'],
  },
  {
    id: 'ai',
    title: 'AI services',
    description: 'Control whether Mastery can use the configured AI service.',
    keys: ['ai_enabled'],
  },
  {
    id: 'integrations',
    title: 'Integrations',
    description: 'Control the CRM connection state. Production CRM integration remains deferred.',
    keys: ['crm_connected'],
  },
]

const SENSITIVE_SETTING_COPY = {
  self_registration: {
    title: 'Disable self-registration?',
    description: 'New students will not be able to create an account until this setting is enabled again.',
  },
  notifications_enabled: {
    title: 'Disable notifications?',
    description: 'Users will stop receiving new in-app notifications until this setting is enabled again.',
  },
  ai_enabled: {
    title: 'Disable AI services?',
    description: 'The Diploma Assistant and AI-powered flows will show an unavailable state until this setting is enabled again.',
  },
}

const normalizePlatformValue = (key, value) => (
  BOOLEAN_PLATFORM_SETTINGS.has(key) ? [true, 1, '1'].includes(value) : value
)

const sanitizeAccountSearch = (value) => {
  let next = String(value || '').replace(/[^A-Za-z0-9\u0600-\u06FF\s@_.-]/g, '').slice(0, 30)
  let dots = 0
  let symbols = 0
  next = [...next].filter((character) => {
    if (character === '.') { dots += 1; return dots <= 1 }
    if (['@', '_', '-'].includes(character)) { symbols += 1; return symbols <= 3 }
    return true
  }).join('')
  return next
}

const inactiveDays = (item) => {
  if (!item.last_login_at) return null
  const timestamp = new Date(item.last_login_at).getTime()
  if (Number.isNaN(timestamp)) return null
  return Math.max(0, Math.floor((Date.now() - timestamp) / 86_400_000))
}

const formatLastLogin = (value) => {
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return ''
  return new Intl.DateTimeFormat('en-GB', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: 'numeric',
    minute: '2-digit',
    hour12: true,
  }).format(date).replace(/\b(am|pm)\b/i, (period) => period.toUpperCase())
}

const lastLoginLabel = (item) => {
  if (!item.last_login_at) return 'Never signed in'
  return formatLastLogin(item.last_login_at) || 'Never signed in'
}

const matchesActivityFilter = (item, filter) => {
  const days = inactiveDays(item)
  if (filter === 'never') return days === null
  if (filter === '90') return days !== null && days >= 90
  if (filter === '30') return days !== null && days >= 30
  return true
}

const ACTIVITY_OPTIONS = [
  ['all', 'All activity'],
  ['never', 'Never signed in'],
  ['30', 'Inactive 30+ days'],
  ['90', 'Inactive 90+ days'],
]

function ActivityFilter({ value, onChange }) {
  const [open, setOpen] = useState(false)
  const rootRef = useRef(null)
  const active = Boolean(value) && value !== 'all'

  useEffect(() => {
    const handlePointerDown = (event) => {
      if (!rootRef.current?.contains(event.target)) setOpen(false)
    }

    document.addEventListener('pointerdown', handlePointerDown)
    return () => document.removeEventListener('pointerdown', handlePointerDown)
  }, [])

  return (
    <div ref={rootRef} className="relative shrink-0">
      <button
        type="button"
        onClick={() => setOpen((current) => !current)}
        aria-haspopup="listbox"
        aria-expanded={open}
        title="Filter by activity"
        aria-label="Filter by activity"
        className={`grid h-9 w-9 place-items-center rounded-xl border transition ${active ? 'border-mint-300 bg-teal-50 text-teal-700' : 'border-slate-200 bg-white text-slate-500 hover:border-slate-300'}`}
      >
        <Filter size={15} />
        {active && <span className="pointer-events-none absolute -right-1 -top-1 h-2.5 w-2.5 rounded-full bg-mint-500 ring-2 ring-white" />}
      </button>
      {open && (
        <ul role="listbox" className="absolute right-0 z-40 mt-2 w-60 overflow-hidden rounded-2xl border border-slate-200 bg-white p-1.5 shadow-lg">
          {ACTIVITY_OPTIONS.map(([id, label]) => {
            const selected = (value || 'all') === id
            return (
              <li key={id}>
                <button
                  type="button"
                  role="option"
                  aria-selected={selected}
                  onClick={() => { onChange(id); setOpen(false) }}
                  className={`flex w-full items-center justify-between gap-3 rounded-xl px-3 py-2.5 text-left text-xs font-bold transition ${selected ? 'bg-teal-50 text-teal-800' : 'text-slate-600 hover:bg-slate-50'}`}
                >
                  <span>{label}</span>
                  {selected && <Check size={14} className="shrink-0" />}
                </button>
              </li>
            )
          })}
        </ul>
      )}
    </div>
  )
}

export const SystemUsers = () => {
  const { can, user: currentUser } = useUser()
  const canAssign = can(CAPABILITY.USER_ASSIGN_ROLE) || can(CAPABILITY.USER_MANAGE)
  const [items, setItems] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState('')
  const [search, setSearch] = useState('')
  const [roleFilter, setRoleFilter] = useState('all')
  const [activityFilter, setActivityFilter] = useState('')
  const [visibleLimit, setVisibleLimit] = useState(10)
  const searchRequestId = useRef(0)
  const [locationMode, setLocationMode] = useState('saved')
  const [editing, setEditing] = useState(null)
  const [draft, setDraft] = useState({ name: '', location: '', phone_number: '' })
  const [pendingAccountAction, setPendingAccountAction] = useState(null)

  const isCurrentUser = (item) => (
    String(item.id) === String(currentUser?.id) || Boolean(item.email && currentUser?.email && item.email === currentUser.email)
  )

  const roleFilters = [
    ['all', `All (${items.length})`],
    ['student', `Students (${items.filter((item) => userRole(item) === 'student').length})`],
    ['instructor', `Instructors (${items.filter((item) => userRole(item) === 'instructor').length})`],
    ['content_reviewer', `Reviewers (${items.filter((item) => userRole(item) === 'content_reviewer').length})`],
    ['academic_administrator', `Academic Admins (${items.filter((item) => userRole(item) === 'academic_administrator').length})`],
  ]
  const visibleItems = items
    .filter((item) => roleFilter === 'all' || userRole(item) === roleFilter)
    .filter((item) => matchesActivityFilter(item, activityFilter))
  const displayedItems = visibleItems.slice(0, visibleLimit)

  useEffect(() => { setVisibleLimit(10) }, [search, roleFilter, activityFilter])

  const reload = async (term = search) => {
    const requestId = ++searchRequestId.current
    setLoading(true)
    setError('')
    try {
      const users = await listAdminUsers(term)
      if (requestId === searchRequestId.current) setItems(users)
    } catch (failure) {
      if (requestId === searchRequestId.current) setError(failure.message || 'Unable to load users.')
    } finally {
      if (requestId === searchRequestId.current) setLoading(false)
    }
  }

  useEffect(() => {
    const timer = window.setTimeout(() => reload(search), 300)
    return () => window.clearTimeout(timer)
  }, [search])

  const changeRole = async (user, role) => {
    if (isCurrentUser(user)) return
    setBusy(`${user.id}-role`)
    setError('')
    try {
      await updateAdminUserRole(user.id, role)
      setItems((all) => all.map((item) => item.id === user.id ? { ...item, role, roles: [role] } : item))
    } catch (failure) {
      setError(failure.message)
    } finally {
      setBusy('')
    }
  }

  const changeStatus = async (user, status) => {
    if (isCurrentUser(user)) return
    setBusy(`${user.id}-status`)
    setError('')
    try {
      await updateAdminUserStatus(user.id, status)
      setItems((all) => all.map((item) => item.id === user.id ? { ...item, status, is_active: status === 'active' } : item))
    } catch (failure) {
      setError(failure.message)
    } finally {
      setBusy('')
    }
  }

  const confirmAccountAction = async () => {
    if (!pendingAccountAction) return
    const { type, user, value } = pendingAccountAction
    if (type === 'role') await changeRole(user, value)
    else await changeStatus(user, value)
    setPendingAccountAction(null)
  }

  const saveProfile = async (event) => {
    event.preventDefault()
    if (!editing) return
    setBusy(`${editing.id}-profile`); setError('')
    try {
      const updated = await updateAdminUserProfile(editing.id, draft)
      setItems((all) => all.map((item) => item.id === editing.id ? { ...item, ...updated } : item))
      setEditing(null)
    } catch (failure) { setError(failure.message || 'Unable to update user profile.') }
    finally { setBusy('') }
  }

  return (
    <div className="animate-in">
      <PageIntro title="User Management" />
      <CollectionBanner error={error} onRetry={reload} />
      <Panel>
        <SectionHeader title="Account directory" subtitle="Search by name or email, then filter accounts by access role." action={<button type="button" disabled={loading} onClick={() => reload()} className="inline-flex items-center gap-2 rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold text-slate-700 transition hover:border-mint-400 hover:text-mint-600 disabled:opacity-50"><RefreshCw size={14} className={loading ? 'animate-spin' : ''} /> Refresh</button>} />
        <div className="mt-4 flex flex-col gap-3 px-5 pb-2 sm:flex-row sm:items-center sm:px-6">
          <label className="relative w-full sm:max-w-none sm:flex-1 sm:basis-1/3">
            <Search size={16} className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400" />
            <input value={search} maxLength={30} onChange={(event) => setSearch(sanitizeAccountSearch(event.target.value))} placeholder="Search by name or email" className="h-11 w-full rounded-xl border border-slate-200 bg-slate-50/80 pl-10 pr-10 text-sm outline-none transition placeholder:text-slate-400 focus:border-mint-400 focus:bg-white focus:ring-4 focus:ring-teal-500/5" />
            {search && <button type="button" onClick={() => setSearch('')} title="Clear search" aria-label="Clear search" className="absolute right-3 top-1/2 grid h-6 w-6 -translate-y-1/2 place-items-center rounded-md text-slate-400 transition hover:bg-slate-200 hover:text-slate-700"><X size={14} /></button>}
          </label>
          <div className="flex w-full items-center gap-2 sm:w-auto sm:shrink-0">
            <div className="flex flex-1 items-center gap-2 overflow-x-auto pb-0.5 sm:flex-none sm:pb-0">
              {roleFilters.map(([id, label]) => <button key={id} type="button" onClick={() => setRoleFilter(id)} className={`shrink-0 rounded-xl px-3 py-2 text-[11px] font-bold transition ${roleFilter === id ? 'bg-ink-900 text-white shadow-sm' : 'border border-slate-200 bg-white text-slate-600 hover:border-slate-300 hover:bg-slate-50'}`}>{label}</button>)}
            </div>
            <ActivityFilter value={activityFilter} onChange={setActivityFilter} />
          </div>
        </div>
        {loading && <TableSkeleton columns={5} />}
        {!loading && !items.length && <EmptyState icon={Users} title="No accounts loaded" description="Users from the identity API will appear here." />}
        {!loading && !!items.length && !visibleItems.length && <EmptyState icon={Search} title="No matching accounts" description="Try a different role filter or search phrase." />}
        {!!visibleItems.length && (
          <div className="overflow-x-auto px-5 pb-5 sm:px-6">
            <table className="mt-4 w-full text-left text-sm">
              <thead className="text-[10px] uppercase tracking-wider text-slate-400">
                <tr><th className="pb-3 pr-6 text-right">#</th><th className="pb-3 pl-2">User</th><th className="pb-3">Role</th><th className="pb-3">Status</th><th className="pb-3">Actions</th></tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {displayedItems.map((item, index) => {
                  const role = userRole(item)
                  const status = userStatus(item)
                  const self = isCurrentUser(item)
                  return (
                    <tr key={item.id || item.email}>
                      <td className="py-3 pr-6 text-right align-top text-xs font-bold text-slate-400">{index + 1}</td>
                      <td className="py-3 pl-2 font-bold text-ink-950">{item.name}<div className="text-xs font-medium text-slate-400">{item.email}</div><div className={`mt-1 text-[11px] font-semibold ${inactiveDays(item) === null || inactiveDays(item) >= 90 ? 'text-amber-700' : inactiveDays(item) >= 30 ? 'text-amber-600' : 'text-slate-400'}`}>{lastLoginLabel(item)}</div></td>
                      <td className="py-3">
                        {canAssign && !self ? (
                        <select
                          value={role}
                          disabled={busy === `${item.id}-role`}
                          onChange={(event) => {
                            if (event.target.value !== role) setPendingAccountAction({ type: 'role', user: item, value: event.target.value })
                          }}
                          className="h-9 rounded-lg border border-slate-200 bg-white px-2 text-xs font-semibold text-slate-700"
                        >
                          {ROLES.map((option) => <option key={option.id} value={option.id}>{option.label}</option>)}
                        </select>
                        ) : <span className="text-slate-600">{ROLES.find((option) => option.id === role)?.label || role}</span>}
                      </td>
                      <td className="py-3"><Pill tone={status === 'active' ? 'mint' : 'slate'}>{status}</Pill></td>
                      <td className="py-3">
                        {canAssign && !self && (
                        <div className="flex flex-wrap gap-2"><button
                          type="button"
                          disabled={busy === `${item.id}-status`}
                          onClick={() => setPendingAccountAction({ type: 'status', user: item, value: status === 'active' ? 'inactive' : 'active' })}
                          className="rounded-lg border border-slate-200 px-3 py-1.5 text-[10px] font-bold text-slate-600 disabled:opacity-50"
                        >
                          {busy === `${item.id}-status` ? 'Updating…' : status === 'active' ? 'Deactivate' : 'Activate'}
                        </button><button type="button" onClick={() => { const location = item.location || ''; setEditing(item); setLocationMode(LOCATIONS.includes(location) ? 'saved' : 'custom'); setDraft({ name: item.name || '', location, phone_number: item.phone_number || '' }) }} className="inline-flex items-center gap-1 rounded-lg border border-slate-200 px-3 py-1.5 text-[10px] font-bold text-slate-600"><Edit3 size={12} /> Edit profile</button></div>
                        )}
                      </td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
            <div className="mt-4 flex flex-col items-center gap-2 border-t border-slate-100 pt-4">
              <p className="text-[11px] font-semibold text-slate-400">Showing {displayedItems.length} of {visibleItems.length}</p>
              {(visibleLimit < visibleItems.length || visibleLimit > 10) && (
                <div className="flex gap-2">
                  {visibleLimit < visibleItems.length && <button type="button" onClick={() => setVisibleLimit((limit) => limit + 10)} className="inline-flex h-10 items-center rounded-lg border border-slate-200 bg-white px-5 text-xs font-bold text-slate-700 transition hover:bg-slate-50">Show more</button>}
                  {visibleLimit > 10 && <button type="button" onClick={() => setVisibleLimit(10)} className="inline-flex h-10 items-center rounded-lg border border-slate-200 bg-white px-5 text-xs font-bold text-slate-700 transition hover:bg-slate-50">Show less</button>}
                </div>
              )}
            </div>
          </div>
        )}
      </Panel>
      {editing && <Modal title="Edit user profile" onClose={() => (busy ? null : setEditing(null))}>
        <form onSubmit={saveProfile} className="space-y-4">
          <p className="text-xs text-slate-500">Email and role are managed separately and cannot be changed here.</p>
          <label className="block text-xs font-bold text-slate-700">Name<input required value={draft.name} onChange={(event) => setDraft((current) => ({ ...current, name: event.target.value }))} className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm" /></label>
          <label className="block text-xs font-bold text-slate-700">Location<select value={locationMode === 'custom' ? '__custom__' : draft.location} onChange={(event) => { const value = event.target.value; setLocationMode(value === '__custom__' ? 'custom' : 'saved'); setDraft((current) => ({ ...current, location: value === '__custom__' ? '' : value })) }} className="mt-1.5 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm">{LOCATIONS.map((location) => <option key={location} value={location}>{location}</option>)}<option value="__custom__">Custom location</option></select>{locationMode === 'custom' && <input value={draft.location} onChange={(event) => setDraft((current) => ({ ...current, location: event.target.value }))} placeholder="Enter a new location" className="mt-2 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm" />}</label>
          <label className="block text-xs font-bold text-slate-700">Phone number<input value={draft.phone_number} onChange={(event) => setDraft((current) => ({ ...current, phone_number: event.target.value }))} className="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm" /></label>
          <div className="flex justify-end gap-2"><button type="button" onClick={() => setEditing(null)} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold">Cancel</button><button disabled={busy === `${editing.id}-profile`} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50">{busy === `${editing.id}-profile` ? 'Saving…' : 'Save changes'}</button></div>
        </form>
      </Modal>}
      {pendingAccountAction && <Modal title={pendingAccountAction.type === 'role' ? 'Confirm role change' : pendingAccountAction.value === 'inactive' ? 'Deactivate account?' : 'Activate account?'} onClose={() => (busy ? null : setPendingAccountAction(null))}>
        <div className="space-y-5">
          <p className="text-sm leading-6 text-slate-600">{pendingAccountAction.type === 'role' ? <><strong className="text-ink-950">{pendingAccountAction.user.name}</strong> will receive the <strong className="text-ink-950">{ROLES.find((role) => role.id === pendingAccountAction.value)?.label || pendingAccountAction.value}</strong> role. Their available pages and permissions will change immediately.</> : <><strong className="text-ink-950">{pendingAccountAction.user.name}</strong> will be {pendingAccountAction.value === 'inactive' ? 'unable to sign in until the account is activated again.' : 'able to sign in and use their assigned access again.'}</>}</p>
          <div className="flex justify-end gap-2"><button type="button" onClick={() => setPendingAccountAction(null)} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-700">Cancel</button><button type="button" disabled={Boolean(busy)} onClick={confirmAccountAction} className={`rounded-xl px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50 ${pendingAccountAction.type === 'status' && pendingAccountAction.value === 'inactive' ? 'bg-rose-700' : 'bg-ink-900'}`}>{busy ? 'Updating…' : pendingAccountAction.type === 'role' ? 'Confirm role change' : pendingAccountAction.value === 'inactive' ? 'Deactivate account' : 'Activate account'}</button></div>
        </div>
      </Modal>}
    </div>
  )
}

export const SystemHealth = () => {
  const { items, loading, error, reload } = useCollection(portalPaths.systemHealth)
  const checkedAt = items[0]?.checked_at
  const statusTone = (status) => ({
    online: 'mint', busy: 'amber', degraded: 'amber', not_configured: 'amber',
    unavailable: 'rose', stale: 'rose', disconnected: 'slate',
  }[String(status || '').toLowerCase()] || 'slate')
  const checkedLabel = checkedAt && !Number.isNaN(new Date(checkedAt).getTime())
    ? `Last checked ${new Date(checkedAt).toLocaleString()}`
    : 'Refresh checks the live service status.'

  return (
    <div className="animate-in">
      <PageIntro title="System health" description="Database, storage, vector index, AI provider, background worker, and CRM isolation." />
      <CollectionBanner error={error} onRetry={reload} />
      <Panel>
        <SectionHeader title="Services" subtitle={checkedLabel} action={<button type="button" disabled={loading} onClick={reload} className="inline-flex items-center gap-2 rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold text-slate-700 disabled:opacity-50"><RefreshCw size={loading ? 14 : 15} className={loading ? 'animate-spin' : ''} /> Refresh</button>} />
        {loading && <ListSkeleton rows={6} />}
        {!loading && !items.length && <EmptyState icon={HeartPulse} title="Waiting on health checks" description="Each service row (online, busy, disconnected) will render from the server payload." />}
        {!!items.length && (
          <div className="divide-y divide-slate-100 px-5 pb-4 pt-2 sm:px-6">
            {items.map((item) => (
              <div key={item.id || item.name} className="flex items-center justify-between gap-3 py-3">
                <div>
                  <p className="text-sm font-bold text-ink-950">{item.name || item.service}</p>
                  <p className="mt-1 text-xs text-slate-500">{item.detail || item.description}</p>
                </div>
              <Pill tone={statusTone(item.status)}>{String(item.status || 'Unknown').replaceAll('_', ' ')}</Pill>
              </div>
            ))}
          </div>
        )}
      </Panel>
    </div>
  )
}

export const SystemSettings = ({ onNavigate }) => {
  const remote = useCollection(portalPaths.platformSettings)
  const [values, setValues] = useState({})
  const [initialValues, setInitialValues] = useState({})
  const [feedback, setFeedback] = useState(null)
  const [saving, setSaving] = useState(false)
  const [pendingToggle, setPendingToggle] = useState(null)

  useEffect(() => {
    if (remote.items.length) {
      const nextValues = Object.fromEntries(remote.items.map((item) => [item.key, normalizePlatformValue(item.key, item.value)]))
      setValues(nextValues)
      setInitialValues(nextValues)
    }
  }, [remote.items])

  const changes = remote.items
    .filter((item) => !Object.is(values[item.key], initialValues[item.key]))
    .map((item) => ({ key: item.key, value: values[item.key] }))

  const settingGroups = PLATFORM_SETTING_GROUPS
    .map((group) => ({ ...group, items: remote.items.filter((item) => group.keys.includes(item.key)) }))
    .filter((group) => group.items.length)
  const knownSettingKeys = new Set(PLATFORM_SETTING_GROUPS.flatMap((group) => group.keys))
  const otherSettings = remote.items.filter((item) => !knownSettingKeys.has(item.key))

  const setBooleanValue = (key, value) => setValues((all) => ({ ...all, [key]: value }))
  const requestToggle = (item) => {
    const nextValue = !Boolean(values[item.key])
    if (!nextValue && SENSITIVE_SETTING_COPY[item.key]) {
      setPendingToggle({ item, nextValue })
      return
    }
    setBooleanValue(item.key, nextValue)
  }

  const confirmToggle = () => {
    if (pendingToggle) setBooleanValue(pendingToggle.item.key, pendingToggle.nextValue)
    setPendingToggle(null)
  }

  const save = async () => {
    if (!changes.length) return
    setSaving(true); setFeedback(null)
    try {
      await updatePlatformSettings(changes)
      setFeedback({ tone: 'success', text: `${changes.length} setting${changes.length === 1 ? '' : 's'} saved successfully.` })
      await remote.reload()
    } catch (failure) { setFeedback({ tone: 'error', text: failure.message || 'Unable to save settings.' }) }
    finally { setSaving(false) }
  }

  return <div className="animate-in">
    <PageIntro eyebrow="System administrator" title="Platform settings" description="Manage runtime product flags stored in the Mastery database." action={<button disabled={saving || !changes.length} onClick={save} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50">{saving ? 'Saving…' : changes.length ? `Save ${changes.length} change${changes.length === 1 ? '' : 's'}` : 'No changes'}</button>} />
    <CollectionBanner error={remote.error} onRetry={remote.reload} />
    {feedback && <p className={`mb-4 rounded-xl px-4 py-3 text-xs font-semibold ${feedback.tone === 'error' ? 'bg-rose-50 text-rose-800' : 'bg-teal-50 text-teal-800'}`}>{feedback.text}</p>}
    <Panel>
      <SectionHeader title="Operational settings" subtitle="Changes are persisted in PostgreSQL and recorded in Security & Audit." action={<div className="flex flex-wrap items-center justify-end gap-2"><button type="button" onClick={() => onNavigate?.('system-security', { event_type: 'administrative_action', action: 'platform_settings_updated' })} className="inline-flex items-center gap-2 rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold text-slate-700 transition hover:border-mint-400 hover:text-mint-600"><History size={14} /> Change history</button><button type="button" disabled={remote.loading || saving} onClick={remote.reload} className="inline-flex items-center gap-2 rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold text-slate-700 transition hover:border-mint-400 hover:text-mint-600 disabled:opacity-50"><RefreshCw size={14} className={remote.loading ? 'animate-spin' : ''} /> Refresh</button></div>} />
      {remote.loading && <ListSkeleton rows={5} />}
      {!remote.loading && !remote.items.length && <EmptyState icon={Settings2} title="No settings available" description="Platform settings will appear here when supplied by the API." />}
      {!remote.loading && !!remote.items.length && <div className="space-y-5 px-5 py-5 sm:px-6">{[...settingGroups, ...(otherSettings.length ? [{ id: 'other', title: 'Other settings', description: 'Additional runtime settings supplied by the platform.', items: otherSettings }] : [])].map((group) => <section key={group.id} className="overflow-hidden rounded-2xl border border-slate-200 bg-white"><div className="border-b border-slate-100 bg-slate-50/70 px-4 py-3.5"><p className="text-sm font-bold text-ink-950">{group.title}</p><p className="mt-1 text-xs leading-5 text-slate-500">{group.description}</p></div><div className="divide-y divide-slate-100">{group.items.map((item) => {
        const value = values[item.key]
        return <div key={item.key} className="flex flex-col gap-3 px-4 py-4 sm:flex-row sm:items-center sm:justify-between">
          <div><p className="text-sm font-bold text-ink-950">{item.label}</p><p className="mt-1 text-xs text-slate-500">{item.description}</p></div>
          {BOOLEAN_PLATFORM_SETTINGS.has(item.key) ? <button type="button" aria-pressed={Boolean(value)} onClick={() => requestToggle(item)} className={`min-w-24 rounded-xl px-3 py-2 text-xs font-bold transition ${value ? 'bg-emerald-100 text-emerald-700' : 'bg-slate-100 text-slate-600'}`}>{value ? 'Enabled' : 'Disabled'}</button> : <input type="number" min={1} max={60} value={value ?? ''} onChange={(event) => setValues((all) => ({ ...all, [item.key]: event.target.value === '' ? '' : Number(event.target.value) }))} className="w-24 rounded-xl border border-slate-200 px-3 py-2 text-sm" />}
        </div>
      })}</div></section>)}</div>}
    </Panel>
    {pendingToggle && <Modal title={SENSITIVE_SETTING_COPY[pendingToggle.item.key]?.title || 'Confirm setting change'} onClose={() => setPendingToggle(null)}><p className="text-sm leading-6 text-slate-600">{SENSITIVE_SETTING_COPY[pendingToggle.item.key]?.description || 'This setting will be disabled after you save the pending changes.'}</p><div className="mt-6 flex justify-end gap-2"><button type="button" onClick={() => setPendingToggle(null)} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-700">Cancel</button><button type="button" onClick={confirmToggle} className="rounded-xl bg-rose-700 px-4 py-2.5 text-xs font-bold text-white">Disable setting</button></div></Modal>}
  </div>
}
