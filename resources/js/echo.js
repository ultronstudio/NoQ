import Echo from 'laravel-echo';

import Pusher from 'pusher-js';
window.Pusher = Pusher;

// Optional: nothing depends on websockets yet (pages update by polling), so a
// build without Reverb settings must not try to connect anywhere.
if (import.meta.env.VITE_REVERB_APP_KEY) {
    window.Echo = new Echo({
        broadcaster: 'reverb',
        key: import.meta.env.VITE_REVERB_APP_KEY,
        wsHost: import.meta.env.VITE_REVERB_HOST,
        wsPort: import.meta.env.VITE_REVERB_PORT ?? 80,
        wssPort: import.meta.env.VITE_REVERB_PORT ?? 443,
        forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
        // Pusher uses wss for the ws transport when forceTLS is true.
        // Do not retry a plain HTTP Reverb endpoint using a separate TLS transport.
        enabledTransports: ['ws'],
    });

    window.addEventListener('offline', () => window.Echo.disconnect());
    window.addEventListener('online', () => window.Echo.connector.pusher.connect());
}
