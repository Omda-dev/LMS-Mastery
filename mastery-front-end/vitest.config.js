import { defineConfig } from 'vitest/config'
import react from '@vitejs/plugin-react'

// Deliberately separate from vite.config.js (which drives the actual app
// build/dev-server and is untouched by this file) — this project has no
// existing test runner, so this is additive-only tooling. Pure-logic tests
// only for now, so the default 'node' environment (no jsdom) is enough.
export default defineConfig({
  plugins: [react()],
  test: {
    environment: 'node',
    include: ['src/**/*.test.{js,jsx}'],
  },
})
