import { configureRealtime } from '@/lib/realtime';
import type { RealtimeConnection } from '@/types';
import { echo } from '@laravel/echo-react';
import { useCallback, useEffect, useRef, useState } from 'react';

export interface TicketViewer {
    id: number;
    name: string;
}

export interface TicketTypist extends TicketViewer {
    kind: 'reply' | 'note';
}

interface PresenceChannel {
    here(callback: (members: TicketViewer[]) => void): PresenceChannel;
    joining(callback: (member: TicketViewer) => void): PresenceChannel;
    leaving(callback: (member: TicketViewer) => void): PresenceChannel;
    listenForWhisper(event: string, callback: (payload: TicketTypist) => void): PresenceChannel;
    whisper(event: string, payload: TicketTypist): PresenceChannel;
}

/** A typing notice is shown this long after the last keystroke it reported. */
const TYPING_VISIBLE_MS = 4000;

/** Send at most one typing notice per this many milliseconds. */
const TYPING_THROTTLE_MS = 2000;

/**
 * Who else has this ticket open, and who is writing a reply or note.
 *
 * Uses the presence channel `tickets.{id}`, which only staff who may view the
 * ticket can join. Typing notices are client events ("whispers"): they travel
 * between browsers through Reverb and never reach the database.
 */
export function useTicketPresence(ticketId: number, me: TicketViewer, connection: RealtimeConnection | null | undefined) {
    const [viewers, setViewers] = useState<TicketViewer[]>([]);
    const [typists, setTypists] = useState<TicketTypist[]>([]);
    const channel = useRef<PresenceChannel | null>(null);
    const lastWhisper = useRef(0);
    const expiry = useRef(new Map<number, number>());
    const settings = useRef(connection);
    const enabled = Boolean(connection);

    useEffect(() => {
        settings.current = connection;
    });

    useEffect(() => {
        if (!enabled || !settings.current) {
            return;
        }

        configureRealtime(settings.current);

        const name = `tickets.${ticketId}`;
        const timers = expiry.current;
        const forget = (id: number) => {
            window.clearTimeout(timers.get(id));
            timers.delete(id);
            setTypists((current) => current.filter((typist) => typist.id !== id));
        };

        const presence = echo().join(name) as unknown as PresenceChannel;
        channel.current = presence;

        presence
            .here((members) => setViewers(members))
            .joining((member) => setViewers((current) => [...current.filter((viewer) => viewer.id !== member.id), member]))
            .leaving((member) => {
                setViewers((current) => current.filter((viewer) => viewer.id !== member.id));
                forget(member.id);
            })
            .listenForWhisper('typing', (typist) => {
                setTypists((current) => [...current.filter((entry) => entry.id !== typist.id), typist]);
                window.clearTimeout(timers.get(typist.id));
                timers.set(
                    typist.id,
                    window.setTimeout(() => forget(typist.id), TYPING_VISIBLE_MS),
                );
            });

        return () => {
            channel.current = null;
            timers.forEach((timeout) => window.clearTimeout(timeout));
            timers.clear();
            echo().leave(name);
            setViewers([]);
            setTypists([]);
        };
    }, [ticketId, enabled]);

    const notifyTyping = useCallback(
        (kind: TicketTypist['kind']) => {
            const now = Date.now();

            if (!channel.current || now - lastWhisper.current < TYPING_THROTTLE_MS) {
                return;
            }

            lastWhisper.current = now;
            channel.current.whisper('typing', { id: me.id, name: me.name, kind });
        },
        [me.id, me.name],
    );

    return {
        viewers: viewers.filter((viewer) => viewer.id !== me.id),
        typists: typists.filter((typist) => typist.id !== me.id),
        notifyTyping,
    };
}
