import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'

// https://vite.dev/config/
export default defineConfig({
  plugins: [react(), tailwindcss()],
  build: {
    rolldownOptions: {
      output: {
        // Libraries go in their own files instead of one big bundle. They change
        // far less often than our code, so after a deploy browsers keep their
        // cached copy and only download the (small) app file again.
        advancedChunks: {
          groups: [
            { name: 'react', test: /node_modules[\\/](react|react-dom|react-router|react-router-dom|scheduler)[\\/]/ },
            { name: 'realtime', test: /node_modules[\\/](laravel-echo|pusher-js)[\\/]/ },
            { name: 'vendor', test: /node_modules[\\/]/ },
          ],
        },
      },
    },
  },
  server: {
    host: true,        // listen on 0.0.0.0 so Docker can expose it
    port: 5173,
    strictPort: true,  // fail instead of silently switching ports
    watch: {
      // Windows files mounted into Docker don't send change events,
      // so Vite checks for changes itself (needed for hot reload)
      usePolling: true,
    },
    proxy: {
      // Any request to /api/... is forwarded to Laravel.
      // "php" is the compose service name, reachable inside Docker's network.
      '/api': {
        target: 'http://php:8000',
        changeOrigin: true,
      },
      // Sanctum's CSRF cookie endpoint, called once before logging in.
      '/sanctum': {
        target: 'http://php:8000',
        changeOrigin: true,
      },
      // The WebSocket to Reverb (real-time events). The browser opens
      // ws://localhost:5173/app/<key> and Vite passes it on to the reverb container,
      // so the app still only talks to one address (Caddy does the same in production).
      '/app': {
        target: 'ws://reverb:8080',
        ws: true,
      },
    },
  },
})
