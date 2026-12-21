<?php

namespace App\Events;

use App\Enums\QueueName;
use App\Realtime\TicketChannels;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Customer side: live tracking for one of the customer's own tickets.
 *
 * Sent only for changes the portal shows (public replies, status, priority,
 * subject). It never names staff or mentions internal notes and assignment.
 */
class CustomerTicketActivity implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use InteractsWithSockets;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [1, 5];

    public int $timeout = 15;

    /** @param  array<string, mixed>  $payload */
    public function __construct(
        public int $customerUserId,
        public array $payload,
        ?string $socket = null,
    ) {
        $this->socket = $socket;
    }

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel(TicketChannels::customer($this->customerUserId))];
    }

    public function broadcastAs(): string
    {
        return 'portal.ticket.activity';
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
