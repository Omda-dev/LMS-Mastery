import { CheckCircle2, FolderOpen, Pencil, Search, Trash2, XCircle } from 'lucide-react'
import { useEffect, useMemo, useState } from 'react'
import { unwrapRecord } from '../../api/unwrap'
import { bulkDeleteMaterials, deleteMaterial, reviewMaterialDeletion, setMaterialProcessingStatus } from '../../api/portal'
import { CAPABILITY, itemAllows } from '../../context/permissions'
import { ROLE_IDS } from '../../context/roles'
import { useUser } from '../../context/UserContext'
import { EmptyState, Modal, Panel, Pill, SectionHeader, TableSkeleton } from '../ui'
import { EditMaterialForm } from './EditMaterialForm'

const SEARCH_LIMIT = 80
const filterClass = 'h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm outline-none focus:border-mint-400 disabled:bg-slate-50 disabled:text-slate-400'

const labelOf = (value) => {
  if (value && typeof value === 'object') return String(value.name || value.title || '').trim()
  return String(value || '').trim()
}

const materialDiploma = (item) => labelOf(item.diploma || item.course || item.diploma_node)
const materialSession = (item) => labelOf(item.session || item.session_node)
const materialGroup = (item) => labelOf(item.group || item.group_name)

const uniqueLabels = (list, getter) => [...new Set(list.map(getter).filter(Boolean))].sort((a, b) => a.localeCompare(b))

const materialSearchHaystack = (item) => [
  item.name,
  item.title,
  item.original_name,
  materialDiploma(item),
  materialSession(item),
  materialGroup(item),
].join(' ').toLowerCase()

const matchesMaterialQuery = (item, query) => {
  if (!query) return true
  const haystack = materialSearchHaystack(item)
  if (haystack.includes(query)) return true
  return query.split(/\s+/).filter(Boolean).every((token) => haystack.includes(token))
}

// Approval is decided by reviewed_at, not by status.
// status is written automatically by the AI service (indexed / skipped / failed)
// and has nothing to do with academic review, so a "skipped" or "indexed"
// material stays pending until an academic or reviewer actually approves it.
const materialStatus = (item) => String(item.status || '').toLowerCase()
const isRejected = (item) => materialStatus(item) === 'failed'
const isReviewed = (item) => Boolean(item.reviewed_at || item.reviewer?.name || item.reviewer_name)

const needsReview = (item) => !isReviewed(item)

const uploaderName = (item) => item.uploader?.name || item.uploader_name || item.uploaded_by_name || '—'
const reviewerName = (item) => {
  if (!isReviewed(item)) return '—'
  return item.reviewer?.name || item.reviewer_name || '—'
}

const reviewerLine = (item) => {
  if (isRejected(item) && isReviewed(item)) {
    const name = reviewerName(item)
    return name === '—' ? 'Rejected' : `Rejected by ${name}`
  }
  if (reviewerName(item) === '—') return 'Not approved yet'
  return `Approved by ${reviewerName(item)}`
}

const formatUploadTime = (value) => {
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return '—'
  const day = date.getDate()
  const month = date.toLocaleString('en-GB', { month: 'short' })
  const year = date.getFullYear()
  const time = date.toLocaleString('en-US', { hour: 'numeric', minute: '2-digit', hour12: true })
  return `${day} ${month} ${year}, ${time}`
}

// The badge shows approval state — that is what the instructor and the academic
// care about. Indexing state appears as a secondary line beneath it.
const approvalLabel = (item) => {
  if (isRejected(item)) return 'Rejected'
  return isReviewed(item) ? 'Approved' : 'Pending approval'
}

const approvalTone = (item) => {
  if (isRejected(item)) return 'rose'
  return isReviewed(item) ? 'mint' : 'amber'
}

const indexingLabel = (item) => {
  if (isRejected(item) && isReviewed(item)) return 'Not available to students'
  const value = materialStatus(item)
  if (value === 'skipped') return 'Already indexed'
  if (value === 'indexed' || value === 'published') return 'Indexed'
  if (value === 'failed') return 'Indexing failed'
  return item.status || 'Processing'
}

