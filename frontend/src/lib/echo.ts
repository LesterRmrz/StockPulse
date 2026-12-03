import Echo from 'laravel-echo'
import Pusher from 'pusher-js'
import { api } from './api'

/**
 * Opens the WebSocket to Reverb (Laravel's real-time server).
 *
 * Reverb speaks the Pusher protocol, so Echo uses the pusher-js client.
 * The socket goes to this same page's address (localhost:5173/app/...), and
 * Vite's proxy passes it on to the reverb container (see vite.config.ts).
 *
 * Private channels: before joining "private-dashboard", pusher-js asks our
 * authorizer for a signature. We get it from Laravel with the normal API
 * client, so the session cookie and the CSRF header go along, exactly like
 * any other API call. Laravel checks routes/channels.php and signs (or 403s).
 */
export function createEcho() {
  const port = Number(window.location.port) || undefined

  return new Echo({
    broadcaster: 'reverb',
    key: import.meta.env.VITE_REVERB_APP_KEY,
    Pusher,
    wsHost: window.location.hostname,
    wsPort: port ?? 80,
    wssPort: port ?? 443,
    forceTLS: window.location.protocol === 'https:',
    // WebSocket only: no fallback to slow HTTP polling
    enabledTransports: ['ws', 'wss'],
    authorizer: (channel: { name: string }) => ({
      authorize: (socketId: string, callback: (error: Error | null, data: { auth: string } | null) => void) => {
        api
          .post<{ auth: string }>('/broadcasting/auth', { socket_id: socketId, channel_name: channel.name })
          .then((res) => callback(null, res.data))
          .catch((error: Error) => callback(error, null))
      },
    }),
  })
}

export type EchoClient = ReturnType<typeof createEcho>
