<?php

namespace App\Observers;

use App\Models\TicketMessage;
use App\Realtime\TicketActivityRecorder;

class TicketMessageObserver
{
    public function __construct(private TicketActivityRecorder $activity) {}

    public function created(TicketMessage $message): void
    {
        $this->activity->messageCreated($message);
    }
}
