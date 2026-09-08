import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react'
import { fetchCollection, isNotificationUnread, portalPaths } from '../api/portal'

const NotificationsContext = createContext(null)

// The notifications API is not implemented yet. Once it 404s (or 501s) we stop
// polling and surface nothing, rather than repeating a failing request every minute.
const FEATURE_OFF_STATUS = new Set([404, 501])

export function NotificationsProvider({ children }) {
  const [items, setItems] = useState([])
  const [error, setError] = useState('')
  const [available, setAvailable] = useState(true)
  const [loading, setLoading] = useState(true)
  const seenProfileNotifications = useRef(new Set())
  const hasLoadedNotifications = useRef(false)

  const refresh = useCallback(async (silent = false) => {
    try {
      const data = await fetchCollection(portalPaths.notifications)
      const nextItems = Array.isArray(data) ? data : []
      const profileNotificationIds = nextItems
        .filter((item) => (item?.data?.page || item?.page) === 'profile')
        .map((item) => String(item.id || ''))
        .filter(Boolean)

      if (hasLoadedNotifications.current && profileNotificationIds.some((id) => !seenProfileNotifications.current.has(id))) {
        window.dispatchEvent(new CustomEvent('mastery:profile-updated'))
      }

      seenProfileNotifications.current = new Set(profileNotificationIds)
      hasLoadedNotifications.current = true
      setItems(nextItems)
      setError('')
    } catch (failure) {
      if (FEATURE_OFF_STATUS.has(failure.status)) {
        setAvailable(false)
        setItems([])
        setError('')
        return
      }
      setError(failure.message || 'Unable to load notifications.')
    } finally {
      if (!silent) setLoading(false)
    }
  }, [])

  useEffect(() => {
    if (!available) return undefined
    refresh(false)
    const timer = window.setInterval(() => refresh(true), 60000)
    const onChanged = () => refresh(true)
    window.addEventListener('mastery:notifications', onChanged)
    return () => {
      window.clearInterval(timer)
      window.removeEventListener('mastery:notifications', onChanged)
    }
  }, [refresh, available])

  const unreadCount = useMemo(() => items.filter(isNotificationUnread).length, [items])

  return (
    <NotificationsContext.Provider value={{ items, setItems, unreadCount, error, loading, refresh }}>
      {children}
    </NotificationsContext.Provider>
  )
}

export const useNotifications = () => useContext(NotificationsContext) || {
  items: [],
  setItems: () => {},
  unreadCount: 0,
  error: '',
  loading: false,
  refresh: async () => {},
}

export function notifyNotificationsChanged() {
  window.dispatchEvent(new CustomEvent('mastery:notifications'))
}
