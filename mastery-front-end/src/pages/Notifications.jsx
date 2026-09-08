import { Award, Bell, BookOpen, CalendarClock, CheckCheck, ClipboardCheck, Megaphone, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { clearNotifications, isNotificationUnread, markAllNotificationsRead, markNotificationRead } from '../api/portal'
import { CollectionBanner, EmptyState, ListSkeleton, PageIntro, Panel, Pill } from '../components/ui'
import { notifyNotificationsChanged, useNotifications } from '../context/NotificationsContext'

const notificationStyle = {
  deadline: [CalendarClock, 'bg-rose-50 text-rose-600'], grade: [BookOpen, 'bg-emerald-50 text-emerald-600'],
  live: [Bell, 'bg-violet-50 text-violet-600'], announcement: [Megaphone, 'bg-blue-50 text-blue-600'], achievement: [Award, 'bg-amber-50 text-amber-600'],
  approval: [ClipboardCheck, 'bg-amber-50 text-amber-700'],
}

export default function Notifications({ onNavigate }) {
  const { items, setItems, error, loading, refresh } = useNotifications()
  const [filter, setFilter] = useState('All')
  const [busy, setBusy] = useState('')
  const [actionError, setActionError] = useState('')
  const visible = filter === 'Unread' ? items.filter(isNotificationUnread) : items
  const unreadCount = items.filter(isNotificationUnread).length

  const markRead = async (item) => {
    if (!isNotificationUnread(item)) return
    setActionError('')
    setItems((all) => all.map((entry) => entry.id === item.id ? { ...entry, unread: false, read: true, is_read: true } : entry))
    try {
      await markNotificationRead(item.id)
      notifyNotificationsChanged()
    } catch (failure) {
      setActionError(failure.message)
      refresh()
    }
  }

  const openNotification = async (item) => {
    await markRead(item)
    const page = item?.data?.page
    if (page && onNavigate) onNavigate(page, item.data?.params || {})
  }

  const markAll = async () => {
    setBusy('read')
    setActionError('')
    try {
      await markAllNotificationsRead(items)
      setItems((all) => all.map((entry) => ({ ...entry, unread: false, read: true, is_read: true })))
      notifyNotificationsChanged()
    } catch (failure) {
      setActionError(failure.message)
    } finally {
      setBusy('')
    }
  }

  const clearAll = async () => {
    setBusy('clear')
    setActionError('')
    try {
      await clearNotifications()
      setItems([])
      notifyNotificationsChanged()
    } catch (failure) {
      setActionError(failure.message)
    } finally {
      setBusy('')
    }
  }

  return (
    <div className="animate-in">
      <PageIntro eyebrow="Stay up to date" title="Notifications" description="Deadlines, course updates, grades, and learning reminders in one place." action={<button disabled={busy === 'read'} onClick={markAll} className="flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-600 disabled:opacity-50"><CheckCheck size={15} />{busy === 'read' ? 'Updating…' : 'Mark all as read'}</button>} />
      <CollectionBanner error={error || actionError} onRetry={refresh} />
      <Panel className="overflow-hidden">
        <div className="flex items-center justify-between border-b border-slate-100 px-4 sm:px-6">
          <div className="flex gap-1">
            {['All', 'Unread'].map((option) => (
              <button key={option} onClick={() => setFilter(option)} className={`relative px-4 py-4 text-xs font-bold ${filter === option ? 'text-mint-500' : 'text-slate-500'}`}>
                {option}
                {option === 'Unread' && <span className="ml-1.5 rounded-full bg-rose-500 px-1.5 py-0.5 text-[9px] text-white">{unreadCount}</span>}
                {filter === option && <span className="absolute inset-x-2 bottom-0 h-0.5 bg-mint-500" />}
              </button>
            ))}
          </div>
          <button disabled={busy === 'clear'} onClick={clearAll} className="flex items-center gap-1.5 text-[10px] font-bold text-slate-400 hover:text-rose-600 disabled:opacity-50"><Trash2 size={13} />{busy === 'clear' ? 'Clearing…' : 'Clear all'}</button>
        </div>
        {loading ? (
          <ListSkeleton rows={5} />
        ) : visible.length ? (
          <div className="divide-y divide-slate-100">
            {visible.map((item) => {
              const [Icon, tone] = notificationStyle[item.type] || notificationStyle.announcement
              const unread = isNotificationUnread(item)
              return (
                <button key={item.id} onClick={() => openNotification(item)} className={`flex w-full gap-4 p-5 text-left transition hover:bg-slate-50 sm:px-6 ${unread ? 'bg-teal-50/20' : ''}`}>
                  <div className={`grid h-11 w-11 shrink-0 place-items-center rounded-xl ${tone}`}><Icon size={19} /></div>
                  <div className="min-w-0 flex-1">
                    <div className="flex items-center gap-2"><h3 className="text-sm font-bold text-ink-950">{item.title}</h3>{unread && <span className="h-2 w-2 rounded-full bg-mint-500" />}</div>
                    <p className="mt-1 text-xs leading-5 text-slate-500">{item.message || item.text || item.body}</p>
                    <p className="mt-2 text-[10px] font-semibold text-slate-400">{item.time || item.created_at || ''}</p>
                  </div>
                  <Pill>{item.type}</Pill>
                </button>
              )
            })}
          </div>
        ) : <EmptyState icon={Bell} title="You’re all caught up" description="New course updates and reminders will appear here." />}
      </Panel>
    </div>
  )
}
