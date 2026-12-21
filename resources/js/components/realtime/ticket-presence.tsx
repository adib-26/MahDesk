import type { TicketTypist, TicketViewer } from '@/hooks/use-ticket-presence';
import { initials } from '@/lib/desk';
import { cn } from '@/lib/utils';
import { Eye, PenLine } from 'lucide-react';

function listNames(names: string[]): string {
    if (names.length <= 2) {
        return names.join(' and ');
    }

    return `${names.slice(0, 2).join(', ')} and ${names.length - 2} more`;
}

/** Avatars of other staff who have this ticket open. */
export function TicketViewers({ viewers }: { viewers: TicketViewer[] }) {
    if (viewers.length === 0) {
        return null;
    }

    return (
        <div className="text-muted-foreground flex items-center gap-2 text-xs">
            <Eye className="size-3.5" aria-hidden />
            <div className="flex -space-x-1.5" aria-hidden>
                {viewers.slice(0, 4).map((viewer) => (
                    <span
                        key={viewer.id}
                        title={viewer.name}
                        className="bg-muted text-foreground ring-background flex size-6 items-center justify-center rounded-full font-mono text-[10px] font-medium ring-2"
                    >
                        {initials(viewer.name)}
                    </span>
                ))}
            </div>
            <span>
                {listNames(viewers.map((viewer) => viewer.name))} {viewers.length === 1 ? 'is' : 'are'} also viewing
            </span>
        </div>
    );
}

/**
 * Who is writing on this ticket right now. When someone else is writing a
 * public reply while you are too, it warns before the customer gets two answers.
 */
export function TypingNotice({ typists, composing }: { typists: TicketTypist[]; composing: TicketTypist['kind'] | null }) {
    if (typists.length === 0) {
        return null;
    }

    const replying = typists.filter((typist) => typist.kind === 'reply');
    const noting = typists.filter((typist) => typist.kind === 'note');
    const collision = composing === 'reply' && replying.length > 0;

    const parts = [
        replying.length > 0 &&
            `${listNames(replying.map((typist) => typist.name))} ${replying.length === 1 ? 'is writing a reply' : 'are writing replies'}`,
        noting.length > 0 &&
            `${listNames(noting.map((typist) => typist.name))} ${noting.length === 1 ? 'is adding an internal note' : 'are adding internal notes'}`,
    ].filter(Boolean);

    return (
        <p
            className={cn(
                'flex items-start gap-2 rounded-sm border px-3 py-2 text-xs',
                collision
                    ? 'border-amber-800/30 bg-amber-50 text-amber-950 dark:border-amber-300/25 dark:bg-amber-950/30 dark:text-amber-100'
                    : 'text-muted-foreground border-dashed',
            )}
        >
            <PenLine className="mt-0.5 size-3.5 shrink-0" aria-hidden />
            <span>
                {parts.join('. ')}…{collision && ' Check the conversation before you send, so the customer does not get two answers.'}
            </span>
        </p>
    );
}
