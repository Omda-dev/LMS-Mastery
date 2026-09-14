import { useState } from 'react'
import useSWR from 'swr'

export const inputClass = 'mt-1.5 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm outline-none focus:border-mint-400'

export function useRemoteList(key, loader) {
  const { data, error, mutate, isLoading } = useSWR(
    key || null,
    loader,
    // A loader whose key carries a page size changes key when more rows are
    // asked for. Without this the list would blank out to a skeleton on every
    // "load more" instead of growing.
    { keepPreviousData: true },
  )

  // Errors raised by an action on the list — a create that came back 422, a
  // delete that was refused. setError used to be an empty stub, so every page
  // built on this hook caught those failures and then showed the user nothing.
  const [actionError, setActionError] = useState('')

  const items = Array.isArray(data) ? data : data?.items || []

  // A loader may hand back a bare array or a { items, meta } envelope. Callers
  // only ever think in rows, so the updater is given the rows either way and
  // the envelope is put back around the result — otherwise a paginated list
  // would lose its meta, or a page calling .map on it would crash.
  const setItems = (updater) => mutate((current) => {
    const rows = Array.isArray(current) ? current : current?.items || []
    const next = typeof updater === 'function' ? updater(rows) : updater
    return Array.isArray(current) || current == null ? next : { ...current, items: next }
  }, false)

  return {
    items,
    meta: Array.isArray(data) ? null : data?.meta ?? null,
    setItems,
    loading: isLoading,
    // What the user just did outranks a stale failure to load the list.
    error: actionError || error?.message || (error ? 'Unable to load this list.' : ''),
    setError: setActionError,
    reload: () => mutate()
  }
}
