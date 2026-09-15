import { startTransition, useCallback, useEffect, useRef, useState } from 'react'
import { clearSessionActive, getCurrentUser, logoutRequest } from './api/auth'
import Login from './auth/login/Login'
import Register from './auth/register/Register'
import { parseLocation, pushAppPage, pushScreen, replaceAppPage, replaceScreen } from './app/browserHistory'
import { readPageParams, writePageParams } from './app/pageParams'
import { PortalLayout } from './components/layout'
import { ExamLockContext } from './context/ExamLockContext'
import { homePageForRole, isPageAllowed } from './context/roleNavigation'
import { resolveRole } from './context/roles'

function resetAuthView(setters) {
  setters.setAuthView('login')
}

/** Full-screen skeleton shown while we silently restore a saved session */
function SessionRestoring() {
  return (
    <div
      style={{
        position: 'fixed',
        inset: 0,
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'center',
        background: '#f8fafc',
        zIndex: 9999,
      }}
    >
      <div style={{ textAlign: 'center' }}>
        <div
          style={{
            width: 40,
            height: 40,
            borderRadius: '50%',
            border: '3px solid #e2e8f0',
            borderTopColor: '#0f172a',
            animation: 'spin 0.7s linear infinite',
            margin: '0 auto 12px',
          }}
        />
        <style>{`@keyframes spin { to { transform: rotate(360deg) } }`}</style>
        <p style={{ fontSize: 13, color: '#64748b', fontFamily: 'system-ui, sans-serif' }}>
          Loading your workspace…
        </p>
      </div>
    </div>
  )
}

