import { useState } from 'react'
import useSWR from 'swr'

export const inputClass = 'mt-1.5 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm outline-none focus:border-mint-400'

export function useRemoteList(key, loader) {
  const { data, error, mutate, isLoading } = useSWR(
    key || null,
    loader
  )

  // Errors raised by an action on the list — a create that came back 422, a
  // delete that was refused. setError used to be an empty stub, so every page
  // built on this hook caught those failures and then showed the user nothing.
  const [actionError, setActionError] = useState('')

  const items = Array.isArray(data) ? data : data?.items || []

  return {
    items,
    setItems: (updater) => mutate(updater, false),
    loading: isLoading,
    // What the user just did outranks a stale failure to load the list.
    error: actionError || error?.message || (error ? 'Unable to load this list.' : ''),
    setError: setActionError,
    reload: () => mutate()
  }
}
