import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import { SWRConfig } from 'swr'
import App from './App'
import './index.css'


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
