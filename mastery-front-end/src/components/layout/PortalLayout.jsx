import { LogOut } from 'lucide-react'
import { Suspense, useEffect, useState } from 'react'
import { getPageComponent } from '../../app/pageRegistry'
import { useExamLock } from '../../context/ExamLockContext'
import { NotificationsProvider } from '../../context/NotificationsContext'
import { UserProvider } from '../../context/UserContext'
import { homePageForRole, isPageAllowed } from '../../context/roleNavigation'
import { resolveRole } from '../../context/roles'
import { resolveLogoutIntent } from '../../domain/examLock'
import { Modal } from '../ui'
import { RolePageSync } from './RolePageSync'
import { Sidebar } from './Sidebar'
import { Topbar } from './Topbar'

export function PortalLayout({ user, activePage, pageParams, onNavigate, onLogout }) {
  const [collapsed, setCollapsed] = useState(false)
  const [mobileOpen, setMobileOpen] = useState(false)
  const [logoutOpen, setLogoutOpen] = useState(false)
  const [loggingOut, setLoggingOut] = useState(false)

  const userRole = resolveRole(user)
  const isAllowed = isPageAllowed(userRole, activePage, user)
  const safePage = isAllowed ? activePage : homePageForRole(userRole)
  const ActivePage = getPageComponent(safePage)

  // Modal-stacking bug fix: PortalLayout is a direct ExamLockContext
  // consumer here (not going through App.jsx's own handleLogout) so it can
  // intercept BEFORE ever opening the generic logout confirmation modal —
  // the actual root cause of the bug was that the modal opened first and
  // was only disabled afterward. isExamLocked()/reportExamNavigationAttempt()
  // read/act on the exact same ref-backed state App.jsx's own navigation
  // guards already use; nothing is duplicated here.
  const { isExamLocked, reportExamNavigationAttempt } = useExamLock()

  const requestLogout = () => {
    const intent = resolveLogoutIntent(isExamLocked())
    if (intent.reportNavigationAttempt) {
      reportExamNavigationAttempt()
      return
    }
    setLogoutOpen(true)
  }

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

  const isChatPage = safePage === 'assistant'

  useEffect(() => {
    if (isChatPage) return
    window.scrollTo({ top: 0, behavior: 'smooth' })
  }, [activePage, isChatPage])

  return (
    <UserProvider user={user}>
      <NotificationsProvider>
      <RolePageSync activePage={safePage} onNavigate={onNavigate} />
      <div className={isChatPage ? 'h-screen overflow-hidden' : 'min-h-screen'}>
        <Sidebar active={safePage} onNavigate={onNavigate} collapsed={collapsed} onToggle={() => setCollapsed((value) => !value)} mobileOpen={mobileOpen} onMobileClose={() => setMobileOpen(false)} onLogout={requestLogout} />
        <div className={`${isChatPage ? 'flex h-full flex-col' : 'min-h-screen'} transition-[margin] duration-500 ease-in-out ${collapsed ? 'lg:ml-[84px]' : 'lg:ml-[260px]'}`}>
          <Topbar onMenu={() => setMobileOpen(true)} onNavigate={onNavigate} onLogout={requestLogout} />
          <main className={isChatPage ? 'flex min-h-0 flex-1 flex-col overflow-hidden' : 'mx-auto max-w-[1600px] px-4 py-6 sm:px-6 lg:px-8 lg:py-8'}>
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
