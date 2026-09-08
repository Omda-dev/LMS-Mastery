import { PAGE_REGISTRY } from './pageRegistry'

function screenState(screen, extra = {}) {
  return { mastery: true, screen, ...extra }
}

function queryFromParams(params) {
  if (!params || typeof params !== 'object') return ''
  const query = new URLSearchParams()
  Object.entries(params).forEach(([key, value]) => {
    if (value !== undefined && value !== null && value !== '') query.set(key, String(value))
  })
  const encoded = query.toString()
  return encoded ? `?${encoded}` : ''
}

function paramsFromSearch(search = window.location.search) {
  return Object.fromEntries(new URLSearchParams(search).entries())
}

export function pathForAuth(screen) {
  return screen === 'register' ? '/register' : '/login'
}

export function pathForPage(page, params = null) {
  const safePage = PAGE_REGISTRY[page] ? page : 'home'
  return `/${safePage}${queryFromParams(params)}`
}

export function urlForScreen(screen, extra = {}) {
  if (screen === 'app') return pathForPage(extra.page, extra.params)
  return pathForAuth(screen)
}

export function parseLocation() {
  const pathname = window.location.pathname.replace(/\/+$/, '') || '/'
  const params = paramsFromSearch()

  if (pathname === '/register') return { screen: 'register', page: null, params: {} }
  if (pathname === '/' || pathname === '/login') return { screen: 'login', page: null, params: {} }

  const page = decodeURIComponent(pathname.slice(1))
  if (PAGE_REGISTRY[page]) return { screen: 'app', page, params }

  return { screen: 'login', page: null, params: {} }
}

export function replaceScreen(screen, extra = {}) {
  window.history.replaceState(screenState(screen, extra), '', urlForScreen(screen, extra))
}

export function pushScreen(screen, extra = {}) {
  const nextUrl = urlForScreen(screen, extra)
  const current = window.history.state
  if (current?.screen === screen && window.location.pathname + window.location.search === nextUrl) {
    return
  }
  window.history.pushState(screenState(screen, extra), '', nextUrl)
}

export function replaceAppPage(page, params) {
  replaceScreen('app', { page, params: params || null })
}

export function pushAppPage(page, params) {
  const current = window.history.state
  const nextParams = params || null
  if (current?.screen === 'app' && current.page === page && JSON.stringify(current.params || null) === JSON.stringify(nextParams)) {
    return
  }
  pushScreen('app', { page, params: nextParams })
}
