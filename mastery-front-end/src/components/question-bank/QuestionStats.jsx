import { FileQuestion } from 'lucide-react'
import { QUESTION_STATUS } from '../../domain/assessment'
import { StatCard } from '../ui'

export function QuestionStats({ counts = {} }) {
  return (
    <div className="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
      <StatCard icon={FileQuestion} label="Total" value={String(counts.total || 0)} />
      {Object.values(QUESTION_STATUS).map((status) => <StatCard key={status} icon={FileQuestion} label={status.replace('_', ' ')} value={String(counts[status === 'in_review' ? 'inReview' : status] || 0)} tone={status === 'approved' ? 'violet' : status === 'rejected' ? 'amber' : 'blue'} />)}
    </div>
  )
}
