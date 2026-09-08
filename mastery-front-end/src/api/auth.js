import api, { BACKEND_ROOT_URL } from './axios'
import { apiRequest } from './http'
import { unwrapData, unwrapRecord } from './unwrap'

function isUserLike(value) {
  return Boolean(
    value
    && typeof value === 'object'
    && !Array.isArray(value)
    && (value.id || value.email || value.name),
  )
}

function asUserRecord(value, depth = 0) {
  if (!value || typeof value !== 'object' || Array.isArray(value) || depth > 4) return null
  if (isUserLike(value) && !isUserLike(value.data)) return value
  return asUserRecord(value.user, depth + 1) || asUserRecord(value.data, depth + 1)
}

function asRoleList(...sources) {
  const names = []
  const visit = (item) => {
    if (!item) return
    if (Array.isArray(item)) {
      item.forEach(visit)
      return
    }
    if (typeof item === 'object') {
      if (Array.isArray(item.data)) visit(item.data)
      else visit(item.name || item.role || item.title)
      return
    }
    if (typeof item === 'string' && item.trim()) names.push(item.trim())
  }
  sources.forEach(visit)
  return names
}

function unwrapUser(payload) {
  if (!payload || typeof payload !== 'object') return null

  const nested = unwrapData(payload)
  const candidate = asUserRecord(nested?.user)
    || asUserRecord(payload.user)
    || asUserRecord(nested)
    || asUserRecord(payload)
  if (!candidate) return null

  const roles = asRoleList(
    payload.roles,
    nested?.roles,
    candidate.roles,
    payload.role,
    nested?.role,
    candidate.role,
  )

  return {
    ...candidate,
    role: payload.role || nested?.role || candidate.role || roles[0] || '',
    roles,
  }
}

function mfaChallenge(payload) {
  const body = payload?.mfa_required ? payload : unwrapData(payload)
  if (!body?.mfa_required) return null
  return {
    mfaRequired: true,
    challengeId: body.challenge_id,
    setupRequired: body.setup_required,
    secret: body.secret,
    otpAuthUrl: body.otpauth_url,
    demoMode: body.demo_mode,
    demoCode: body.demo_code,
  }
}

/** Extract permissions array from any backend payload shape */
function pickPermissions(payload) {
  if (Array.isArray(payload?.permissions)) return payload.permissions
  if (Array.isArray(payload?.data?.permissions)) return payload.data.permissions
  return null
}

/** Fetch Sanctum CSRF cookie before authentication */
export async function getCsrfCookie() {
  try {
    await api.get(`${BACKEND_ROOT_URL}/sanctum/csrf-cookie`, {
      skipAuthRedirect: true,
    })
  } catch {
    // Fallback through proxy
    await api.get('/sanctum/csrf-cookie', {
      baseURL: '',
      skipAuthRedirect: true,
    }).catch(() => {})
  }
}

async function finalizeLogin(payload) {
  const challenge = mfaChallenge(payload)
  if (challenge) return challenge

  const user = unwrapUser(payload)
  if (!user) {
    throw new Error('Sign in failed. Check your email and password.')
  }
  const perms = pickPermissions(payload)
  user.permissions = perms !== null ? perms : await getPermissions().catch(() => [])
  return user
}

function unwrapPermissions(payload) {
  const data = unwrapData(payload)
  if (Array.isArray(data)) return data
  if (Array.isArray(data?.permissions)) return data.permissions
  if (Array.isArray(data?.items)) return data.items
  if (Array.isArray(payload?.permissions)) return payload.permissions
  return data && typeof data === 'object' ? data : []
}

export async function loginRequest({ email, password }) {
  try {
    await getCsrfCookie()

    const payload = await apiRequest('/api/auth/login', {
      method: 'POST',
      body: { email, password },
      skipAuthRedirect: true,
    })
    const challenge = mfaChallenge(payload)
    if (challenge) return challenge

    const user = unwrapUser(payload)
    if (!user) {
      throw new Error('Sign in failed. Check your email and password.')
    }

    const perms = pickPermissions(payload)
    user.permissions = perms !== null ? perms : await getPermissions().catch(() => [])

    markSessionActive()
    return user
  } catch (error) {
    if (error.status === 202 && error.payload) return finalizeLogin(error.payload)
    throw error
  }
}

export async function verifyMfaRequest({ challengeId, code }) {
  await getCsrfCookie()
  const payload = await apiRequest('/api/auth/mfa/verify', {
    method: 'POST',
    body: { challenge_id: challengeId, code },
    skipAuthRedirect: true,
  })
  const user = await finalizeLogin(payload)
  if (user?.mfaRequired) {
    throw new Error('MFA verification failed.')
  }
  markSessionActive()
  return user
}

