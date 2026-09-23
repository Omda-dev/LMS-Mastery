import { Check, ChevronDown, X } from 'lucide-react'
import { useEffect, useMemo, useState } from 'react'
import { normalizeRoleId } from '../../context/roles'

const sameId = (left, right) => left != null && right != null && String(left) === String(right)
const sortedIds = (values) => [...new Set(values.map(String))].sort()
const groupLifecycle = (group) => {
  const status = String(group?.status || '').toLowerCase()
  if (status === 'end' || status === 'completed' || status === 'cancelled') return 'end'
  if (status === 'upcoming' || status === 'start' || status === 'planned') return 'upcoming'
  return 'active'
}
const isGroupAssignable = (group) => groupLifecycle(group) !== 'end'
const ASSIGNABLE_GROUP_MESSAGE = 'Only upcoming or active groups can be assigned.'

export function mergeAcademicScope(user, saved, submitted, options = {}) {
  const fromApi = saved && typeof saved === 'object' && !Array.isArray(saved) && (saved.id || saved.email || saved.academic_scope) ? saved : {}
  const submittedGroups = submitted.group_ids || (submitted.group_id ? [submitted.group_id] : [])
  const fallbackScopes = submitted.diploma_node_id && submittedGroups.length
    ? submittedGroups.map((groupId) => {
      const diploma = (options.diplomas || []).find((item) => sameId(item.id, submitted.diploma_node_id))
      const group = (options.groups || []).find((item) => sameId(item.id, groupId))
      return { diploma_node_id: submitted.diploma_node_id, group_id: groupId, diploma: diploma?.name || diploma?.title, group: group?.name }
    })
    : []
  const scopes = Array.isArray(fromApi.academic_scopes) ? fromApi.academic_scopes : fallbackScopes
  const scope = fromApi.academic_scope !== undefined ? fromApi.academic_scope : (scopes[0] || null)

  return { ...user, ...fromApi, id: fromApi.id || user.id, email: fromApi.email || user.email, role: fromApi.role || user.role, roles: fromApi.roles || user.roles, academic_scope: scope, academic_scopes: scopes }
}

const ScopeSelect = ({ value, onChange, disabled, placeholder, emptyLabel, options, width = 'w-[148px]' }) => (
  <label className={`relative ${width} shrink-0`}>
    <select value={value} disabled={disabled} aria-label={placeholder} onChange={onChange} className="h-9 w-full appearance-none rounded-lg border border-slate-200 bg-slate-50/80 px-2.5 pr-8 text-[12px] font-semibold text-ink-950 outline-none transition hover:border-slate-300 focus:border-mint-400 focus:bg-white focus:ring-4 focus:ring-teal-500/5 disabled:bg-slate-50 disabled:text-slate-400">
      <option value="">{options.length ? placeholder : emptyLabel}</option>
      {options.map((item) => <option key={item.id} value={String(item.id)}>{item.name || item.title}{groupLifecycle(item) === 'upcoming' && item.can_activate !== true ? ' (Upcoming)' : ''}</option>)}
    </select>
    <ChevronDown size={14} className="pointer-events-none absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400" />
  </label>
)

