import { configureRealtime } from '@/lib/realtime';
import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import { useConnectionStatus, type ConnectionStatus } from '@laravel/echo-react';

const STATES: Record<ConnectionStatus, { label: string; dot: string; hint: string }> = {
    connected: { label: 'Live', dot: 'bg-emerald-500', hint: 'Changes appear as they happen.' },
    connecting: { label: 'Connecting', dot: 'bg-amber-500', hint: 'Connecting to live updates…' },
    reconnecting: { label: 'Reconnecting', dot: 'bg-amber-500', hint: 'Connection lost. Reconnecting…' },
    disconnected: { label: 'Offline', dot: 'bg-stone-400', hint: 'Live updates are paused. Refresh to see new changes.' },
    failed: { label: 'Offline', dot: 'bg-stone-400', hint: 'Live updates are unavailable. Refresh to see new changes.' },
};

/** Shows whether live updates are flowing. Renders nothing when they are turned off. */
export function LiveIndicator({ className }: { className?: string }) {
    const { realtime } = usePage<SharedData>().props;

    if (!realtime) {
        return null;
    }

    configureRealtime(realtime);

    return <LiveStatus className={className} />;
}

function LiveStatus({ className }: { className?: string }) {
    const status = useConnectionStatus();
    const state = STATES[status] ?? STATES.disconnected;

    return (
        <span
            role="status"
            title={state.hint}
            className={cn(
                'text-muted-foreground inline-flex items-center gap-1.5 rounded-sm border px-2 py-0.5 font-mono text-[10px] font-medium tracking-[0.1em] uppercase',
                className,
            )}
        >
            <span className="relative flex size-1.5">
                {status === 'connected' && <span className="absolute inline-flex size-full animate-ping rounded-full bg-emerald-500 opacity-60" />}
                <span className={cn('relative inline-flex size-1.5 rounded-full', state.dot)} />
            </span>
            {state.label}
            <span className="sr-only">. {state.hint}</span>
        </span>
    );
}
