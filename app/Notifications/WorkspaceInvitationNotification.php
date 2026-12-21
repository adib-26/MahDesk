<?php

namespace App\Notifications;

use App\Enums\QueueName;
use App\Models\WorkspaceInvitation;
use App\Support\MailText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Queued, so inviting someone does not wait on the mail server.
 *
 * The database stores only a hash of the invitation token; the plain token
 * exists in memory when the invitation is issued. The link is therefore built
 * here, and ShouldBeEncrypted keeps it encrypted while the job waits in Redis.
 */
class WorkspaceInvitationNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    private string $acceptUrl;

    private string $workspaceName;

    private string $roleLabel;

    private ?string $inviteeName;

    public function __construct(WorkspaceInvitation $invitation)
    {
        $this->acceptUrl = route('invitations.show', $invitation->plainToken ?: $invitation->token);
        $this->workspaceName = $invitation->workspace->name;
        $this->roleLabel = $invitation->role()->label();
        $this->inviteeName = $invitation->name;

        $this->afterCommit()->onQueue(QueueName::Notifications);
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("You're invited to {$this->workspaceName}")
            ->greeting('Hello'.($this->inviteeName ? ' '.MailText::escape($this->inviteeName) : '').',')
            ->line('You have been invited to join '.MailText::escape($this->workspaceName)." as {$this->roleLabel}.")
            ->action('Accept invitation', $this->acceptUrl)
            ->line('This invitation expires in 7 days. If you were not expecting it, you can ignore this email.');
    }
}
