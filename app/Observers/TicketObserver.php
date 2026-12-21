<?php

namespace App\Observers;

use App\Models\Ticket;
use App\Realtime\TicketActivityRecorder;

/**
 * Reports every ticket write to the activity recorder, which invalidates
 * cached figures and pushes live updates once the unit of work is done.
 */
class TicketObserver
{
    public function __construct(private TicketActivityRecorder $activity) {}

    public function created(Ticket $ticket): void
    {
        $this->activity->created($ticket);
    }

    public function updated(Ticket $ticket): void
    {
        $this->activity->updated($ticket);
    }

    public function deleted(Ticket $ticket): void
    {
        $this->activity->deleted($ticket);
    }
}
