import { LogOut } from 'lucide-react'
import { Suspense, useEffect, useState } from 'react'
import { getPageComponent } from '../../app/pageRegistry'
import { NotificationsProvider } from '../../context/NotificationsContext'
import { UserProvider } from '../../context/UserContext'
import { homePageForRole, isPageAllowed } from '../../context/roleNavigation'
import { resolveRole } from '../../context/roles'
import { Modal } from '../ui'
import { MobileSearch } from './MobileSearch'
import { RolePageSync } from './RolePageSync'
import { Sidebar } from './Sidebar'
import { Topbar } from './Topbar'

export function PortalLayout({ user, activePage, pageParams, onNavigate, onLogout }) {
  const [collapsed, setCollapsed] = useState(false)
  const [mobileOpen, setMobileOpen] = useState(false)
  const [search, setSearch] = useState('')
  const [logoutOpen, setLogoutOpen] = useState(false)
  const [loggingOut, setLoggingOut] = useState(false)

  const userRole = resolveRole(user)
  const isAllowed = isPageAllowed(userRole, activePage, user)
  const safePage = isAllowed ? activePage : homePageForRole(userRole)
  const ActivePage = getPageComponent(safePage)

  const requestLogout = () => setLogoutOpen(true)

  const confirmLogout = () => {
    setLoggingOut(true)
    onLogout()
  }

  useEffect(() => {
    if (activePage !== safePage) {
      onNavigate(safePage)
    }
  }, [activePage, safePage, onNavigate])

  useEffect(() => {
    const roleTitles = {
      instructor: 'Instructor Portal',
      content_reviewer: 'Reviewer Portal',
      academic_administrator: 'Academic Portal',
      system_administrator: 'System Admin',
      student: 'Student Portal',
    }
    const roleText = roleTitles[userRole] || 'Portal'
    document.title = `AMIT Mastery | ${roleText}`
  }, [userRole])

  useEffect(() => {
    window.scrollTo({ top: 0, behavior: 'smooth' })
    setSearch('')
  }, [activePage])

  return (
    <UserProvider user={user}>
      <NotificationsProvider>
      <RolePageSync activePage={safePage} onNavigate={onNavigate} />
      <div className="min-h-screen">
        <Sidebar active={safePage} onNavigate={onNavigate} collapsed={collapsed} onToggle={() => setCollapsed((value) => !value)} mobileOpen={mobileOpen} onMobileClose={() => setMobileOpen(false)} onLogout={requestLogout} />
        <div className={`min-h-screen transition-[margin] duration-500 ease-in-out ${collapsed ? 'lg:ml-[84px]' : 'lg:ml-[260px]'}`}>
          <Topbar onMenu={() => setMobileOpen(true)} onNavigate={onNavigate} search={search} onSearchChange={setSearch} onLogout={requestLogout} />
          <main className="mx-auto max-w-[1600px] px-4 py-6 sm:px-6 lg:px-8 lg:py-8">
            <MobileSearch value={search} onChange={setSearch} />
            {search && <div className="mb-5 flex items-center justify-between rounded-xl border border-teal-100 bg-teal-50 px-4 py-3 text-xs text-teal-800"><span>Searching the portal for <strong>“{search}”</strong></span><button onClick={() => setSearch('')} className="font-bold">Clear</button></div>}
            <Suspense fallback={<div className="min-h-[420px] animate-pulse rounded-2xl border border-slate-200 bg-white/70" aria-label="Loading page" />}>
              <ActivePage onNavigate={onNavigate} pageParams={pageParams} />
            </Suspense>
          </main>
        </div>
      </div>
      {logoutOpen && (
        <Modal title="Log out of Mastery?" onClose={() => (loggingOut ? null : setLogoutOpen(false))}>
          <div className="space-y-5">
            <div className="flex items-start gap-3">
              <div className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-rose-50 text-rose-600"><LogOut size={18} /></div>
              <p className="text-sm text-slate-600">You’ll be returned to the sign-in screen and any unsaved work in progress will be lost.</p>
            </div>
            <div className="flex justify-end gap-2">
              <button type="button" disabled={loggingOut} onClick={() => setLogoutOpen(false)} className="rounded-xl border border-slate-200 px-4 py-2.5 text-xs font-bold text-slate-600 disabled:opacity-50">Stay signed in</button>
              <button type="button" disabled={loggingOut} onClick={confirmLogout} className="inline-flex items-center gap-2 rounded-xl bg-rose-600 px-4 py-2.5 text-xs font-bold text-white hover:bg-rose-700 disabled:opacity-50"><LogOut size={14} />{loggingOut ? 'Logging out…' : 'Log out'}</button>
            </div>
          </div>
        </Modal>
      )}
      </NotificationsProvider>
    </UserProvider>
  )
}
