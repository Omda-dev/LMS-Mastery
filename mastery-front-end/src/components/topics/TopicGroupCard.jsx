import { ArrowDown, ArrowUp, Pencil, Plus, RotateCcw, Trash2 } from 'lucide-react'
import { Pill } from '../ui'

const groupStatusMeta = (status) => {
  const value = String(status || 'active').toLowerCase()
  if (value === 'upcoming') return { label: 'Upcoming', tone: 'amber' }
  if (value === 'retired') return { label: 'Retired', tone: 'slate' }
  return { label: 'Active', tone: 'mint' }
}

const ActionButton = ({ label, onClick, children, danger = false, disabled = false }) => (
  <button type="button" title={label} aria-label={label} disabled={disabled} onClick={onClick} className={`grid h-8 w-8 place-items-center rounded-lg border border-slate-200 bg-white disabled:cursor-not-allowed disabled:opacity-35 ${danger ? 'text-rose-600 hover:bg-rose-50' : 'text-slate-500 hover:bg-slate-50 hover:text-ink-950'}`}>
    {children}
  </button>
)

const TopicRow = ({ topic, canManage, onEdit, onDelete, onToggleStatus, onMove, first, last }) => {
  const retired = topic.status === 'retired'
  return (
    <div className={`flex flex-col gap-3 px-4 py-3 sm:flex-row sm:items-center sm:justify-between ${retired ? 'bg-slate-50/80' : ''}`}>
      <div className="min-w-0">
        <div className="flex flex-wrap items-center gap-2">
          <p className={`text-sm font-bold ${retired ? 'text-slate-400' : 'text-ink-950'}`}>{topic.name}</p>
          <Pill tone={retired ? 'slate' : 'mint'}>{retired ? 'Retired' : 'Active'}</Pill>
          {!retired && Number(topic.approved_questions_count || 0) === 0 && <Pill tone="amber">Bank gap</Pill>}
        </div>
        <p className="mt-1 text-[11px] text-slate-500">
          {[topic.course_name, topic.session_name].filter(Boolean).join(' › ')}
          {[topic.course_name, topic.session_name].some(Boolean) ? ' · ' : ''}
          {topic.approved_questions_count || 0} approved · {topic.questions_count || 0} total questions · {topic.mastery_records_count || 0} mastery records · {topic.plan_items_count || 0} plan items
        </p>
      </div>
      {canManage && (
        <div className="flex shrink-0 gap-1.5">
          <ActionButton label="Move up" disabled={first} onClick={() => onMove(-1)}><ArrowUp size={14} /></ActionButton>
          <ActionButton label="Move down" disabled={last} onClick={() => onMove(1)}><ArrowDown size={14} /></ActionButton>
          <ActionButton label="Edit or move topic" onClick={onEdit}><Pencil size={14} /></ActionButton>
          <ActionButton label={retired ? 'Reactivate topic' : 'Retire topic'} onClick={onToggleStatus}><RotateCcw size={14} /></ActionButton>
          <ActionButton label="Delete topic" danger onClick={onDelete}><Trash2 size={14} /></ActionButton>
        </div>
      )}
    </div>
  )
}

export function TopicGroupCard({ group, index, total, canManage, academicGroupName = '', placementLabel = '', onAddTopic, onEdit, onDelete, onToggleStatus, onActivate, onMoveGroup, onMoveTopic }) {
  const status = String(group.status || 'active').toLowerCase()
  const upcoming = status === 'upcoming'
  const retired = status === 'retired'
  const topics = group.children || []
  const statusMeta = groupStatusMeta(status)

  return (
    <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white">
      <header className="flex flex-col gap-3 border-b border-slate-100 bg-slate-50/70 px-4 py-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <div className="flex flex-wrap items-center gap-2">
            <h3 className="font-bold text-ink-950">{group.name}</h3>
            <Pill tone={statusMeta.tone}>{statusMeta.label}</Pill>
          </div>
          <p className="mt-1 text-xs text-slate-500">
            {topics.length} topics
            {placementLabel ? ` · ${placementLabel}` : ''}
            {academicGroupName ? ` · Group: ${academicGroupName}` : ''}
            {!upcoming && !retired ? '' : upcoming ? ' · future curriculum' : ' · historical curriculum'}
          </p>
        </div>
        {canManage && (
          <div className="flex flex-wrap gap-1.5">
            {upcoming && <button type="button" onClick={onAddTopic} className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-ink-900 px-3 text-[11px] font-bold text-white">Add topic <Plus size={13} /></button>}
            {upcoming && <button type="button" onClick={onActivate} className="inline-flex h-8 items-center rounded-lg border border-mint-200 bg-mint-50 px-3 text-[11px] font-bold text-mint-800">Activate</button>}
            {!upcoming && (
              <span title="New topics can only be added to upcoming curriculum groups." className="sr-only">New topics can only be added to upcoming curriculum groups.</span>
            )}
            <ActionButton label="Move group up" disabled={index === 0} onClick={() => onMoveGroup(-1)}><ArrowUp size={14} /></ActionButton>
            <ActionButton label="Move group down" disabled={index === total - 1} onClick={() => onMoveGroup(1)}><ArrowDown size={14} /></ActionButton>
            <ActionButton label="Edit group" onClick={() => onEdit(group)}><Pencil size={14} /></ActionButton>
            {!upcoming && <ActionButton label={retired ? 'Reactivate group' : 'Retire group'} onClick={() => onToggleStatus(group)}><RotateCcw size={14} /></ActionButton>}
            <ActionButton label="Delete group" danger onClick={() => onDelete(group)}><Trash2 size={14} /></ActionButton>
          </div>
        )}
      </header>
      {!topics.length && <p className="px-4 py-5 text-sm text-slate-400">No topics in this group.</p>}
      {!!topics.length && <div className="divide-y divide-slate-100">{topics.map((topic, topicIndex) => <TopicRow key={topic.id} topic={topic} canManage={canManage} first={topicIndex === 0} last={topicIndex === topics.length - 1} onEdit={() => onEdit(topic)} onDelete={() => onDelete(topic)} onToggleStatus={() => onToggleStatus(topic)} onMove={(direction) => onMoveTopic(topicIndex, direction)} />)}</div>}
    </section>
  )
}
