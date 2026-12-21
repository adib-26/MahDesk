import { onPortalActivity, onTicketActivity } from '@/lib/ticket-activity';
import type { PortalTicketActivityEvent, TicketActivityEvent } from '@/types';
import { router } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';

/** Run `handler` for every desk ticket event while the component is mounted. */
export function useTicketActivity(handler: (event: TicketActivityEvent) => void): void {
    const latest = useRef(handler);

    useEffect(() => {
        latest.current = handler;
    });

    useEffect(() => onTicketActivity((event) => latest.current(event)), []);
}

/** Run `handler` for every event about the customer's own tickets. */
export function usePortalActivity(handler: (event: PortalTicketActivityEvent) => void): void {
    const latest = useRef(handler);

    useEffect(() => {
        latest.current = handler;
    });

    useEffect(() => onPortalActivity((event) => latest.current(event)), []);
}

interface LiveReloadOptions {
    /** Wait this long after the last event, so a burst of events causes one request. */
    delay?: number;
    /** Extra random delay, so many open dashboards do not all ask the server at once. */
    jitter?: number;
    /** The page answered 403 or 404: access was removed or the record deleted. */
    onUnavailable?: () => void;
}

/**
 * Returns a function that schedules a partial reload of the given props.
 *
 * Reloads are async Inertia visits: they never cancel a form the user is
 * submitting, and Inertia drops the response if the user has moved to
 * another page meanwhile. Component state, such as a half-written reply, is
 * kept.
 */
export function useLiveReload(only: string[], { delay = 400, jitter = 0, onUnavailable }: LiveReloadOptions = {}): () => void {
    const timer = useRef<number | undefined>(undefined);
    const unavailable = useRef(onUnavailable);
    const props = only.join(',');

    useEffect(() => {
        unavailable.current = onUnavailable;
    });

    useEffect(() => () => window.clearTimeout(timer.current), []);

    return useCallback(() => {
        window.clearTimeout(timer.current);

        timer.current = window.setTimeout(
            () => {
                // Without this, Inertia shows a 403 or 404 page in a modal.
                const stopWatching = router.on('invalid', (event) => {
                    const status = event.detail.response.status;

                    if (unavailable.current && (status === 403 || status === 404)) {
                        event.preventDefault();
                        unavailable.current();
                    }
                });

                router.reload({ only: props.split(','), async: true, onFinish: () => stopWatching() });
            },
            delay + Math.random() * jitter,
        );
    }, [props, delay, jitter]);
}

/** Ids highlighted for a few seconds after a live change, e.g. table rows. */
export function useFlashIds(duration = 4000): [ReadonlySet<number>, (id: number) => void] {
    const [ids, setIds] = useState<ReadonlySet<number>>(() => new Set());
    const timers = useRef(new Map<number, number>());

    useEffect(() => {
        const pending = timers.current;

        return () => pending.forEach((timeout) => window.clearTimeout(timeout));
    }, []);

    const flash = useCallback(
        (id: number) => {
            setIds((current) => new Set(current).add(id));
            window.clearTimeout(timers.current.get(id));
            timers.current.set(
                id,
                window.setTimeout(() => {
                    timers.current.delete(id);
                    setIds((current) => {
                        const next = new Set(current);
                        next.delete(id);

                        return next;
                    });
                }, duration),
            );
        },
        [duration],
    );

    return [ids, flash];
}
