import { useState } from 'react'

const readDrafts = (key) => {
  try {
    const raw = sessionStorage.getItem(key)
    const parsed = raw ? JSON.parse(raw) : []
    return Array.isArray(parsed) ? parsed : []
  } catch {
    return []
  }
}

export const useDraftList = (key, remoteItems = []) => {
  const [drafts, setDrafts] = useState(() => readDrafts(key))

  const add = (item) => {
    setDrafts((current) => {
      const next = [item, ...current]
      sessionStorage.setItem(key, JSON.stringify(next))
      return next
    })
  }

  const addMany = (items) => {
    setDrafts((current) => {
      const next = [...items, ...current]
      sessionStorage.setItem(key, JSON.stringify(next))
      return next
    })
  }

  return { items: [...drafts, ...remoteItems], add, addMany }
}
