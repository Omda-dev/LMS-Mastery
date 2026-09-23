const topicGroupsFrom = (topicGroups, topics) => {
  if (Array.isArray(topicGroups) && topicGroups.length) return topicGroups
  const rows = Array.isArray(topics) ? topics : []
  if (!rows.length) return []
  const grouped = new Map()
  rows.forEach((topic) => {
    const key = String(topic.group_topic_id || topic.group_topic || 'topics')
    if (!grouped.has(key)) {
      grouped.set(key, {
        id: topic.group_topic_id || key,
        name: topic.group_topic || 'Topics',
        topics: [],
      })
    }
    grouped.get(key).topics.push({ id: topic.id, name: topic.name })
  })
  return [...grouped.values()]
}

export function SessionTopicTree({ topicGroups, topics, className = '' }) {
  const groups = topicGroupsFrom(topicGroups, topics)
  if (!groups.length) return null

  return (
    <div className={`space-y-2 ${className}`}>
      {groups.map((group) => (
        <div key={group.id || group.name} className="rounded-lg border border-violet-100 bg-violet-50/70 px-3 py-2">
          <p className="text-[10px] font-bold uppercase tracking-wider text-violet-500">Group topic</p>
          <p className="text-xs font-bold text-violet-900">{group.name}</p>
          {Array.isArray(group.topics) && group.topics.length > 0 && (
            <ul className="mt-1.5 space-y-0.5">
              {group.topics.map((topic) => (
                <li key={topic.id || topic.name} className="text-[11px] font-semibold text-violet-800">
                  {topic.name}
                </li>
              ))}
            </ul>
          )}
        </div>
      ))}
    </div>
  )
}
