// Purge any legacy API token from client storage to prevent token persistence
try {
  localStorage.removeItem('mastery.api_token')
  sessionStorage.removeItem('mastery.api_token')
} catch {}

export function getToken() {
  return null
}

export function setToken() {
  // No-op: Authentication is stateful cookie-based (HttpOnly session cookie)
}

export function clearToken() {
  try {
    localStorage.removeItem('mastery.api_token')
    sessionStorage.removeItem('mastery.api_token')
  } catch {}
}