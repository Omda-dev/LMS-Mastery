import { useCallback, useEffect, useRef, useState } from 'react'

export function useRemoteList(loader) {
  const [items, setItems] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const controllerRef = useRef(null)

  const reload = useCallback(async () => {
    controllerRef.current?.abort()
    const controller = new AbortController()
    setLoading(true)
    setError('')
    controllerRef.current = controller
    try {
      const data = await loader({ signal: controller.signal })
      if (!controller.signal.aborted) setItems(Array.isArray(data) ? data : data?.items || [])
    } catch (failure) {
      if (!controller.signal.aborted) {
        setError(failure.message || 'Unable to load data.')
        setItems([])
      }
    } finally {
      if (!controller.signal.aborted && controllerRef.current === controller) setLoading(false)
    }
  }, [loader])

  useEffect(() => () => controllerRef.current?.abort(), [])
  useEffect(() => { reload() }, [reload])
  return { items, setItems, loading, error, setError, reload }
}
