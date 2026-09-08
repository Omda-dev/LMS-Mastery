export function NavItem({ item, active, collapsed, onClick }) {
  const Icon = item.icon

  // Text is always mounted; on expand it is revealed after the rail has started
  // widening (delay), on collapse it disappears at once so it never lags behind.
  const revealClass = collapsed
    ? 'max-w-0 opacity-0 duration-150'
    : 'max-w-[180px] opacity-100 delay-200 duration-300'

  return (
    <button
      title={collapsed ? item.label : undefined}
      onClick={onClick}
      className={`sidebar-nav-item group relative flex h-11 w-full items-center overflow-hidden rounded-xl text-sm text-white transition-[padding] duration-500 ease-in-out ${collapsed ? 'justify-center px-2' : 'gap-3 px-3'} ${active ? 'border-l-4 border-amber-400 bg-white/10 font-bold' : 'font-medium hover:bg-white hover:font-bold hover:text-black'}`}
    >
      <Icon size={18} strokeWidth={active ? 2.4 : 1.9} className="shrink-0" />
      <span className={`overflow-hidden whitespace-nowrap transition-[max-width,opacity] ease-in-out ${revealClass}`}>{item.label}</span>
      {item.badge && <span className={`ml-auto shrink-0 rounded-md bg-white/10 px-1.5 py-0.5 text-[9px] font-black text-white transition-[max-width,opacity] ease-in-out group-hover:bg-black/10 group-hover:text-black ${revealClass}`}>{item.badge}</span>}
      {item.count && <span className={`${collapsed ? 'absolute right-1 top-1' : 'ml-auto'} grid h-5 min-w-5 place-items-center rounded-full bg-rose-500 px-1 text-[9px] font-black text-white`}>{item.count}</span>}
    </button>
  )
}
