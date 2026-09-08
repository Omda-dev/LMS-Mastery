import { Building2, GraduationCap, Network, Search, Upload, Users } from 'lucide-react'
import { useEffect, useMemo, useState } from 'react'
import { listAcademicScopeOptions, updateUserAcademicScope } from '../../api/auth'
import { portalPaths, fetchCollection } from '../../api/portal'
import { GroupForm } from '../../components/forms/GroupForm'
import { StructureForm } from '../../components/forms/StructureForm'
import { UploadCsvForm } from '../../components/forms/UploadCsvForm'
import { UploadMaterialForm } from '../../components/forms/UploadMaterialForm'
import { DiplomaSessions } from '../../components/academic/DiplomaSessions'
import { Can } from '../../components/auth'
import { AcademicScopeEditor, mergeAcademicScope } from '../../components/users/AcademicScopeEditor'
import { CollectionBanner, EmptyState, ListSkeleton, PageIntro, Panel, Pill, SectionHeader, StatCard, StatGridSkeleton, TableSkeleton, UserAvatar } from '../../components/ui'
import { CAPABILITY } from '../../context/permissions'
import { useCollection } from '../../hooks/useCollection'
import { useDraftList } from '../../hooks/useDraftList'
import { useUser } from '../../context/UserContext'
import { normalizeRoleId, roleLabel } from '../../context/roles'
import { sessionOptions } from '../../utils/academicOptions'

const userRoleId = (item) => normalizeRoleId(item.role || item.roles?.[0])
const isAssignableRole = (item) => ['student', 'instructor'].includes(userRoleId(item))
const hasScope = (item) => Boolean((item.academic_scopes || []).length || (item.academic_scope?.diploma_node_id && item.academic_scope?.group_id))
const matchesSearch = (item, query) => {
  const term = query.trim().toLowerCase()
  if (!term) return true
  return [item.id, item.name, item.email].some((value) => String(value || '').toLowerCase().includes(term))
}

const mergeScopeOptions = (apiOptions, structure = []) => {
  const diplomas = new Map()
  const groups = new Map()
  const addDiploma = (item) => {
    const id = item?.id
    if (!id) return
    diplomas.set(String(id), { id: String(id), name: item.name || item.title || 'Diploma' })
  }
  const addGroup = (item, diplomaId) => {
    const id = item?.id
    if (!id) return
    groups.set(String(id), {
      id: String(id),
      name: item.name || item.title || 'Group',
      diploma_node_id: String(item.diploma_node_id || item.diploma_id || diplomaId || ''),
    })
  }
  ;(apiOptions.diplomas || []).forEach(addDiploma)
  ;(apiOptions.groups || []).forEach((group) => addGroup(group))
  structure.forEach((diploma) => {
    addDiploma(diploma)
    ;(diploma.groups || diploma.group_list || []).forEach((group) => addGroup(group, diploma.id))
  })
  return { diplomas: [...diplomas.values()], groups: [...groups.values()] }
}

