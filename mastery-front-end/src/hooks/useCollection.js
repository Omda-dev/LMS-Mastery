import useSWR from 'swr'
import { fetchCollection } from '../api/portal'

export const useCollection = (path) => {
  // SWR automatically dedups identical paths, caches data globally,
  // and revalidates in the background on focus/reconnect.
  const { data, error, mutate, isLoading } = useSWR(
    path || null,
    (url) => fetchCollection(url)
  )

  const items = Array.isArray(data) ? data : []

  return {
    items,
    setItems: (updater) => mutate(updater, false), // Optimistic update without revalidating immediately
    loading: isLoading,
    error: error?.message || (error ? 'Unable to load this list.' : ''),
    reload: () => mutate()
  }
}
