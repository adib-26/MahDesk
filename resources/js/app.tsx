import '../css/app.css';

import { Toaster } from '@/components/ui/sonner';
import type { SharedData } from '@/types';
import { createInertiaApp, usePage } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { lazy, Suspense, type ComponentType, type Key } from 'react';
import { createRoot } from 'react-dom/client';
import { route as routeFn } from 'ziggy-js';
import { initializeTheme } from './hooks/use-appearance';

declare global {
    const route: typeof routeFn;
}

const appName = import.meta.env.VITE_APP_NAME || 'MahbubDesk';

// The WebSocket client is downloaded only by users who get live updates.
const RealtimeBridge = lazy(() => import('@/components/realtime/realtime-bridge'));

function LiveUpdates() {
    const { realtime } = usePage<SharedData>().props;

    return realtime ? (
        <Suspense fallback={null}>
            <RealtimeBridge />
        </Suspense>
    ) : null;
}

interface PageSlot {
    Component: ComponentType<Record<string, unknown>>;
    key: Key;
    props: Record<string, unknown>;
}

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) => resolvePageComponent(`./pages/${name}.tsx`, import.meta.glob('./pages/**/*.tsx')),
    setup({ el, App, props }) {
        const root = createRoot(el);

        root.render(
            <>
                <App {...props}>
                    {({ Component, key, props: pageProps }: PageSlot) => (
                        <>
                            <Component key={key} {...pageProps} />
                            {/* Beside the page, so live subscriptions survive navigation. */}
                            <LiveUpdates />
                        </>
                    )}
                </App>
                <Toaster />
            </>,
        );
    },
    progress: {
        color: '#4B5563',
    },
});

// This will set light / dark mode on load...
initializeTheme();