export function AcademicScopeEditor({ user, options, busy = false, onSave }) {
  const role = normalizeRoleId(user.role || user.roles?.[0])
  const isInstructor = role === 'instructor'
  const canAssignScope = role === 'student' || isInstructor
  const scopes = Array.isArray(user.academic_scopes) && user.academic_scopes.length ? user.academic_scopes : (user.academic_scope ? [user.academic_scope] : [])
  const firstScope = scopes[0] || {}
  const [diplomaId, setDiplomaId] = useState(firstScope.diploma_node_id ? String(firstScope.diploma_node_id) : '')
  const [groupIds, setGroupIds] = useState(sortedIds(scopes.map((scope) => scope.group_id).filter(Boolean)))
  const [groupToAdd, setGroupToAdd] = useState('')
  const [saved, setSaved] = useState(Boolean(firstScope.diploma_node_id && groupIds.length))
  const [localError, setLocalError] = useState('')
  const scopeKey = scopes.map((scope) => `${scope.diploma_node_id}:${scope.group_id}`).sort().join('|')

  useEffect(() => {
    const nextScopes = Array.isArray(user.academic_scopes) && user.academic_scopes.length ? user.academic_scopes : (user.academic_scope ? [user.academic_scope] : [])
    const nextFirst = nextScopes[0] || {}
    setDiplomaId(nextFirst.diploma_node_id ? String(nextFirst.diploma_node_id) : '')
    setGroupIds(sortedIds(nextScopes.map((scope) => scope.group_id).filter(Boolean)))
    setGroupToAdd('')
    setSaved(Boolean(nextFirst.diploma_node_id && nextScopes.length))
  }, [user.id, scopeKey])

  const diplomas = options.diplomas || []
  const groups = useMemo(() => (options.groups || []).filter((group) => !diplomaId || sameId(group.diploma_node_id || group.diploma_id, diplomaId)), [diplomaId, options.groups])
  const selectedGroups = groups.filter((group) => groupIds.includes(String(group.id)))
  const studentGroupOptions = groups.filter((group) => isGroupAssignable(group))
  const availableGroups = groups.filter((group) => isGroupAssignable(group) && !groupIds.includes(String(group.id)))
  const persistedGroupIds = sortedIds(scopes.map((scope) => scope.group_id).filter(Boolean))
  const hadPlacement = Boolean(firstScope.diploma_node_id && persistedGroupIds.length)
  const hasSelection = Boolean(diplomaId && groupIds.length)
  const dirty = hasSelection
    ? (String(firstScope.diploma_node_id || '') !== diplomaId || persistedGroupIds.join('|') !== sortedIds(groupIds).join('|'))
    : hadPlacement && (!diplomaId || !groupIds.length)

  if (!canAssignScope) return <span className="text-xs text-slate-400">Not applicable</span>

  const changeDiploma = (event) => {
    setDiplomaId(event.target.value)
    setGroupIds([])
    setGroupToAdd('')
    setSaved(false)
  }

  const persist = async () => {
    if (busy) return
    if (!diplomaId || !groupIds.length) {
      setLocalError('')
      setSaved(false)
      try {
        await onSave({ diploma_node_id: null, group_id: null, group_ids: [] })
        setSaved(false)
      } catch (failure) {
        setLocalError(failure?.message || 'Unable to clear academic scope.')
      }
      return
    }
    const notAssignable = selectedGroups.find((group) => !isGroupAssignable(group))
    if (notAssignable) {
      setLocalError(ASSIGNABLE_GROUP_MESSAGE)
      setSaved(false)
      return
    }
    setLocalError(''); setSaved(false)
    try {
      await onSave(isInstructor
        ? { diploma_node_id: diplomaId, group_ids: groupIds }
        : { diploma_node_id: diplomaId, group_id: groupIds[0] })
      setSaved(true)
    } catch (failure) {
      setSaved(false)
      setLocalError(failure?.message || 'Unable to save academic scope.')
    }
  }

  return <div className="flex flex-col items-start gap-1">
    <div className="flex flex-wrap items-center gap-2">
      <ScopeSelect value={diplomaId} disabled={busy} placeholder="Diploma" emptyLabel="No diplomas" options={diplomas} width="w-[150px]" onChange={changeDiploma} />
      {isInstructor ? <ScopeSelect value={groupToAdd} disabled={busy || !diplomaId} placeholder="Add group" emptyLabel={diplomaId ? 'No groups' : 'Group'} options={availableGroups} width="w-[132px]" onChange={(event) => { const value = event.target.value; setGroupToAdd(''); if (!value) return; const group = availableGroups.find((item) => sameId(item.id, value)); if (!isGroupAssignable(group)) { setLocalError(ASSIGNABLE_GROUP_MESSAGE); return } setLocalError(''); setGroupIds((current) => [...current, value]); setSaved(false) }} /> : <ScopeSelect value={groupIds[0] || ''} disabled={busy || !diplomaId} placeholder="Group" emptyLabel={diplomaId ? 'No groups' : 'Group'} options={studentGroupOptions} width="w-[132px]" onChange={(event) => { const value = event.target.value; const group = studentGroupOptions.find((item) => sameId(item.id, value)); if (value && !isGroupAssignable(group)) { setLocalError(ASSIGNABLE_GROUP_MESSAGE); setGroupIds([]); setSaved(false); return } setLocalError(''); setGroupIds(value ? [value] : []); setSaved(false) }} />}
      {dirty || busy ? <button type="button" disabled={busy || (Boolean(diplomaId) !== Boolean(groupIds.length))} onClick={persist} className="h-9 rounded-lg bg-ink-900 px-3 text-[11px] font-bold text-white disabled:opacity-50">{busy ? 'Saving…' : hasSelection ? 'Save' : 'Clear placement'}</button> : saved ? <span className="inline-flex h-9 items-center gap-1 rounded-lg bg-emerald-50 px-2.5 text-[11px] font-bold text-emerald-700"><Check size={13} /> Saved</span> : null}
    </div>
    {isInstructor && !!selectedGroups.length && <div className="flex max-w-[340px] flex-wrap gap-1.5 pt-1">{selectedGroups.map((group) => <span key={group.id} className="inline-flex items-center gap-1 rounded-md border border-mint-200 bg-mint-50 px-2 py-1 text-[10px] font-bold text-mint-800">{group.name || group.title}<button type="button" disabled={busy} aria-label={`Remove ${group.name || group.title}`} onClick={() => { setGroupIds((current) => current.filter((id) => id !== String(group.id))); setSaved(false) }} className="rounded text-mint-700 hover:bg-mint-100 disabled:opacity-50"><X size={11} /></button></span>)}</div>}
    {isInstructor && diplomaId && !groupIds.length && <p className="text-[10px] font-semibold text-amber-700">Add at least one group for this instructor.</p>}
    {localError && <p className="text-[10px] font-semibold text-rose-600">{localError}</p>}
  </div>
}
