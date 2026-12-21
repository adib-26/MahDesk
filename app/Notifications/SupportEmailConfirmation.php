<?php

namespace App\Notifications;

use App\Enums\QueueName;
use App\Models\Workspace;
use App\Support\MailText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The payload carries a signed confirmation link, so it is encrypted while queued. */
class SupportEmailConfirmation extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public Workspace $workspace, public string $confirmUrl)
    {
        $this->onQueue(QueueName::Notifications);
    }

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
