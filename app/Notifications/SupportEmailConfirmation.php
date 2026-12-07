<?php

namespace App\Notifications;

use App\Models\Workspace;
use App\Support\MailText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SupportEmailConfirmation extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Workspace $workspace, public string $confirmUrl) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Confirm the support address for '.MailText::escape($this->workspace->name))
            ->line('Confirm that '.MailText::escape($this->workspace->name).' may send and receive support mail at this address.')
            ->line('Until you confirm it, mail to this address is not treated as coming from the helpdesk.')
            ->action('Confirm address', $this->confirmUrl);
    }
}
