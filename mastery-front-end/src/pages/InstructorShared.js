import useSWR from 'swr'

export const inputClass = 'mt-1.5 w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm outline-none focus:border-mint-400'

export function useRemoteList(key, loader) {
  const { data, error, mutate, isLoading } = useSWR(
    key || null,
    loader
  )

  const items = Array.isArray(data) ? data : data?.items || []

  return {
    items,
    setItems: (updater) => mutate(updater, false),
    loading: isLoading,
    error: error?.message || (error ? 'Unable to load this list.' : ''),
    setError: () => {}, // Compatibility stub for manual error setting
    reload: () => mutate()
  }
}