export async function registerRequest({ name, email, password, passwordConfirmation, countryCode, phoneNumber }) {
  await getCsrfCookie()
  const body = {
    name,
    email,
    password,
    password_confirmation: passwordConfirmation,
    country_code: countryCode,
    phone_number: phoneNumber,
  }

  await apiRequest('/api/auth/register', {
    method: 'POST',
    body,
    skipAuthRedirect: true,
  })
}

function unwrapProfile(payload) {
  const data = unwrapData(payload)
  const source = data?.user || data?.profile || data
  if (source && typeof source === 'object' && !Array.isArray(source) && source.data && (source.data.id || source.data.email) && !source.id) {
    return source.data
  }
  return source && typeof source === 'object' && !Array.isArray(source) ? source : data
}

export async function updateProfileRequest(body) {
  return unwrapProfile(await apiRequest('/api/auth/profile', { method: 'PATCH', body }))
}

export async function getAccountProfile() {
  return unwrapProfile(await apiRequest('/api/auth/profile'))
}

function asUserList(payload) {
  if (Array.isArray(payload)) return payload
  const data = unwrapData(payload)
  if (Array.isArray(data)) return data
  if (Array.isArray(data?.items)) return data.items
  if (Array.isArray(payload?.data)) return payload.data
  return []
}

export async function listAdminUsers(searchOrOptions = '') {
  const params = new URLSearchParams({ per_page: '100' })
  const term = typeof searchOrOptions === 'string'
    ? searchOrOptions.trim()
    : String(searchOrOptions?.search || '').trim()
  if (term) params.set('search', term)
  try {
    return asUserList(await apiRequest(`/api/admin/users?${params}`))
  } catch (error) {
    if (error.status !== 404) throw error
    return asUserList(await apiRequest(`/api/academic/users?${params}`))
  }
}

export async function updateAdminUserRole(userId, role) {
  const apiRoles = {
    student: 'students',
    instructor: 'instructor',
    content_reviewer: 'content reviewer',
    academic_administrator: 'Academic Administrator',
    system_administrator: 'System Administrator',
  }
  return unwrapData(await apiRequest(`/api/admin/users/${userId}/role`, {
    method: 'PUT',
    body: { role: apiRoles[role] || role },
  }))
}

export async function updateAdminUserStatus(userId, status) {
  try {
    return unwrapData(await apiRequest(`/api/admin/users/${userId}/status`, {
      method: 'PATCH',
      body: { status },
    }))
  } catch (error) {
    if (![404, 405].includes(error.status)) throw error
    return unwrapData(await apiRequest(`/api/admin/users/${userId}`, {
      method: 'PUT',
      body: { status },
    }))
  }
}

export async function updateAdminUserProfile(userId, profile) {
  return unwrapData(await apiRequest(`/api/admin/users/${userId}/profile`, {
    method: 'PATCH',
    body: profile,
  }))
}

export async function listAcademicScopeOptions() {
  const data = unwrapData(await apiRequest('/api/admin/scope-options'))
  return {
    diplomas: Array.isArray(data?.diplomas) ? data.diplomas : [],
    groups: Array.isArray(data?.groups) ? data.groups : [],
  }
}

export async function updateUserAcademicScope(userId, scope) {
  const payload = await apiRequest(`/api/admin/users/${userId}/academic-scope`, {
    method: 'PUT',
    body: scope,
  })
  const data = unwrapData(payload)
  if (data && typeof data === 'object' && (data.academic_scope || data.id || data.email)) return data
  return unwrapRecord(payload)
}

export async function getPermissions() {
  const payload = await apiRequest('/api/auth/permissions')
  return unwrapPermissions(payload)
}

const SESSION_FLAG_KEY = 'mastery.has_session'

export function markSessionActive() {
  try {
    localStorage.setItem(SESSION_FLAG_KEY, '1')
  } catch {}
}

export function clearSessionActive() {
  try {
    localStorage.removeItem(SESSION_FLAG_KEY)
  } catch {}
}

export function hasSessionHint() {
  try {
    return localStorage.getItem(SESSION_FLAG_KEY) === '1'
  } catch {
    return false
  }
}

/**
 * Fetch the current authenticated user via session cookie.
 * Only calls /api/auth/me if we have a session hint; if 401 or not logged in, returns null.
 */
export async function getCurrentUser() {
  if (!hasSessionHint()) {
    return null
  }

  try {
    const payload = await apiRequest('/api/auth/me', {
      skipAuthRedirect: true,
    })
    const user = unwrapUser(payload)
    if (!user) {
      clearSessionActive()
      return null
    }

    const perms = pickPermissions(payload)
    user.permissions = perms !== null ? perms : []
    return user
  } catch {
    clearSessionActive()
    return null
  }
}

export async function logoutRequest() {
  clearSessionActive()
  try {
    await apiRequest('/api/auth/logout', {
      method: 'POST',
      skipAuthRedirect: true,
      timeoutMs: 3000,
    })
  } catch {}
}