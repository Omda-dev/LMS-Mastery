import { Map } from 'lucide-react'
import { useCallback, useState } from 'react'
import { getWeaknessMap } from '../api/instructor'
import { EmptyState, ListSkeleton, PageIntro, Panel, ProgressBar, SectionHeader } from '../components/ui'
import { useRemoteList } from './InstructorShared'

export function WeaknessMap() {
  const [threshold, setThreshold] = useState(60)
  const [applied, setApplied] = useState(60)
  const load = useCallback(() => getWeaknessMap(applied), [applied])
  const { items, loading, error } = useRemoteList(`weakness-map?threshold=${applied}`, load)

  return (
    <div className="animate-in">
      <PageIntro eyebrow="Instructor" title="Mastery weakness map" description="Topics below the threshold for students in your teaching scope." action={<div className="flex items-center gap-2"><input type="number" min="0" max="100" value={threshold} onChange={(event) => setThreshold(Number(event.target.value))} className="w-20 rounded-xl border border-slate-200 px-3 py-2 text-xs font-bold" /><button onClick={() => setApplied(threshold)} className="rounded-xl bg-ink-900 px-4 py-2.5 text-xs font-bold text-white">Apply</button></div>} />
      {error && <p className="mb-4 rounded-xl bg-rose-50 px-4 py-3 text-sm font-semibold text-rose-700">{error}</p>}
      <Panel>
        <SectionHeader title={`Topics below ${applied}%`} subtitle="" />
        {loading && <ListSkeleton rows={5} />}
        {!loading && !items.length && <EmptyState icon={Map} title="No weak topics" description="Raise or lower the threshold, or wait for student evidence in your scope." />}
        {!!items.length && (
          <div className="divide-y divide-slate-100 px-5 pb-4 pt-2 sm:px-6">
            {items.map((item) => {
              const score = Number(item.score ?? item.mastery ?? item.percentage ?? 0)
              return (
                <div key={item.id || item.topic_id || item.name} className="grid gap-3 py-4 sm:grid-cols-[1fr_80px_220px] sm:items-center">
                  <div>
                    <p className="text-sm font-bold text-ink-950">{item.name || item.topic_name || item.topic?.name || 'Topic'}</p>
                    <p className="mt-1 text-xs text-slate-500">{item.students_count ?? item.student_count ?? 0} students · {item.band || ''}</p>
                  </div>
                  <p className="text-xl font-black text-ink-950">{score}%</p>
                  <ProgressBar value={score} color={score < 60 ? 'bg-rose-500' : 'bg-amber-500'} />
                </div>
              )
            })}
          </div>
        )}
      </Panel>
    </div>
  )
}

export default WeaknessMap
