const KEY = 'mastery.page_params'

export function readPageParams() {
  try {
    const parsed = JSON.parse(sessionStorage.getItem(KEY) || 'null')
    return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : {}
  } catch {
    return {}
  }
}

export function writePageParams(params) {
  try {
    const next = params && typeof params === 'object' ? Object.fromEntries(
      Object.entries(params).filter(([, value]) => value !== undefined && value !== null && value !== ''),
    ) : {}
    if (!Object.keys(next).length) sessionStorage.removeItem(KEY)
    else sessionStorage.setItem(KEY, JSON.stringify(next))
    return next
  } catch {
    return params || {}
  }
}
