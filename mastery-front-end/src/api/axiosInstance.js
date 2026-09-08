import axios from 'axios'

function resolveApiBaseUrl() {
  const raw = String(
    import.meta.env.VITE_API_BASE_URL
    || import.meta.env.VITE_API_URL
    || '/api',
  ).trim().replace(/\/$/, '')

  let url = raw || '/api'
  if (!url.startsWith('http')) {
    return /\/api$/i.test(url) ? url : `${url}/api`
  }

  // Align hostname with window.location to prevent cookie/CSRF mismatch between localhost and 127.0.0.1
  if (typeof window !== 'undefined' && window.location?.hostname) {
    const currentHost = window.location.hostname
    try {
      const parsed = new URL(url)
      const isLocalHostOrIp = parsed.hostname === 'localhost' || parsed.hostname === '127.0.0.1'
      const currentIsLocal = currentHost === 'localhost' || currentHost === '127.0.0.1'
      if (isLocalHostOrIp && currentIsLocal && parsed.hostname !== currentHost) {
        parsed.hostname = currentHost
        url = parsed.toString().replace(/\/$/, '')
      }
    } catch {
      // fallback to url as-is
    }
  }

  if (/\/api$/i.test(url)) return url
  return `${url}/api`
}

export const API_BASE_URL = resolveApiBaseUrl()
export const BACKEND_ROOT_URL = API_BASE_URL.replace(/\/api$/, '') || ''

const api = axios.create({
  baseURL: API_BASE_URL,
  timeout: 30000,
  withCredentials: true,
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  },
  xsrfCookieName: 'XSRF-TOKEN',
  xsrfHeaderName: 'X-XSRF-TOKEN',
})

api.interceptors.request.use((config) => {
  if (config.data instanceof FormData) {
    delete config.headers['Content-Type']
  }
  return config
})

api.interceptors.response.use(
  (response) => response,
  (error) => {
    const status = error.response?.status
    const url = String(error.config?.url || '')
    const skip = error.config?.skipAuthRedirect || /\/auth\/(login|register|mfa)/i.test(url)
    if (status === 401 && !skip) {
      window.dispatchEvent(new CustomEvent('mastery:unauthorized'))
    }
    return Promise.reject(error)
  },
)

export default api