export const AcademicOverview = ({ onNavigate }) => {
  const usersRemote = useCollection(portalPaths.academicUsers)
  const structureRemote = useCollection(portalPaths.academicStructure)
  const { items: users, addMany: addUsers } = useDraftList('mastery.draft.users', usersRemote.items)
  const structure = structureRemote.items
  const addStructure = (item) => structureRemote.setItems((current) => [item, ...current])
  const [uploadOpen, setUploadOpen] = useState(false)
  const [csvOpen, setCsvOpen] = useState(false)
  const [structureOpen, setStructureOpen] = useState(false)

  return (
    <div className="animate-in">
      <PageIntro
        eyebrow="Academic administrator"
        title="Academic admin overview"
        description="Manage structure, users, and platform readiness. Production CRM remains disconnected until later integration."
        action={(
          <div className="flex flex-wrap gap-2">
            <Can permission={CAPABILITY.MATERIAL_UPLOAD}><button type="button" onClick={() => setUploadOpen(true)} className="inline-flex items-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white"><Upload size={14} /> Upload material</button></Can>
            <Can permission={CAPABILITY.USER_IMPORT}><button type="button" onClick={() => setCsvOpen(true)} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-700">Upload CSV</button></Can>
          </div>
        )}
      />
      <div className="mb-6 rounded-xl border border-amber-100 bg-amber-50 px-4 py-3 text-xs font-semibold text-amber-800">Mastery uses its own database and pilot CSV/signup data. CRM is intentionally isolated.</div>
      <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard icon={Users} label="Pilot users" value={usersRemote.loading && !users.length ? '…' : String(users.length)} hint="Standalone DB" />
        <StatCard icon={Building2} label="Diplomas" value={structureRemote.loading && !structure.length ? '…' : String(structure.filter((item) => item.type === 'diploma' || item.kind === 'diploma' || item.session_list).length || structure.length)} hint="Owned structure" tone="violet" />
        <StatCard icon={Network} label="Courses" value={structureRemote.loading && !structure.length ? '…' : String(structure.filter((item) => item.type === 'course' || item.kind === 'course').length)} hint="Pilot academic data" tone="blue" />
        <StatCard icon={Users} label="Academic users" value={usersRemote.loading && !users.length ? '…' : String(users.length)} hint="Scope assignment ready" tone="amber" />
      </div>
      <div className="grid gap-4 lg:grid-cols-2">
        <Panel>
          <SectionHeader
            title="Academic structure"
            subtitle="Diploma → sessions."
            action={(
              <div className="flex gap-3">
                <Can permission={CAPABILITY.STRUCTURE_CREATE}><button type="button" onClick={() => setStructureOpen(true)} className="text-xs font-bold text-teal-700">Add structure</button></Can>
                <button type="button" onClick={() => onNavigate('academic-structure')} className="text-xs font-bold text-teal-700">Manage</button>
              </div>
            )}
          />
          {!structureRemote.loading && !structure.length && <EmptyState icon={Network} title="No structure yet" description="Add a diploma and the sessions that will be taught." />}
          {!!structure.length && (
            <div className="space-y-2 px-5 py-4 sm:px-6">
              {structure.slice(0, 6).map((item) => (
                <div key={item.id || item.name} className="flex items-center justify-between rounded-xl bg-slate-50 px-3 py-2">
                  <p className="text-sm font-bold text-ink-950">{item.name || item.title}</p>
                  <Pill>{item.session_list ? `${item.session_list.length} sessions` : item.type || item.kind || 'Item'}</Pill>
                </div>
              ))}
            </div>
          )}
        </Panel>
        <Panel>
          <SectionHeader title="User assignment" subtitle="Place each student and instructor on a diploma and group." />
          <div className="px-5 pb-5 sm:px-6"><button type="button" onClick={() => onNavigate('academic-users')} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-700">Open assignment dashboard</button></div>
        </Panel>
      </div>
      <UploadMaterialForm open={uploadOpen} onClose={() => setUploadOpen(false)} diplomas={structure} sessions={sessionOptions(structure)} />
      <UploadCsvForm open={csvOpen} onClose={() => setCsvOpen(false)} onImported={addUsers} />
      <StructureForm open={structureOpen} onClose={() => setStructureOpen(false)} onCreated={addStructure} />
    </div>
  )
}

