<?php

namespace App\Events;

use App\Enums\QueueName;
use App\Realtime\TicketChannels;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Staff side: a ticket was created, changed or deleted.
 *
 * The payload is a summary for deciding whether to refresh and what to show in
 * a toast. Pages then reload their data over Inertia, which applies the normal
 * access checks, so a stale or extra event can never reveal ticket content.
 */
class TicketActivity implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use InteractsWithSockets;

    /** Broadcasts are cheap to retry and worthless when late. */
    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [1, 5];

    public int $timeout = 15;

    /**
     * @param  list<string>  $channels  private channel names from TicketChannels
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public array $channels,
        public int $ticketId,
        public array $payload,
        ?string $socket = null,
    ) {
        // The browser that made the change already has the new state.
        $this->socket = $socket;
    }

    /** @return list<PrivateChannel|PresenceChannel> */
    public function broadcastOn(): array
    {
        return [
            ...array_map(fn (string $name) => new PrivateChannel($name), $this->channels),
            new PresenceChannel(TicketChannels::presence($this->ticketId)),
        ];
    }

    public function broadcastAs(): string
    {
        return 'ticket.activity';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return $this->payload;
    }

    public function broadcastQueue(): string
    {
        return QueueName::Realtime->value;
    }
}
