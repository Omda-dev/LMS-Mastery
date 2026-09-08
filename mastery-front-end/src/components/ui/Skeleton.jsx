import { Shimmer } from 'react-shimmer'
import { Panel } from './Panel'

function Block({ className = '' }) {
  return (
    <div className={`overflow-hidden rounded-lg ${className}`}>
      <Shimmer width={640} height={48} className="!h-full !w-full !max-h-full !max-w-full" />
    </div>
  )
}

export function StatGridSkeleton({ count = 4, className = '' }) {
  return (
    <div role="status" aria-label="Loading summary" className={`grid gap-4 sm:grid-cols-2 xl:grid-cols-4 ${className}`}>
      {Array.from({ length: count }, (_, index) => (
        <Panel key={index} className="min-h-[148px] p-5">
          <div className="flex items-start justify-between">
            <Block className="h-10 w-10 rounded-xl" />
            <Block className="h-3 w-20" />
          </div>
          <Block className="mt-5 h-8 w-24" />
          <Block className="mt-2 h-3 w-28" />
        </Panel>
      ))}
    </div>
  )
}

export function ListSkeleton({ rows = 4, className = '' }) {
  return (
    <div role="status" aria-label="Loading content" className={`divide-y divide-slate-100 px-5 pb-3 pt-3 sm:px-6 ${className}`}>
      {Array.from({ length: rows }, (_, index) => (
        <div key={index} className="flex min-h-[76px] items-center gap-4 py-4">
          <Block className="h-11 w-11 shrink-0 rounded-xl" />
          <div className="min-w-0 flex-1">
            <Block className="h-4 w-2/5" />
            <Block className="mt-2 h-3 w-3/5" />
          </div>
          <Block className="hidden h-8 w-24 sm:block" />
        </div>
      ))}
    </div>
  )
}

export function TableSkeleton({ rows = 5, columns = 5, className = '' }) {
  return (
    <div role="status" aria-label="Loading table" className={`overflow-hidden px-5 pb-5 pt-4 sm:px-6 ${className}`}>
      <div className="grid gap-4 border-b border-slate-100 pb-3" style={{ gridTemplateColumns: `repeat(${columns}, minmax(80px, 1fr))` }}>
        {Array.from({ length: columns }, (_, index) => <Block key={index} className="h-3 w-3/4" />)}
      </div>
      {Array.from({ length: rows }, (_, row) => (
        <div key={row} className="grid min-h-[58px] items-center gap-4 border-b border-slate-100 last:border-0" style={{ gridTemplateColumns: `repeat(${columns}, minmax(80px, 1fr))` }}>
          {Array.from({ length: columns }, (_, column) => <Block key={column} className={`h-3 ${column === 0 ? 'w-4/5' : 'w-3/5'}`} />)}
        </div>
      ))}
    </div>
  )
}

export function DetailSkeleton({ className = '' }) {
  return (
    <div role="status" aria-label="Loading details" className={`grid gap-6 xl:grid-cols-[1.15fr_.85fr] ${className}`}>
      {[0, 1].map((column) => (
        <Panel key={column} className="min-h-[340px] p-6">
          <Block className="h-6 w-44" />
          <Block className="mt-3 h-3 w-64 max-w-full" />
          <div className="mt-7 space-y-5">
            {Array.from({ length: column ? 3 : 4 }, (_, index) => (
              <div key={index} className="flex items-center gap-4">
                <Block className="h-10 w-10 shrink-0 rounded-xl" />
                <div className="flex-1"><Block className="h-4 w-2/5" /><Block className="mt-2 h-3 w-3/5" /></div>
              </div>
            ))}
          </div>
        </Panel>
      ))}
    </div>
  )
}

export function PageShimmer() {
  return (
    <div className="animate-in">
      <div className="mb-6 space-y-3">
        <Block className="h-3 w-32" />
        <Block className="h-8 w-64 max-w-full" />
        <Block className="h-4 w-96 max-w-full" />
      </div>
      <StatGridSkeleton className="mb-6" />
      <Panel className="overflow-hidden">
        <div className="border-b border-slate-100 px-5 py-4 sm:px-6">
          <Block className="h-4 w-40" />
          <Block className="mt-2 h-3 w-56" />
        </div>
        <ListSkeleton rows={5} />
      </Panel>
    </div>
  )
}