export const AcademicStructure = () => {
  const { activeRole } = useUser()
  const isSystemObserver = activeRole === 'system_administrator'
  const canManage = activeRole === 'academic_administrator'
  const remote = useCollection(portalPaths.academicStructure)
  const items = remote.items
  const add = (item) => remote.setItems((current) => [item, ...current])
  const update = (item) => remote.setItems((current) => current.map((entry) => entry.id === item.id ? { ...entry, ...item } : entry))
  const remove = (id) => remote.setItems((current) => current.filter((entry) => entry.id !== id))
  const addGroup = (group) => {
    const diplomaId = group?.diploma_id || group?.diploma_node_id || group?.diploma?.id
    if (!diplomaId) return
    remote.setItems((current) => current.map((item) => {
      if (item.id !== diplomaId) return item
      const groups = item.groups || []
      if (groups.some((entry) => entry.id === group.id)) return item
      return { ...item, groups: [...groups, group] }
    }))
  }
  const [formOpen, setFormOpen] = useState(false)
  const [groupOpen, setGroupOpen] = useState(false)
  const [uploadOpen, setUploadOpen] = useState(false)

  return (
    <div className="animate-in">
      <PageIntro
        eyebrow={activeRole === 'system_administrator' ? 'System administrator' : 'Academic administrator'}
        title="Academic structure"
        description={isSystemObserver ? 'Read-only academic structure view for operational monitoring. Academic changes remain with the academic team.' : 'Create diplomas, sessions, and groups using stable Mastery identifiers.'}
        action={(
          canManage && (
            <div className="flex shrink-0 flex-wrap gap-2">
              <button type="button" onClick={() => setUploadOpen(true)} className="inline-flex items-center gap-2 rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-700"><Upload size={14} /> Upload material</button>
              <button type="button" onClick={() => setGroupOpen(true)} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-700">Add group</button>
              <button type="button" onClick={() => setFormOpen(true)} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white">Add diploma & sessions</button>
            </div>
          )
        )}
      />
      <div className="grid gap-4 lg:grid-cols-[1.35fr_.65fr]">
        <Panel>
          <SectionHeader
            title="Assigned structure"
            subtitle="Diploma, sessions, and groups."
            action={canManage && (
              <div className="flex shrink-0 flex-wrap justify-end gap-3">
                <button type="button" onClick={() => setGroupOpen(true)} className="text-xs font-bold text-teal-700">Add group</button>
                <button type="button" onClick={() => setFormOpen(true)} className="text-xs font-bold text-teal-700">Add diploma</button>
              </div>
            )}
          />
        {remote.loading && <ListSkeleton rows={4} />}
        {!remote.loading && !items.length && <EmptyState icon={Network} title="Empty tree" description="Add a diploma name and the sessions that will be taught." />}
          {!!items.length && (
            <div className="space-y-3 px-5 py-5 sm:px-6">
              {items.map((item) => <DiplomaSessions key={item.id || item.code || item.name} item={item} canManage={canManage} onChanged={update} onDeleted={remove} />)}
            </div>
          )}
        </Panel>
        <Panel className="p-6">
          <p className="text-[11px] font-bold uppercase tracking-[0.16em] text-mint-500">Data integrity</p>
          <h3 className="mt-2 font-bold text-ink-950">Migration-ready identifiers</h3>
          <p className="mt-3 text-sm text-slate-500">Internal IDs never depend on display names. Later CRM identifiers can map without changing historical references.</p>
        </Panel>
      </div>
      {canManage && <StructureForm open={formOpen} onClose={() => setFormOpen(false)} onCreated={add} />}
      {canManage && <GroupForm open={groupOpen} onClose={() => setGroupOpen(false)} diplomas={items} onCreated={addGroup} />}
      {canManage && <UploadMaterialForm open={uploadOpen} onClose={() => setUploadOpen(false)} diplomas={items} sessions={sessionOptions(items)} />}
    </div>
  )
}

