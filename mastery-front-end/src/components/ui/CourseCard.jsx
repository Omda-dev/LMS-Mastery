import { ArrowUpRight, ChevronRight, Star } from 'lucide-react'
import { Panel } from './Panel'
import { Pill } from './Pill'
import { ProgressBar } from './ProgressBar'

function CourseArt({ course, compact = false }) {
  return (
    <div className={`relative overflow-hidden bg-gradient-to-br ${course.color} ${compact ? 'h-20 w-24 rounded-xl' : 'h-36 w-full rounded-t-2xl'}`}>
      <div className="absolute -right-5 -top-7 h-24 w-24 rounded-full border border-white/20 bg-white/10" />
      <div className="absolute -bottom-10 -left-5 h-28 w-28 rounded-full border border-white/15 bg-black/5" />
      <span className={`absolute font-bold tracking-tight text-white ${compact ? 'bottom-3 left-3 text-sm' : 'bottom-5 left-5 text-2xl'}`}>{course.short}</span>
    </div>
  )
}

export function CourseCard({ course, enrolled = false, onAction }) {
  return (
    <Panel className="group overflow-hidden transition duration-300 hover:-translate-y-1 hover:shadow-xl">
      <CourseArt course={course} />
      <div className="p-5">
        <div className="mb-3 flex items-center justify-between">
          <Pill>{course.category}</Pill>
          <div className="flex items-center gap-1 text-xs font-semibold text-slate-500"><Star size={13} className="fill-amber-400 text-amber-400" />{course.rating}</div>
        </div>
        <h3 className="min-h-12 font-bold leading-6 text-ink-950">{course.title}</h3>
        <p className="mt-1 text-xs text-slate-500">By {course.instructor}</p>
        {enrolled ? (
          <div className="mt-5">
            <div className="mb-2 flex justify-between text-xs"><span className="font-semibold text-slate-600">Course progress</span><span className="font-bold text-ink-950">{course.progress}%</span></div>
            <ProgressBar value={course.progress} />
            <button onClick={() => onAction?.(course)} className="mt-4 flex w-full items-center justify-center gap-2 rounded-xl bg-ink-900 px-4 py-2.5 text-sm font-bold text-white transition hover:bg-ink-800">Continue learning <ChevronRight size={16} /></button>
          </div>
        ) : (
          <div className="mt-5 flex items-center justify-between border-t border-slate-100 pt-4">
            <div className="text-xs text-slate-500"><span className="font-bold text-slate-700">{course.lessons}</span> lessons · {course.duration}</div>
            <button onClick={() => onAction?.(course)} className="grid h-9 w-9 place-items-center rounded-lg bg-slate-100 text-ink-900 transition hover:bg-mint-500 hover:text-white"><ArrowUpRight size={17} /></button>
          </div>
        )}
      </div>
    </Panel>
  )
}
