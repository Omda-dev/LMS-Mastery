import { defineConfig, loadEnv } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

// https://vite.dev/config/
export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), '')
  const backendUrl = env.VITE_API_PROXY || 'http://127.0.0.1:8000'

  return {
    plugins: [
      react(),
      tailwindcss(),
    ],

    server: {
      port: 3000,
      proxy: {
        // Proxy all /api/* requests to the Laravel backend
        '/api': {
          target: backendUrl,
          changeOrigin: true,
          secure: false,
        },
        // Proxy /sanctum/csrf-cookie to the Laravel backend (Sanctum SPA auth)
        '/sanctum': {
          target: backendUrl,
          changeOrigin: true,
          secure: false,
        },
      },
    },
  }
})