export const AcademicUsers = () => {
  const remote = useCollection(portalPaths.academicUsers)
  const [csvOpen, setCsvOpen] = useState(false)
  const [query, setQuery] = useState('')
  const [roleFilter, setRoleFilter] = useState('all')
  const [visibleLimit, setVisibleLimit] = useState(10)
  const [scopeOptions, setScopeOptions] = useState({ diplomas: [], groups: [] })
  const [scopeBusy, setScopeBusy] = useState('')
  const [scopeError, setScopeError] = useState('')

  useEffect(() => {
    let cancelled = false
    const loadOptions = () => Promise.all([
      listAcademicScopeOptions(),
      fetchCollection(portalPaths.academicStructure).catch(() => []),
    ])
      .then(([apiOptions, structure]) => {
        if (cancelled) return
        setScopeOptions(mergeScopeOptions(apiOptions, Array.isArray(structure) ? structure : []))
        setScopeError('')
      })
      .catch((failure) => {
        if (!cancelled) setScopeError(failure.message || 'Unable to load diploma and group options.')
      })

    loadOptions()
    window.addEventListener('mastery:academic-structure', loadOptions)
    window.addEventListener('focus', loadOptions)
    return () => {
      cancelled = true
      window.removeEventListener('mastery:academic-structure', loadOptions)
      window.removeEventListener('focus', loadOptions)
    }
  }, [])

  const saveScope = async (user, scope) => {
    setScopeBusy(String(user.id)); setScopeError('')
    try {
      const updated = await updateUserAcademicScope(user.id, scope)
      remote.setItems((current) => current.map((item) => (
        String(item.id) === String(user.id) || item.email === user.email
          ? mergeAcademicScope(item, updated, scope, scopeOptions)
          : item
      )))
    } catch (failure) {
      setScopeError(failure.message || 'Unable to update academic scope.')
      throw failure
    } finally {
      setScopeBusy('')
    }
  }

  const assignable = useMemo(() => remote.items.filter(isAssignableRole), [remote.items])
  const students = useMemo(() => assignable.filter((item) => userRoleId(item) === 'student'), [assignable])
  const instructors = useMemo(() => assignable.filter((item) => userRoleId(item) === 'instructor'), [assignable])
  const unassigned = useMemo(() => assignable.filter((item) => !hasScope(item)), [assignable])
  const unassignedDiplomas = useMemo(() => {
    const used = new Set(assignable.filter(hasScope).map((item) => String(item.academic_scope.diploma_node_id)))
    return (scopeOptions.diplomas || []).filter((diploma) => !used.has(String(diploma.id)))
  }, [assignable, scopeOptions.diplomas])
  const visible = useMemo(() => {
    const pool = roleFilter === 'student'
      ? students
      : roleFilter === 'instructor'
        ? instructors
        : roleFilter === 'unassigned'
          ? unassigned
          : assignable
    return pool.filter((item) => matchesSearch(item, query))
  }, [assignable, instructors, query, roleFilter, students, unassigned])
  const pagedUsers = visible.slice(0, visibleLimit)

  useEffect(() => { setVisibleLimit(10) }, [query, roleFilter, assignable.length])

  return (
    <div className="animate-in">
      <PageIntro
        eyebrow="Academic administrator"
        title="User assignment"
        description="Search students and instructors, then place each person on a diploma and group. These values appear on their profile."
        action={<Can permission={CAPABILITY.USER_IMPORT}><button type="button" onClick={() => setCsvOpen(true)} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white">Upload CSV</button></Can>}
      />
      <CollectionBanner error={remote.error} onRetry={remote.reload} />
      {scopeError && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-xs font-semibold text-rose-700">{scopeError}</p>}
      {remote.loading ? <StatGridSkeleton className="mb-6" /> : <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <StatCard icon={Users} label="Assignable people" value={String(assignable.length)} hint="Students + instructors" />
        <StatCard icon={Users} label="Students" value={String(students.length)} hint="Need a group" tone="violet" />
        <StatCard icon={Users} label="Instructors" value={String(instructors.length)} hint="Need a teaching group" tone="blue" />
        <StatCard icon={GraduationCap} label="Unassigned diplomas" value={String(unassignedDiplomas.length)} hint="Created in Academic Structure" tone="amber" />
      </div>}
      {!!unassignedDiplomas.length && (
        <Panel className="mb-6">
          <SectionHeader title="Unassigned diplomas" subtitle="Newly created diplomas waiting for students or instructors." />
          <div className="mt-4 grid gap-3 px-5 pb-5 sm:grid-cols-2 xl:grid-cols-3 sm:px-6">
            {unassignedDiplomas.map((diploma) => {
              const diplomaGroups = (scopeOptions.groups || []).filter((group) => String(group.diploma_node_id) === String(diploma.id))
              return (
                <div key={diploma.id} className="flex gap-3 rounded-2xl border border-slate-200 bg-slate-50/70 p-4">
                  <div className="grid h-11 w-11 shrink-0 place-items-center rounded-xl bg-teal-50 text-teal-700">
                    <GraduationCap size={18} />
                  </div>
                  <div className="min-w-0 flex-1">
                    <div className="flex items-start justify-between gap-2">
                      <p className="truncate text-sm font-bold capitalize text-ink-950">{diploma.name}</p>
                      <Pill tone={diplomaGroups.length ? 'mint' : 'amber'}>{diplomaGroups.length ? `${diplomaGroups.length} groups` : 'No groups'}</Pill>
                    </div>
                    {diplomaGroups.length ? (
                      <div className="mt-2 flex flex-wrap gap-1.5">
                        {diplomaGroups.slice(0, 4).map((group) => (
                          <span key={group.id} className="rounded-md bg-white px-2 py-0.5 text-[10px] font-semibold text-slate-600 ring-1 ring-slate-200">{group.name}</span>
                        ))}
                        {diplomaGroups.length > 4 && <span className="text-[10px] font-semibold text-slate-400">+{diplomaGroups.length - 4}</span>}
                      </div>
                    ) : (
                      <p className="mt-2 text-[11px] font-medium text-slate-500">Add a group in Academic Structure, then assign people below.</p>
                    )}
                  </div>
                </div>
              )
            })}
          </div>
        </Panel>
      )}
      <Panel>
        <SectionHeader title="Place people" subtitle="Search by name, email, or ID, then choose diploma and group." />
        <div className="mt-4 flex flex-col gap-3 px-5 pb-2 sm:flex-row sm:items-center sm:px-6">
          <label className="relative w-full sm:max-w-md">
            <Search size={16} className="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400" />
            <input
              value={query}
              onChange={(event) => setQuery(event.target.value)}
              placeholder="Search by name, email, or ID"
              className="h-11 w-full rounded-xl border border-slate-200 bg-slate-50/80 pl-10 pr-4 text-sm outline-none transition placeholder:text-slate-400 focus:border-mint-400 focus:bg-white focus:ring-4 focus:ring-teal-500/5"
            />
          </label>
          <div className="flex flex-wrap gap-2">
            {[
              ['all', `All (${assignable.length})`],
              ['student', `Students (${students.length})`],
              ['instructor', `Instructors (${instructors.length})`],
              ['unassigned', `Unassigned (${unassigned.length})`],
            ].map(([id, label]) => (
              <button
                key={id}
                type="button"
                onClick={() => setRoleFilter(id)}
                className={`rounded-xl px-3 py-2 text-[11px] font-bold ${roleFilter === id ? 'bg-ink-900 text-white' : 'border border-slate-200 bg-white text-slate-600'}`}
              >
                {label}
              </button>
            ))}
          </div>
        </div>
        {remote.loading && <TableSkeleton columns={4} />}
        {!remote.loading && !assignable.length && <EmptyState icon={Users} title="No students or instructors" description="Create accounts first, then assign each person to a diploma and group." />}
        {!remote.loading && !!assignable.length && !visible.length && <EmptyState icon={Search} title="No matches" description="Try another name, email, or ID." />}
        {!!visible.length && (
          <div className="overflow-x-auto px-5 pb-5 sm:px-6">
            <table className="mt-3 w-full text-left text-sm">
              <thead className="text-[10px] uppercase tracking-wider text-slate-400">
                <tr>
                  <th className="w-8 pb-3 pr-4 text-right">#</th>
                  <th className="pb-3 pr-4">Person</th>
                  <th className="pb-3 pr-4">Placement</th>
                  <th className="pb-3">Status</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {pagedUsers.map((item, index) => (
                  <tr key={item.id || item.email} className="align-middle">
                    <td className="w-8 py-3.5 pr-4 text-right align-middle text-xs font-bold text-slate-400">{index + 1}</td>
                    <td className="py-3.5 pr-6">
                      <div className="flex items-center gap-3">
                        <UserAvatar profile={{ avatar: String(item.name || item.email || 'U').slice(0, 1).toUpperCase() }} className="h-9 w-9" rounded="rounded-xl" textClass="text-xs" />
                        <div className="min-w-0">
                          <p className="truncate font-bold text-ink-950">{item.name}</p>
                          <p className="truncate text-[11px] font-medium text-slate-400">{item.email}</p>
                          <p className="mt-0.5 text-[10px] font-semibold uppercase tracking-wide text-slate-400">ID {item.id} · {roleLabel(userRoleId(item))}</p>
                        </div>
                      </div>
                    </td>
                    <td className="py-3.5 pr-4">
                      <AcademicScopeEditor user={item} options={scopeOptions} busy={String(scopeBusy) === String(item.id)} onSave={(scope) => saveScope(item, scope)} />
                    </td>
                    <td className="py-3.5">
                      <Pill tone={hasScope(item) ? 'mint' : 'amber'}>{hasScope(item) ? (item.status || 'Assigned') : 'Needs placement'}</Pill>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
            <div className="mt-4 flex flex-col items-center gap-2 border-t border-slate-100 pt-4">
              <p className="text-[11px] font-semibold text-slate-400">Showing {pagedUsers.length} of {visible.length}</p>
              {(visibleLimit < visible.length || visibleLimit > 10) && (
                <div className="flex gap-2">
                  {visibleLimit < visible.length && <button type="button" onClick={() => setVisibleLimit((limit) => limit + 10)} className="inline-flex h-10 items-center rounded-lg border border-slate-200 bg-white px-5 text-xs font-bold text-slate-700 transition hover:bg-slate-50">Show more</button>}
                  {visibleLimit > 10 && <button type="button" onClick={() => setVisibleLimit(10)} className="inline-flex h-10 items-center rounded-lg border border-slate-200 bg-white px-5 text-xs font-bold text-slate-700 transition hover:bg-slate-50">Show less</button>}
                </div>
              )}
            </div>
          </div>
        )}
      </Panel>
      <UploadCsvForm open={csvOpen} onClose={() => setCsvOpen(false)} onImported={(newUsers) => remote.setItems((current) => [...newUsers, ...current])} />
    </div>
  )
}