export default function App() {
  const [user, setUser] = useState(null)
  const [authView, setAuthView] = useState(() => parseLocation().screen === 'register' ? 'register' : 'login')
  const [activePage, setActivePage] = useState(() => parseLocation().page || 'home')
  const [pageParams, setPageParams] = useState(() => window.history.state?.params || readPageParams())
  const [loginNotice, setLoginNotice] = useState('')
  const [loginEmail, setLoginEmail] = useState('')
  // True while checking the session cookie on initial app load
  const [restoringSession, setRestoringSession] = useState(true)

  // Anti-cheat lock mode V1 (audit sections 18/19). A ref, not state — App's
  // own navigation handlers (handleNavigate/onPopState/handleLogout) must
  // read the CURRENT lock synchronously, with no re-render involved and no
  // stale closure from useCallback's empty deps arrays below.
  const examLockRef = useRef({ active: false, onNavigationAttempt: null })
  const setExamLock = useCallback((active, onNavigationAttempt = null) => {
    examLockRef.current = {
      active: Boolean(active),
      onNavigationAttempt: active ? (onNavigationAttempt || null) : null,
    }
  }, [])
  // Modal-stacking bug fix: a read-only query surface over the SAME ref, so
  // PortalLayout's logout trigger can intercept itself before opening its
  // own confirmation modal, instead of opening it and only being stopped
  // afterward inside handleLogout below (see ExamLockContext.jsx).
  const isExamLocked = useCallback(() => examLockRef.current.active, [])
  const reportExamNavigationAttempt = useCallback(() => {
    examLockRef.current.onNavigationAttempt?.()
  }, [])

  // On mount: check if an active session cookie exists by calling /api/auth/me
  useEffect(() => {
    getCurrentUser().then((currentUser) => {
      if (currentUser) {
        const location = parseLocation()
        const state = window.history.state || {}
        const role = resolveRole(currentUser)
        let page = state.page || location.page || homePageForRole(role)
        if (!isPageAllowed(role, page, currentUser)) {
          page = homePageForRole(role)
        }
        const params = state.params || location.params || {}
        setActivePage(page)
        setPageParams(params)
        setUser(currentUser)
        writePageParams(params)
        if (location.screen !== 'app' || location.page !== page) {
          replaceAppPage(page, params)
        }
      } else {
        const location = parseLocation()
        setAuthView(location.screen === 'register' ? 'register' : 'login')
        replaceScreen(location.screen === 'register' ? 'register' : 'login')
      }
    }).finally(() => {
      setRestoringSession(false)
    })
  }, []) // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => {
    const onUnauthorized = () => {
      clearSessionActive()
      setUser(null)
      setAuthView('login')
      setLoginNotice('Your session expired. Please sign in again.')
      setActivePage(homePageForRole('student'))
      setPageParams({})
      writePageParams(null)
      replaceScreen('login')
    }

    window.addEventListener('mastery:unauthorized', onUnauthorized)
    return () => window.removeEventListener('mastery:unauthorized', onUnauthorized)
  }, [])

  useEffect(() => {
    const onPopState = () => {
      // Anti-cheat lock mode V1: while a locked attempt is active, Back/
      // Forward must never leave the exam page. Re-push the exam location
      // to consume this back action — pushState never itself fires
      // popstate, so this cannot create an infinite loop; each press just
      // grows the stack by one harmless entry instead of leaving.
      if (examLockRef.current.active) {
        examLockRef.current.onNavigationAttempt?.()
        pushAppPage(activePage, pageParams)
        return
      }

      const location = parseLocation()
      const state = window.history.state || {}
      const screen = state.screen || location.screen
      const hasSession = Boolean(user)

      if (screen === 'app' || (hasSession && screen !== 'register' && screen !== 'login')) {
        if (!hasSession) {
          clearSessionActive()
          setUser(null)
          resetAuthView({ setAuthView })
          replaceScreen('login')
          return
        }
        const page = state.page || location.page || homePageForRole(resolveRole(user))
        const params = state.params || location.params || {}
        startTransition(() => {
          setActivePage(page)
          setPageParams(params)
        })
        writePageParams(params)
        if (user) return
        getCurrentUser().then((currentUser) => {
          if (currentUser) {
            setUser(currentUser)
            return
          }
          clearSessionActive()
          setUser(null)
          resetAuthView({ setAuthView })
          replaceScreen('login')
        })
        return
      }

      if (hasSession) {
        replaceAppPage(activePage, pageParams)
        return
      }

      setUser(null)
      setAuthView(screen === 'register' ? 'register' : 'login')
    }

    window.addEventListener('popstate', onPopState)
    return () => window.removeEventListener('popstate', onPopState)
  }, [activePage, pageParams, user])

  const openLogin = (notice = '', email = '') => {
    clearSessionActive()
    setUser(null)
    setAuthView('login')
    setLoginNotice(notice)
    setLoginEmail(email)
    setActivePage(homePageForRole('student'))
    setPageParams({})
    writePageParams(null)
    replaceScreen('login')
  }

  const openRegister = () => {
    setLoginNotice('')
    setAuthView('register')
    pushScreen('register')
  }

  const handleLoginSuccess = (currentUser) => {
    if (!currentUser) {
      openLogin('Sign in failed. Use a registered account.')
      return
    }
    const role = resolveRole(currentUser)
    const page = homePageForRole(role)
    setLoginNotice('')
    writePageParams(null)
    pushAppPage(page, null)
    setActivePage(page)
    setPageParams({})
    setUser(currentUser)
  }

  const handleRegistered = (email) => {
    openLogin('Account created. Sign in to open the portal.', email)
  }

  const handleLogout = () => {
    // Anti-cheat lock mode V1: logout must not end an active locked
    // attempt any more than any other in-app navigation can (audit
    // section 20). The auth interceptor itself is untouched — this only
    // gates the button-driven logout flow App.jsx owns. Kept as
    // defense-in-depth even though PortalLayout's requestLogout() now
    // intercepts first (see the modal-stacking fix) and normally never
    // lets this run while locked at all — this guard only still matters if
    // something else ever calls onLogout directly.
    if (examLockRef.current.active) {
      examLockRef.current.onNavigationAttempt?.()
      return
    }
    void logoutRequest()
    openLogin()
    setLoginEmail('')
  }

  const handleNavigate = useCallback((page, params) => {
    // Anti-cheat lock mode V1: the single chokepoint every Sidebar/Topbar/
    // page-level onNavigate call already funnels through — block here
    // rather than patching each caller individually.
    if (examLockRef.current.active) {
      examLockRef.current.onNavigationAttempt?.()
      return
    }
    const nextParams = writePageParams(params || {})
    startTransition(() => {
      setActivePage(page)
      setPageParams(nextParams)
    })
    pushAppPage(page, nextParams)
  }, [])

  // Show a minimal branded loading screen while silently re-authenticating on refresh
  if (restoringSession) {
    return <SessionRestoring />
  }

  if (!user) {
    return authView === 'register'
      ? <Register onRegistered={handleRegistered} onGoToLogin={() => openLogin()} />
      : (
        <Login
          key={loginEmail || 'login'}
          defaultEmail={loginEmail}
          notice={loginNotice}
          onSuccess={handleLoginSuccess}
          onGoToRegister={openRegister}
        />
      )
  }

  return (
    <ExamLockContext.Provider value={{ setExamLock, isExamLocked, reportExamNavigationAttempt }}>
      <PortalLayout user={user} activePage={activePage} pageParams={pageParams} onNavigate={handleNavigate} onLogout={handleLogout} />
    </ExamLockContext.Provider>
  )
}