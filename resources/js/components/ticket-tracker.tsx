import { cn } from '@/lib/utils';
import type { TicketStatus } from '@/types';
import { Check, Minus } from 'lucide-react';

interface TrackedTicket {
    status: TicketStatus;
    created_at: string | null;
    first_responded_at: string | null;
    resolved_at: string | null;
    closed_at: string | null;
}

const STEPS: { label: string; at: (ticket: TrackedTicket) => string | null }[] = [
    { label: 'Received', at: (ticket) => ticket.created_at },
    { label: 'Support replied', at: (ticket) => ticket.first_responded_at },
    { label: 'Resolved', at: (ticket) => ticket.resolved_at },
    { label: 'Closed', at: (ticket) => ticket.closed_at },
];

const STATUS_NOTES: Record<TicketStatus, string> = {
    open: 'Your request is with the support team.',
    pending: 'Support is waiting for your reply.',
    on_hold: 'On hold while support follows up.',
    resolved: 'Resolved. Reply below if you still need help, and the ticket reopens.',
    closed: 'This ticket is closed.',
};

function stamp(value: string): string {
    return new Date(value).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
}

/**
 * Where a ticket stands, shown like a parcel tracker. With live updates on,
 * the page reloads the ticket on every change, so steps fill in as they happen.
 */
export function TicketTracker({ ticket, live }: { ticket: TrackedTicket; live: boolean }) {
    const reached = STEPS.map((step) => step.at(ticket));
    const lastReached = reached.reduce((last, at, index) => (at ? index : last), -1);
    const next = ticket.status === 'closed' || lastReached + 1 >= STEPS.length ? -1 : lastReached + 1;

    return (
        <section className="bg-card space-y-4 rounded-sm border p-4 sm:p-6" aria-labelledby="ticket-progress-heading">
            <div>
                <h2 id="ticket-progress-heading" className="font-display text-lg font-semibold tracking-tight">
                    Progress
                </h2>
                <p className="text-muted-foreground mt-1 text-sm" aria-live="polite">
                    {STATUS_NOTES[ticket.status]}
                </p>
            </div>

            <ol className="grid gap-3 sm:grid-cols-4 sm:gap-2">
                {STEPS.map((step, index) => {
                    const at = reached[index];
                    const isNext = index === next;
                    // An earlier step can be skipped, e.g. resolved without a reply.
                    const skipped = !at && index < lastReached;

                    return (
                        <li key={step.label} className="flex items-center gap-3 sm:flex-col sm:items-start sm:gap-2">
                            <div className="flex items-center gap-2 sm:w-full">
                                <span
                                    className={cn(
                                        'relative flex size-6 shrink-0 items-center justify-center rounded-full border text-[11px] font-medium',
                                        at ? 'bg-primary text-primary-foreground border-primary' : 'bg-background text-muted-foreground',
                                        isNext && 'border-stamp text-stamp',
                                    )}
                                    aria-hidden
                                >
                                    {at ? <Check className="size-3.5" /> : skipped ? <Minus className="size-3.5" /> : index + 1}
                                    {isNext && live && <span className="border-stamp absolute inset-0 animate-ping rounded-full border opacity-40" />}
                                </span>
                                {index < STEPS.length - 1 && (
                                    <span
                                        className={cn('hidden h-px flex-1 sm:block', index < lastReached ? 'bg-primary' : 'bg-border')}
                                        aria-hidden
                                    />
                                )}
                            </div>
                            <div className="min-w-0">
                                <p className={cn('text-sm font-medium', !at && !isNext && 'text-muted-foreground')}>
                                    {step.label}
                                    <span className="sr-only">{at ? ', done' : isNext ? ', up next' : skipped ? ', skipped' : ', not yet'}</span>
                                </p>
                                <p className="text-muted-foreground font-mono text-[11px]">
                                    {at ? stamp(at) : isNext ? 'Up next' : skipped ? 'Skipped' : '—'}
                                </p>
                            </div>
                        </li>
                    );
                })}
            </ol>
        </section>
    );
}
