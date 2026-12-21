<?php

namespace App\Notifications;

use App\Enums\QueueName;
use App\Models\Ticket;
use App\Support\MailText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;

/**
 * Sent to the customer when a staff member posts a public reply. The
 * Message-ID is stored on that reply so a response threads back to the ticket.
 */
class AgentRepliedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Ticket $ticket,
        public string $body,
        public string $outboundMessageId,
        public ?string $inReplyTo = null,
    ) {
        $this->afterCommit()->onQueue(QueueName::Notifications);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $workspace = $this->ticket->workspace;
        $name = $this->ticket->contact?->name;

        return (new MailMessage)
            ->from(config('mail.from.address'), $workspace->name)
            ->replyTo($this->ticket->customerReplyAddress(), $workspace->name)
            ->subject($this->ticket->emailSubject())
            ->greeting('Hello'.($name ? ' '.MailText::escape($name) : '').',')
            ->line('There is a new reply on ticket #'.$this->ticket->number.'.')
            ->line(MailText::escape(Str::limit($this->body, 2000)))
            ->line("Reply to this email and keep {$this->ticket->emailReference()} in the subject to add more details.")
            ->salutation('— '.MailText::escape($workspace->name))
            ->withSymfonyMessage(function (Email $message) {
                $headers = $message->getHeaders();
                $headers->addIdHeader('Message-ID', $this->outboundMessageId);
                if ($this->inReplyTo) {
                    $headers->addIdHeader('In-Reply-To', $this->inReplyTo);
                    $headers->addIdHeader('References', $this->inReplyTo);
                }
                $headers->addTextHeader('Auto-Submitted', 'auto-replied');
                $headers->addTextHeader('X-Auto-Response-Suppress', 'All');
            });
    }
}
