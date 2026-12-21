import type { RealtimeConnection } from '@/types';
import { router } from '@inertiajs/react';
import { configureEcho, echo } from '@laravel/echo-react';

let configured = false;

/**
 * Laravel keeps the CSRF token in a readable XSRF-TOKEN cookie. Reading it per
 * request keeps channel authorization working after login rotates the token.
 */
function xsrfToken(): string {
    const cookie = document.cookie.split('; ').find((row) => row.startsWith('XSRF-TOKEN='));

    return cookie ? decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) : '';
}

/**
 * Point Echo at the app's Reverb server. The settings arrive as a page prop
 * at runtime, so the same asset build works locally, in Docker and behind a
 * proxy. Safe to call on every render: only the first call does anything.
 */
export function configureRealtime(connection: RealtimeConnection): void {
    if (configured) {
        return;
    }

    configured = true;

    configureEcho({
        broadcaster: 'reverb',
        key: connection.key,
        wsHost: connection.host,
        wsPort: connection.port,
        wssPort: connection.port,
        forceTLS: connection.scheme === 'https',
        enabledTransports: ['ws', 'wss'],
        channelAuthorization: {
            endpoint: '/broadcasting/auth',
            transport: 'ajax',
            customHandler: (
                { socketId, channelName }: { socketId: string; channelName: string },
                callback: (error: Error | null, data: { auth: string; channel_data?: string } | null) => void,
            ) => {
                fetch('/broadcasting/auth', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-XSRF-TOKEN': xsrfToken(),
                    },
                    body: JSON.stringify({ socket_id: socketId, channel_name: channelName }),
                })
                    .then(async (response) => {
                        if (!response.ok) {
                            throw new Error(`Channel authorization failed with HTTP ${response.status}.`);
                        }

                        callback(null, await response.json());
                    })
                    .catch((error: Error) => callback(error, null));
            },
        },
    });

    // Tag Inertia requests with this tab's socket id. The server leaves that
    // socket out of the broadcast for a change the tab just made itself.
    router.on('before', (event) => {
        const socketId = echo().socketId();

        if (socketId) {
            event.detail.visit.headers = { ...event.detail.visit.headers, 'X-Socket-ID': socketId };
        }
    });
}
