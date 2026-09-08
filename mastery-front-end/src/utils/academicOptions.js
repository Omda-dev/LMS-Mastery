export const sessionOptions = (structures = []) => structures.flatMap((diploma) => (
  (diploma.session_nodes || []).map((session) => ({
    id: session.id,
    title: session.title || session.name,
    diplomaId: diploma.id,
    diplomaTitle: diploma.title || diploma.name,
  }))
))

export const groupOptions = (structures = [], extra = []) => {
  const nested = structures.flatMap((diploma) => (
    (diploma.groups || diploma.group_list || []).map((group) => ({
      id: group.id,
      name: group.name || group.title,
      diploma_node_id: group.diploma_node_id || group.diploma_id || diploma.id,
    }))
  ))
  const merged = [...nested, ...extra.map((group) => ({
    id: group.id,
    name: group.name || group.title,
    diploma_node_id: group.diploma_node_id || group.diploma_id || group.diploma?.id,
  }))]
  const seen = new Set()
  return merged.filter((group) => {
    const id = group.id ? String(group.id) : ''
    if (!id || seen.has(id)) return false
    seen.add(id)
    return true
  })
}
