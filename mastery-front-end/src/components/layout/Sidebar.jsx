import { ChevronLeft, ChevronRight, GraduationCap, LogOut, X } from 'lucide-react'
import { useUser } from '../../context/UserContext'
import { canUseAssistant, ROLE_MENUS } from '../../context/roleNavigation'
import { UserAvatar } from '../ui'
import { BrandLogo } from './BrandLogo'
import { NavItem } from './NavItem'
import { DEFAULT_MENU_ICON, ROLE_MENU_ICONS, STUDENT_NAVIGATION } from './navigation'

export function Sidebar({ active, onNavigate, collapsed, onToggle, mobileOpen, onMobileClose, onLogout }) {
  const { profile, activeRole } = useUser()
  const items = (activeRole === 'student' || !ROLE_MENUS[activeRole]
    ? STUDENT_NAVIGATION
    : ROLE_MENUS[activeRole].map((item) => ({ ...item, icon: ROLE_MENU_ICONS[item.id] || DEFAULT_MENU_ICON }))
  ).filter((item) => item.id !== 'assistant' || canUseAssistant(activeRole, profile))

  const navigate = (page) => {
    onNavigate(page)
    onMobileClose()
  }

  const showScope = activeRole === 'student' || activeRole === 'instructor'
  const diplomaLabel = profile.diploma || profile.track || 'Not assigned yet'
  const groupLabel = profile.group || profile.cohort || 'No group assigned'
  const scopeTitle = `${diplomaLabel} · ${groupLabel}`

  return (
    <>
      {mobileOpen && <button aria-label="Close navigation overlay" onClick={onMobileClose} className="fixed inset-0 z-40 bg-slate-950/50 backdrop-blur-sm lg:hidden" />}
      <aside className={`fixed inset-y-0 left-0 z-50 flex flex-col overflow-hidden bg-black text-white transition-[width,transform] duration-500 ease-in-out ${mobileOpen ? 'translate-x-0' : '-translate-x-full'} ${collapsed ? 'lg:w-[84px]' : 'w-[278px] lg:w-[260px]'} lg:translate-x-0`}>
        <div className="soft-grid absolute inset-0 opacity-50" />
        <div className="relative flex h-full flex-col">
          <div className="border-b border-white/10">
            <div className="flex items-center justify-between">
              <BrandLogo collapsed={collapsed} />
              <button onClick={onMobileClose} className="mr-4 grid h-9 w-9 place-items-center rounded-lg text-slate-400 hover:bg-white/10 hover:text-white lg:hidden"><X size={20} /></button>
            </div>
            {showScope && !collapsed && (
              activeRole === 'instructor' ? (
                <button type="button" onClick={() => navigate('instructor-scope')} className="animate-in mx-4 mb-4 w-[calc(100%-2rem)] rounded-xl border border-mint-400/35 bg-gradient-to-br from-mint-500/20 to-teal-700/10 px-3.5 py-3 text-left shadow-[inset_0_1px_0_rgba(255,255,255,0.08)] transition hover:border-mint-300/70 [animation-delay:200ms]">
                  <div className="flex items-center gap-2">
                    <span className="grid h-7 w-7 shrink-0 place-items-center rounded-lg bg-mint-400/20 text-mint-300"><GraduationCap size={15} /></span>
                    <p className="text-[10px] font-bold uppercase tracking-[0.18em] text-mint-300">Active scope</p>
                  </div>
                  <p className="mt-2.5 text-[10px] font-semibold uppercase tracking-wide text-slate-400">Diploma</p>
                  <p className="mt-0.5 text-sm font-bold leading-snug text-white">{diplomaLabel}</p>
                  <p className="mt-2 text-[10px] font-semibold uppercase tracking-wide text-slate-400">Group</p>
                  <p className="mt-0.5 text-[12px] font-semibold text-slate-100">{groupLabel}</p>
                </button>
              ) : (
                <div className="animate-in mx-4 mb-4 rounded-xl border border-mint-400/35 bg-gradient-to-br from-mint-500/20 to-teal-700/10 px-3.5 py-3 shadow-[inset_0_1px_0_rgba(255,255,255,0.08)] [animation-delay:200ms]">
                  <div className="flex items-center gap-2">
                    <span className="grid h-7 w-7 shrink-0 place-items-center rounded-lg bg-mint-400/20 text-mint-300"><GraduationCap size={15} /></span>
                    <p className="text-[10px] font-bold uppercase tracking-[0.18em] text-mint-300">Active scope</p>
                  </div>
                  <p className="mt-2.5 text-[10px] font-semibold uppercase tracking-wide text-slate-400">Diploma</p>
                  <p className="mt-0.5 text-sm font-bold leading-snug text-white">{diplomaLabel}</p>
                  <p className="mt-2 text-[10px] font-semibold uppercase tracking-wide text-slate-400">Group</p>
                  <p className="mt-0.5 text-[12px] font-semibold text-slate-100">{groupLabel}</p>
                </div>
              )
            )}
            {showScope && collapsed && (
              activeRole === 'instructor' ? (
                <button type="button" onClick={() => navigate('instructor-scope')} className="flex w-full justify-center pb-3" title={`Your Scope · ${scopeTitle}`}>
                  <span className="grid h-9 w-9 place-items-center rounded-lg border border-mint-400/40 bg-mint-500/20 text-mint-300">
                    <GraduationCap size={16} />
                  </span>
                </button>
              ) : (
                <div className="flex justify-center pb-3" title={scopeTitle}>
                  <span className="grid h-9 w-9 place-items-center rounded-lg border border-mint-400/40 bg-mint-500/20 text-mint-300">
                    <GraduationCap size={16} />
                  </span>
                </div>
              )
            )}
          </div>

          <nav className="flex-1 overflow-y-auto px-3 py-5">
            <p className={`mb-3 overflow-hidden whitespace-nowrap px-3 text-[10px] font-bold uppercase tracking-[0.2em] text-slate-500 transition-[max-height,opacity] ease-in-out ${collapsed ? 'mb-0 max-h-0 opacity-0 duration-150' : 'max-h-6 opacity-100 delay-200 duration-300'}`}>{activeRole === 'student' ? 'Learning space' : 'Workspace'}</p>
            <div className="space-y-1">
              {items.map((item) => <NavItem key={item.id} item={item} active={active === item.id} collapsed={collapsed} onClick={() => navigate(item.id)} />)}
            </div>
          </nav>

          <div className={`border-t border-white/5 p-3 ${collapsed ? 'flex flex-col items-center gap-2' : 'space-y-2'}`}>
            <button onClick={() => navigate('profile')} className={`flex items-center overflow-hidden rounded-xl transition hover:bg-white/5 ${collapsed ? 'justify-center p-2' : 'w-full gap-3 p-2'}`}>
              <UserAvatar profile={profile} className="h-9 w-9" rounded="rounded-xl" textClass="text-xs" />
              <span className={`flex min-w-0 flex-1 items-center gap-3 overflow-hidden transition-[max-width,opacity] ease-in-out ${collapsed ? 'max-w-0 opacity-0 duration-150' : 'max-w-[180px] opacity-100 delay-200 duration-300'}`}>
                <span className="min-w-0 flex-1 text-left"><span className="block truncate text-xs font-bold text-white">{profile.name || profile.email}</span><span className="mt-0.5 block truncate text-[10px] text-slate-500">{profile.roleLabel || profile.track || profile.email}</span></span>
                <ChevronRight size={15} className="shrink-0 text-slate-600" />
              </span>
            </button>
            {onLogout && (
              <button type="button" onClick={onLogout} title="Log out" className={`flex items-center overflow-hidden rounded-xl border border-white/10 bg-white/5 text-slate-200 transition hover:border-rose-400/50 hover:bg-rose-500/15 hover:text-white ${collapsed ? 'justify-center p-2' : 'w-full gap-3 px-3 py-2.5 text-xs font-bold'}`}>
                <LogOut size={16} className="shrink-0" />
                <span className={`overflow-hidden whitespace-nowrap transition-[max-width,opacity] ease-in-out ${collapsed ? 'max-w-0 opacity-0 duration-150' : 'max-w-[120px] opacity-100 delay-200 duration-300'}`}>Log out</span>
              </button>
            )}
          </div>
        </div>
        <button aria-label={collapsed ? 'Expand sidebar' : 'Collapse sidebar'} onClick={onToggle} className="absolute -right-3 top-36 hidden h-7 w-7 place-items-center rounded-full border border-slate-200 bg-white text-slate-500 shadow-md transition hover:text-mint-500 lg:grid">
          {collapsed ? <ChevronRight size={14} /> : <ChevronLeft size={14} />}
        </button>
      </aside>
    </>
  )
}
