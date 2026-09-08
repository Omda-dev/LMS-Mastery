import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import { SWRConfig } from 'swr'
import App from './App'
import './index.css'

/**
 * Global SWR config:
 * - dedupingInterval: 10s → prevents duplicate requests when switching pages quickly
 * - revalidateOnFocus: false → don't re-fetch every time the user alt-tabs back
 * - revalidateOnReconnect: true → re-fetch when internet comes back
 * - errorRetryCount: 2 → fail fast instead of retrying 5 times (default)
 * - shouldRetryOnError: false for 4xx errors → no point retrying auth/not-found errors
 */
const swrConfig = {
  dedupingInterval: 10000,
  revalidateOnFocus: false,
  revalidateOnReconnect: true,
  errorRetryCount: 2,
  shouldRetryOnError: (error) => {
    const status = error?.status
    if (status && status >= 400 && status < 500) return false
    return true
  },
}

createRoot(document.getElementById('root')).render(
  <StrictMode>
    <SWRConfig value={swrConfig}>
      <App />
    </SWRConfig>
  </StrictMode>,
)
