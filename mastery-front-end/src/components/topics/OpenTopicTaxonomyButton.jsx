export const openTopicTaxonomy = (onNavigate, diplomaId) => {
  if (!onNavigate) return
  onNavigate('topic-taxonomy', diplomaId ? { diploma_node_id: diplomaId } : {})
}

export function OpenTopicTaxonomyButton({ onNavigate, diplomaId, className }) {
  if (!onNavigate) return null
  return (
    <button
      type="button"
      onClick={() => openTopicTaxonomy(onNavigate, diplomaId)}
      className={className || 'inline-flex items-center rounded-xl border border-slate-200 px-3 py-2 text-[11px] font-bold text-slate-600 hover:border-slate-300'}
    >
      Open Topic Taxonomy
    </button>
  )
}