export function MaterialLibrary({ items, loading, diplomas = [], sessions = [], onUpdated, onRemoved, onBulkRemoved }) {
  const { can, activeRole } = useUser()
  const isAcademic = activeRole === ROLE_IDS.ACADEMIC_ADMINISTRATOR
  const isReviewer = activeRole === ROLE_IDS.CONTENT_REVIEWER
  const isSystem = activeRole === ROLE_IDS.SYSTEM_ADMINISTRATOR
  const canModerate = isAcademic || isReviewer
  const [editing, setEditing] = useState(null)
  const [busyId, setBusyId] = useState(null)
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')
  const [confirmation, setConfirmation] = useState(null)
  const [search, setSearch] = useState('')
  const [diplomaFilter, setDiplomaFilter] = useState('')
  const [sessionFilter, setSessionFilter] = useState('')
  const [groupFilter, setGroupFilter] = useState('')
  const [visibleLimit, setVisibleLimit] = useState(10)
  const [rejecting, setRejecting] = useState(null)
  const [reason, setReason] = useState('')

  // Multi-select + bulk delete — same Set-based pattern as QuestionBank.jsx's
  // selectedIds/toggleRow/toggleAll/clearSelection. Only ever shown/usable
  // for roles that can already delete a single material (canModerate below).
  const [selectedIds, setSelectedIds] = useState(() => new Set())
  const [bulkDeleting, setBulkDeleting] = useState(false)

  const query = search.trim().toLowerCase()
  const diplomaOptions = uniqueLabels(items, materialDiploma)
  const scopedByDiploma = diplomaFilter ? items.filter((item) => materialDiploma(item) === diplomaFilter) : items
  const sessionOptions = uniqueLabels(scopedByDiploma, materialSession)
  const scopedBySession = sessionFilter ? scopedByDiploma.filter((item) => materialSession(item) === sessionFilter) : scopedByDiploma
  const groupOptions = uniqueLabels(scopedBySession, materialGroup)
  const visibleItems = scopedBySession.filter((item) => {
    if (groupFilter && materialGroup(item) !== groupFilter) return false
    return matchesMaterialQuery(item, query)
  })
  const pagedItems = visibleItems.slice(0, visibleLimit)
  const hasFilters = Boolean(query || diplomaFilter || sessionFilter || groupFilter)

  useEffect(() => { setVisibleLimit(10) }, [query, diplomaFilter, sessionFilter, groupFilter, items.length])

  // Selection: scoped to the currently rendered rows only (pagedItems, not
  // every filtered result) — a row not currently on screen can never be
  // selected or silently swept up by "select all". A filter/search change
  // can hide a previously-selected row from view, so selection is cleared
  // then; "Show more" only ever reveals additional rows (never hides one),
  // so it does not clear selection.
  const currentPageIds = useMemo(() => new Set(pagedItems.map((item) => item.id)), [pagedItems])
  const allSelected = currentPageIds.size > 0 && [...currentPageIds].every((id) => selectedIds.has(id))
  useEffect(() => { setSelectedIds(new Set()) }, [query, diplomaFilter, sessionFilter, groupFilter])

  const toggleRow = (id) => setSelectedIds((current) => {
    const next = new Set(current)
    if (next.has(id)) next.delete(id); else next.add(id)
    return next
  })
  const toggleAll = () => setSelectedIds(allSelected ? new Set() : new Set(currentPageIds))
  const clearSelection = () => setSelectedIds(new Set())

  const removeMaterial = async (material) => {
    if (busyId || bulkDeleting) return false
    setBusyId(material.id)
    setError('')
    setSuccess('')
    try {
      await deleteMaterial(material.id)
      onRemoved(material.id)
      setSuccess('Material deleted successfully.')
      return true
    } catch (requestError) {
      setError(requestError.message || 'Unable to delete this material.')
      return false
    } finally {
      setBusyId(null)
    }
  }

  const reviewContent = async (material, status, errorText = '') => {
    if (status === 'failed' && !errorText.trim()) {
      setError('Add a rejection reason before rejecting this material.')
      return false
    }
    setBusyId(material.id)
    setError('')
    setSuccess('')
    try {
      const payload = await setMaterialProcessingStatus(material.id, status, errorText)
      const updated = unwrapRecord(payload)
      onUpdated(updated?.id ? updated : (updated?.data ?? updated))
      setRejecting(null)
      setReason('')
      return true
    } catch (requestError) {
      const timedOut = requestError.status === 504 || requestError.message === 'The server took too long to respond.'
      setError(timedOut
        ? 'Indexing this material took longer than 10 minutes. Please try again.'
        : (requestError.message || 'Unable to review this material.'))
      return false
    } finally {
      setBusyId(null)
    }
  }

  const reviewDeletion = async (material, decision) => {
    if (busyId || bulkDeleting) return false
    setBusyId(material.id)
    setError('')
    setSuccess('')
    try {
      const payload = await reviewMaterialDeletion(material.id, decision)
      if (decision === 'approve') {
        onRemoved(material.id)
        setSuccess('Material deleted successfully.')
      } else {
        const updated = unwrapRecord(payload)
        onUpdated(updated?.id ? updated : (updated?.data ?? updated))
      }
      return true
    } catch (requestError) {
      setError(requestError.message || 'Unable to review this deletion request.')
      return false
    } finally {
      setBusyId(null)
    }
  }

  // Bulk delete — same permanent/hard-delete semantics as removeMaterial()
  // above, for the selected ids in one request. Only ever reachable via the
  // bulk action bar, itself gated on canModerate (§ selection UI below).
  const performBulkDelete = async (ids) => {
    if (busyId || bulkDeleting) return false
    setBulkDeleting(true)
    setError('')
    setSuccess('')
    try {
      const payload = await bulkDeleteMaterials(ids)
      const deletedIds = unwrapRecord(payload)?.deleted_ids ?? ids
      onBulkRemoved(deletedIds)
      setSelectedIds(new Set())
      setSuccess('Selected materials deleted successfully.')
      return true
    } catch (requestError) {
      // Keep the selection intact on failure so the user can retry without
      // re-selecting everything.
      setError(requestError.message || 'Unable to delete the selected materials.')
      return false
    } finally {
      setBulkDeleting(false)
    }
  }

  const openConfirmation = (material, action) => setConfirmation({ material, action })
  const openBulkConfirmation = () => setConfirmation({ material: null, action: 'bulk-delete', ids: [...selectedIds] })

  const confirmAction = async () => {
    if (!confirmation) return
    const { material, action, ids } = confirmation
    const completed = action === 'bulk-delete'
      ? await performBulkDelete(ids)
      : action === 'delete'
        ? await removeMaterial(material)
        : await reviewDeletion(material, action)
    if (completed) setConfirmation(null)
  }

  const bulkCount = confirmation?.ids?.length ?? 0
  const confirmationCopy = confirmation && (confirmation.action === 'bulk-delete' ? {
    title: `Delete ${bulkCount} selected material${bulkCount === 1 ? '' : 's'}?`,
    description: `This will permanently delete the ${bulkCount} selected material${bulkCount === 1 ? '' : 's'} and ${bulkCount === 1 ? 'its uploaded file' : 'their uploaded files'}. This action cannot be undone. Only Academic Administrators and Content Reviewers can delete materials.`,
    button: `Delete ${bulkCount} material${bulkCount === 1 ? '' : 's'}`,
    tone: 'rose',
  } : {
    delete: {
      title: 'Delete material',
      description: 'This will permanently delete the material and its uploaded file. Only Academic Administrators and Content Reviewers can delete materials.',
      button: 'Delete material',
      tone: 'rose',
    },
    approve: {
      title: 'Approve material deletion',
      description: 'This will permanently delete the material and its uploaded file.',
      button: 'Delete material',
      tone: 'rose',
    },
    reject: {
      title: 'Reject deletion request',
      description: 'The deletion request will be cancelled and the material will remain available.',
      button: 'Keep material',
      tone: 'slate',
    },
  }[confirmation.action])

  return (
    <>
      <Panel>
        <SectionHeader title="Material library" subtitle={canModerate ? 'Academic Administrators and Content Reviewers can approve or delete materials.' : 'Uploaded files stay listed here. Approve and delete actions are limited to Academic Administrators and Content Reviewers.'} />
        {!!items.length && (
          <div className="grid gap-3 px-5 pt-4 sm:grid-cols-2 sm:px-6 xl:grid-cols-4">
            <div className="relative">
              <Search size={15} className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
              <input
                type="search"
                value={search}
                maxLength={SEARCH_LIMIT}
                onChange={(event) => setSearch(event.target.value.slice(0, SEARCH_LIMIT))}
                placeholder="Search by name, diploma, session, or group…"
                className="h-10 w-full rounded-xl border border-slate-200 bg-white pl-9 pr-3 text-sm outline-none focus:border-mint-400"
              />
            </div>
            <select
              aria-label="Filter by diploma"
              value={diplomaFilter}
              onChange={(event) => { setDiplomaFilter(event.target.value); setSessionFilter(''); setGroupFilter('') }}
              className={filterClass}
            >
              <option value="">All diplomas</option>
              {diplomaOptions.map((option) => <option key={option} value={option}>{option}</option>)}
            </select>
            <select
              aria-label="Filter by session"
              value={sessionFilter}
              disabled={!sessionOptions.length}
              onChange={(event) => { setSessionFilter(event.target.value); setGroupFilter('') }}
              className={filterClass}
            >
              <option value="">All sessions</option>
              {sessionOptions.map((option) => <option key={option} value={option}>{option}</option>)}
            </select>
            <select
              aria-label="Filter by group"
              value={groupFilter}
              disabled={!groupOptions.length}
              onChange={(event) => setGroupFilter(event.target.value)}
              className={filterClass}
            >
              <option value="">All groups</option>
              {groupOptions.map((option) => <option key={option} value={option}>{option}</option>)}
            </select>
          </div>
        )}
        {canModerate && selectedIds.size > 0 && (
          <div className="mx-5 mt-4 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-mint-400 bg-teal-50 px-4 py-3 sm:mx-6">
            <p className="text-xs font-bold text-ink-950">{selectedIds.size} material{selectedIds.size === 1 ? '' : 's'} selected</p>
            <div className="flex gap-2">
              <button type="button" onClick={clearSelection} className="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-bold text-slate-600 hover:bg-slate-50">Clear selection</button>
              <button type="button" disabled={bulkDeleting} onClick={() => { setError(''); openBulkConfirmation() }} className="rounded-lg bg-rose-700 px-3 py-1.5 text-xs font-bold text-white hover:bg-rose-800 disabled:opacity-60">Delete selected</button>
            </div>
          </div>
        )}
        {error && <p className="mx-5 mt-4 rounded-xl bg-rose-50 px-4 py-3 text-xs font-semibold text-rose-700 sm:mx-6">{error}</p>}
        {success && !error && <p className="mx-5 mt-4 rounded-xl bg-emerald-50 px-4 py-3 text-xs font-semibold text-emerald-800 sm:mx-6">{success}</p>}
        {loading && <TableSkeleton columns={canModerate ? 7 : 6} />}
        {!loading && !items.length && <EmptyState icon={FolderOpen} title="No materials loaded" description="Uploaded learning materials will appear here." />}
        {!loading && !!items.length && !visibleItems.length && <EmptyState icon={Search} title="No matching materials" description={hasFilters ? 'Nothing matches this name, diploma, session, or group. Try a different filter.' : 'Uploaded learning materials will appear here.'} />}
        {!!visibleItems.length && (
          <div className="overflow-x-auto px-5 pb-5 sm:px-6">
            <table className="mt-4 w-full min-w-[860px] table-fixed text-left text-sm">
              <thead className="text-[10px] uppercase tracking-wider text-slate-400">
                <tr>
                  {canModerate && (
                    <th className="w-8 pb-3 pr-2">
                      <input
                        type="checkbox"
                        aria-label="Select all currently rendered materials"
                        checked={allSelected}
                        onChange={toggleAll}
                        className="h-4 w-4 rounded border-slate-300 text-rose-700 focus:ring-rose-500"
                      />
                    </th>
                  )}
                  <th className="w-10 pb-3 pr-3">#</th>
                  <th className="w-[24%] pb-3 pr-4">Material</th>
                  <th className="w-[20%] pb-3 pr-4">Academic scope</th>
                  <th className="w-[22%] pb-3 pr-4">Upload & approval</th>
                  <th className="w-[12%] pb-3 pr-4">Status</th>
                  <th className="w-[18%] pb-3 text-right">Actions</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {pagedItems.map((item, index) => {
                  const pending = item.deletion_status === 'requested'
                  const pendingReview = needsReview(item)
                  const permissions = item.permissions || {}
                  const busy = busyId === item.id
                  const allowEdit = isAcademic || isSystem || itemAllows(permissions.update, CAPABILITY.MATERIAL_UPDATE, can)
                  const allowDelete = canModerate
                  const allowApprove = canModerate || itemAllows(permissions.approve, CAPABILITY.MATERIAL_REVIEW, can)
                  return (
                    <tr key={item.id} className="align-top">
                      {canModerate && (
                        <td className="py-3.5 pr-2">
                          <input
                            type="checkbox"
                            aria-label={`Select ${item.name || item.title}`}
                            checked={selectedIds.has(item.id)}
                            onChange={() => toggleRow(item.id)}
                            className="h-4 w-4 rounded border-slate-300 text-rose-700 focus:ring-rose-500"
                          />
                        </td>
                      )}
                      <td className="py-3.5 pr-3 text-xs font-bold text-slate-400">{index + 1}</td>
                      <td className="py-3.5 pr-4">
                        <p className="break-words font-bold leading-5 text-ink-950">{item.name || item.title}</p>
                        <p className="mt-1 text-[11px] font-medium text-slate-400">{item.type}{item.size ? ` · ${item.size}` : ''}</p>
                        {item.processing_error && <p className="mt-1 text-[11px] font-medium leading-4 text-rose-600">{item.processing_error}</p>}
                      </td>
                      <td className="py-3.5 pr-4">
                        <p className="font-semibold leading-5 text-ink-950">{item.diploma || item.course || '—'}</p>
                        <p className="mt-1 text-[11px] leading-4 text-slate-500">{item.session || '—'}</p>
                        {item.topic && <p className="mt-0.5 text-[11px] leading-4 text-slate-400">{item.topic}</p>}
                        <p className="mt-0.5 text-[11px] leading-4 text-slate-400">{item.group || item.group_name || '—'}</p>
                      </td>
                      <td className="py-3.5 pr-4">
                        <p className="font-semibold leading-5 text-ink-950">{uploaderName(item)}</p>
                        <p className="mt-1 text-[11px] leading-4 text-slate-500">{formatUploadTime(item.created_at || item.uploaded_at)}</p>
                        <p className="mt-1 text-[11px] leading-4 text-slate-400">{reviewerLine(item)}</p>
                      </td>
                      <td className="py-3.5 pr-4">
                        <div className="flex flex-col items-start gap-1.5">
                          <Pill tone={approvalTone(item)}>{approvalLabel(item)}</Pill>
                          <span className="text-[11px] leading-4 text-slate-400">{indexingLabel(item)}</span>
                          {pending && <Pill tone="amber">Deletion requested</Pill>}
                        </div>
                      </td>
                      <td className="py-3.5">
                        <div className="flex flex-col items-end gap-2">
                          <div className="flex flex-wrap justify-end gap-1.5">
                            {allowApprove && pendingReview && rejecting !== item.id && (
                              <>
                                <button type="button" disabled={busy} onClick={() => reviewContent(item, 'indexed')} className="inline-flex items-center gap-1 rounded-lg bg-ink-900 px-2.5 py-1.5 text-[11px] font-bold text-white disabled:opacity-50"><CheckCircle2 size={13} />{busy ? 'Saving…' : 'Approve'}</button>
                                <button type="button" disabled={busy} onClick={() => { setRejecting(item.id); setReason(''); setError('') }} className="inline-flex items-center gap-1 rounded-lg border border-rose-200 px-2.5 py-1.5 text-[11px] font-bold text-rose-700 disabled:opacity-50"><XCircle size={13} />Reject</button>
                              </>
                            )}
                            {allowEdit && <button type="button" disabled={busy} onClick={() => setEditing(item)} className="inline-flex items-center gap-1 rounded-lg border border-slate-200 px-2.5 py-1.5 text-[11px] font-bold text-slate-700 hover:bg-slate-50"><Pencil size={13} /> Edit</button>}
                            {allowDelete && <button type="button" disabled={busy || Boolean(busyId) || bulkDeleting} onClick={() => openConfirmation(item, 'delete')} className="inline-flex items-center gap-1 rounded-lg border border-rose-200 px-2.5 py-1.5 text-[11px] font-bold text-rose-700 hover:bg-rose-50 disabled:opacity-50"><Trash2 size={13} /> Delete</button>}
                          </div>
                          {allowApprove && pendingReview && rejecting === item.id && (
                            <div className="flex w-full max-w-[220px] flex-col gap-2">
                              <input value={reason} maxLength={100} onChange={(event) => setReason(event.target.value.slice(0, 100))} placeholder="Reason for rejection" className="h-9 w-full rounded-lg border border-slate-200 px-2.5 text-xs outline-none focus:border-mint-400" />
                              <div className="flex justify-end gap-2">
                                <button type="button" onClick={() => { setRejecting(null); setReason('') }} className="rounded-lg border border-slate-200 px-3 py-1.5 text-[10px] font-bold text-slate-600">Cancel</button>
                                <button type="button" disabled={busy || !reason.trim()} onClick={() => reviewContent(item, 'failed', reason.trim())} className="rounded-lg bg-rose-700 px-3 py-1.5 text-[10px] font-bold text-white disabled:opacity-50">{busy ? 'Saving…' : 'Confirm reject'}</button>
                              </div>
                            </div>
                          )}
                        </div>
                      </td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
            <div className="mt-4 flex flex-col items-center gap-2 border-t border-slate-100 pt-4">
              <p className="text-[11px] font-semibold text-slate-400">Showing {pagedItems.length} of {visibleItems.length}</p>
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
      {editing && <EditMaterialForm material={editing} diplomas={diplomas} sessions={sessions} onClose={() => setEditing(null)} onUpdated={onUpdated} />}
      {confirmation && confirmationCopy && (() => {
        const confirmBusy = confirmation.action === 'bulk-delete' ? bulkDeleting : busyId === confirmation.material?.id
        return (
          <Modal title={confirmationCopy.title} onClose={confirmBusy ? () => {} : () => setConfirmation(null)}>
            <div className="space-y-4">
              <div className={`rounded-xl border px-3 py-3 ${confirmationCopy.tone === 'rose' ? 'border-rose-100 bg-rose-50' : 'border-slate-200 bg-slate-50'}`}>
                {confirmation.material && <p className="text-sm font-bold text-ink-950">{confirmation.material.name || confirmation.material.title}</p>}
                <p className={confirmation.material ? 'mt-1 text-xs leading-5 text-slate-600' : 'text-xs leading-5 text-slate-600'}>{confirmationCopy.description}</p>
              </div>
              {error && <p className="rounded-xl bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700">{error}</p>}
              <div className="flex justify-end gap-2">
                <button type="button" onClick={() => setConfirmation(null)} disabled={confirmBusy} className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-700 disabled:opacity-50">Cancel</button>
                <button type="button" onClick={confirmAction} disabled={confirmBusy} className={`rounded-xl px-4 py-2.5 text-xs font-bold text-white disabled:opacity-50 ${confirmationCopy.tone === 'rose' ? 'bg-rose-700 hover:bg-rose-800' : 'bg-ink-900 hover:bg-slate-800'}`}>{confirmBusy ? 'Saving…' : confirmationCopy.button}</button>
              </div>
            </div>
          </Modal>
        )
      })()}
    </>
  )
}
