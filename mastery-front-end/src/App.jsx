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
  const [restoringSession, setRestoringSession] = useState(true)


  const examLockRef = useRef({ active: false, onNavigationAttempt: null })
  const setExamLock = useCallback((active, onNavigationAttempt = null) => {
    examLockRef.current = {
      active: Boolean(active),
      onNavigationAttempt: active ? (onNavigationAttempt || null) : null,
    }
  }, [])

  const isExamLocked = useCallback(() => examLockRef.current.active, [])
  const reportExamNavigationAttempt = useCallback(() => {
    examLockRef.current.onNavigationAttempt?.()
  }, [])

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
  }, [])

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
    if (examLockRef.current.active) {
      examLockRef.current.onNavigationAttempt?.()
      return
    }
    void logoutRequest()
    openLogin()
    setLoginEmail('')
  }

  const handleNavigate = useCallback((page, params) => {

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