import type { PortalTicketActivityEvent, TicketActivityEvent } from '@/types';

/*
 * One WebSocket subscription per channel feeds every interested component.
 * RealtimeBridge publishes here; pages subscribe through the hooks in
 * hooks/use-live-updates.ts. Kept free of Echo so pages that only listen do
 * not pull the WebSocket client into their bundle.
 */
const activity = new EventTarget();

export function publishTicketActivity(event: TicketActivityEvent): void {
    activity.dispatchEvent(new CustomEvent<TicketActivityEvent>('desk', { detail: event }));
}

export function publishPortalActivity(event: PortalTicketActivityEvent): void {
    activity.dispatchEvent(new CustomEvent<PortalTicketActivityEvent>('portal', { detail: event }));
}

export function onTicketActivity(handler: (event: TicketActivityEvent) => void): () => void {
    const listener = (event: Event) => handler((event as CustomEvent<TicketActivityEvent>).detail);
    activity.addEventListener('desk', listener);

    return () => activity.removeEventListener('desk', listener);
}

export function onPortalActivity(handler: (event: PortalTicketActivityEvent) => void): () => void {
    const listener = (event: Event) => handler((event as CustomEvent<PortalTicketActivityEvent>).detail);
    activity.addEventListener('portal', listener);

    return () => activity.removeEventListener('portal', listener);
}
