import { Bell, Bot, LogOut, Menu, Search } from 'lucide-react'
import { useNotifications } from '../../context/NotificationsContext'
import { canUseAssistant } from '../../context/roleNavigation'
import { useUser } from '../../context/UserContext'
import { UserAvatar } from '../ui'

export function Topbar({ onMenu, onNavigate, search, onSearchChange, onLogout }) {
  const { profile, activeRole } = useUser()
  const { unreadCount } = useNotifications()

  return (
    <header className="sticky top-0 z-30 flex h-[72px] items-center justify-between border-b border-slate-200/80 bg-white/90 px-4 backdrop-blur-xl sm:px-6 lg:px-8">
      <div className="flex flex-1 items-center gap-3">
        <button onClick={onMenu} className="grid h-10 w-10 place-items-center rounded-xl border border-slate-200 text-slate-600 lg:hidden"><Menu size={20} /></button>
        <div className="relative hidden w-full max-w-md sm:block">
          <Search size={17} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400" />
          <input value={search} onChange={(event) => onSearchChange(event.target.value)} placeholder="Search courses, lessons, assignments..." className="h-10 w-full rounded-xl border border-slate-200 bg-slate-50/80 pl-10 pr-4 text-sm outline-none transition placeholder:text-slate-400 focus:border-mint-400 focus:bg-white focus:ring-4 focus:ring-teal-500/5" />
        </div>
      </div>
      <div className="flex items-center gap-2 sm:gap-3">
        {canUseAssistant(activeRole, profile) && (
          <button onClick={() => onNavigate('assistant')} className="hidden items-center gap-2 rounded-xl bg-teal-50 px-3.5 py-2.5 text-xs font-bold text-teal-700 transition hover:bg-teal-100 md:flex"><Bot size={16} />Ask Diploma AI</button>
        )}
        <button onClick={() => onNavigate('notifications')} aria-label="Open notifications" title="Notifications" className="relative grid h-10 w-10 place-items-center rounded-xl border border-slate-200 bg-white text-slate-600 transition hover:border-mint-400 hover:text-mint-500">
          <Bell size={18} />
          {unreadCount > 0 && <span className="absolute right-2 top-2 h-2 w-2 rounded-full border-2 border-white bg-rose-500" />}
        </button>
        <button onClick={() => onNavigate('profile')} className="flex items-center gap-2 rounded-xl p-1.5 transition hover:bg-slate-50">
          <UserAvatar profile={profile} />
          <div className="hidden text-left xl:block"><p className="text-xs font-bold text-ink-950">{profile.firstName || 'Account'}</p><p className="text-[9px] font-semibold uppercase tracking-wider text-slate-400">{profile.roleLabel}</p></div>
        </button>
        {onLogout && <button type="button" onClick={onLogout} className="flex items-center gap-2 rounded-xl border border-rose-100 bg-rose-50 px-3 py-2.5 text-xs font-bold text-rose-700 transition hover:border-rose-300 hover:bg-rose-100"><LogOut size={15} /><span className="hidden sm:inline">Log out</span></button>}
      </div>
    </header>
  )
}
