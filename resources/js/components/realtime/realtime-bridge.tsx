import { STATUS_LABELS } from '@/lib/desk';
import { configureRealtime } from '@/lib/realtime';
import { onPortalActivity, onTicketActivity, publishPortalActivity, publishTicketActivity } from '@/lib/ticket-activity';
import type { PortalTicketActivityEvent, SharedData, TicketActivityEvent } from '@/types';
import { router, usePage } from '@inertiajs/react';
import { useEcho } from '@laravel/echo-react';
import { useEffect } from 'react';
import { toast } from 'sonner';

/**
 * Keeps the WebSocket subscriptions for the current page and hands their
 * events to the page (hooks/use-live-updates.ts).
 *
 * Rendered next to the page rather than inside it, so moving between desk
 * pages keeps the same subscriptions instead of leaving and re-joining them.
 * app.tsx loads this module only for users with live updates turned on.
 */
export default function RealtimeBridge() {
    const { props, component } = usePage<SharedData>();
    const { realtime, ticketChannels = [] } = props;

    if (!realtime) {
        return null;
    }

    // Before the children below run their effects, which use Echo.
    configureRealtime(realtime);

    const onPortal = component.startsWith('customer/');

    return (
        <>
            {ticketChannels.map((name) => (
                <DeskChannel key={name} name={name} />
            ))}
            {onPortal && <PortalChannel key={realtime.portalChannel} name={realtime.portalChannel} />}
            {ticketChannels.length > 0 && <DeskToasts />}
            {onPortal && <PortalToasts />}
        </>
    );
}

function DeskChannel({ name }: { name: string }) {
    useEcho<TicketActivityEvent>(name, '.ticket.activity', publishTicketActivity, [], 'private');

    return null;
}

function PortalChannel({ name }: { name: string }) {
    useEcho<PortalTicketActivityEvent>(name, '.portal.ticket.activity', publishPortalActivity, [], 'private');

    return null;
}

/** Toasts for the changes that concern the signed-in agent personally. */
function DeskToasts() {
    const { auth, currentWorkspace } = usePage<SharedData>().props;
    const me = auth.user.id;
    const workspaceSlug = currentWorkspace?.slug;

    useEffect(
        () =>
            onTicketActivity((event) => {
                if (event.actor?.id === me || event.action === 'deleted' || event.assignee_id !== me) {
                    return;
                }

                const open = workspaceSlug
                    ? { label: 'Open', onClick: () => router.visit(route('desk.tickets.show', { workspace: workspaceSlug, ticket: event.id })) }
                    : undefined;
                const newlyAssigned = event.previous_assignee_id !== me && (event.action === 'created' || event.changes.includes('assignee_id'));

                if (newlyAssigned) {
                    toast.info(`Ticket #${event.number} was assigned to you`, { description: event.subject, action: open });
                } else if (event.customer_replied) {
                    toast.info(`New customer reply on #${event.number}`, { description: event.subject, action: open });
                }
            }),
        [me, workspaceSlug],
    );

    return null;
}

/** Order-tracking style notices: support answered, or the ticket moved on. */
function PortalToasts() {
    useEffect(
        () =>
            onPortalActivity((event) => {
                const open = { label: 'View', onClick: () => router.visit(route('customer.tickets.show', { ticket: event.id })) };

                if (event.support_replied) {
                    toast.info(`Support replied to #${event.number}`, { description: event.subject, action: open });
                } else if (event.changes.includes('status')) {
                    toast(`#${event.number} is now ${STATUS_LABELS[event.status].toLowerCase()}`, { description: event.subject, action: open });
                }
            }),
        [],
    );

    return null;
}
