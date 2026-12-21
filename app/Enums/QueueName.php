<?php

namespace App\Enums;

/**
 * Queue names, in the order workers drain them. Live updates come first so a
 * slow mail server never delays them.
 */
enum QueueName: string
{
    /** WebSocket broadcasts. Small and latency sensitive. */
    case Realtime = 'realtime';

    /** Mail and database notifications. */
    case Notifications = 'notifications';

    /** Turning inbound support email into tickets. */
    case Inbound = 'inbound';

    /** Time-based escalation runs, one job per workspace. */
    case Automations = 'automations';

    case Default = 'default';

    /** Comma-separated list for `queue:work --queue=...`, highest priority first. */
    public static function priorityList(): string
    {
        return implode(',', array_map(fn (self $queue) => $queue->value, self::cases()));
    }
}
