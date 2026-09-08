export function CollectionBanner({ error, onRetry }) {
  if (!error) return null

  return (
    <div className="mb-4 flex flex-col gap-3 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700 sm:flex-row sm:items-center sm:justify-between">
      <p>{error}</p>
      {onRetry && (
        <button type="button" onClick={onRetry} className="shrink-0 rounded-lg border border-rose-200 bg-white px-3 py-1.5 text-xs font-bold text-rose-700">
          Retry
        </button>
      )}
    </div>
  )
}
