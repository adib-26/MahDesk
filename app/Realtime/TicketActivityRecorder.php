<?php

namespace App\Realtime;

use App\Events\CustomerTicketActivity;
use App\Events\TicketActivity;
use App\Models\Contact;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Support\WorkspaceCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Collects ticket writes during one request, queued job or command, then
 * broadcasts them once when it finishes, after its transactions committed.
 *
 * A single reply saves the ticket several times (message, touch, status, SLA,
 * automations). Clients get one event per ticket instead of one per save, and
 * every write path is covered because the input comes from model observers.
 *
 * Bound as a scoped singleton: each HTTP request and each queued job gets its
 * own recorder.
 */
class TicketActivityRecorder
{
    /** @var array<int, PendingTicketActivity> keyed by ticket id */
    private array $pending = [];

    private bool $scheduled = false;

    /** @var array{id: int, name: string}|null */
    private ?array $actor = null;

    private ?string $socket = null;

    public function __construct(private WorkspaceCache $cache) {}

    public function created(Ticket $ticket): void
    {
        $activity = $this->activityFor($ticket->getKey(), $ticket->workspace_id);
        $activity->created = true;
        $activity->rememberPrevious(null);
    }

    public function updated(Ticket $ticket): void
    {
        $activity = $this->activityFor($ticket->getKey(), $ticket->workspace_id);
        $activity->rememberPrevious([
            'team_id' => self::id($ticket->getOriginal('team_id')),
            'assignee_id' => self::id($ticket->getOriginal('assignee_id')),
        ]);
        $activity->addChanges(array_keys($ticket->getChanges()));
    }

    public function deleted(Ticket $ticket): void
    {
        $activity = $this->activityFor($ticket->getKey(), $ticket->workspace_id);
        $activity->deleted = true;
        $activity->rememberPrevious($this->placementOf($ticket));
        $activity->deletedState = [
            ...$this->stateOf($ticket),
            'customer_user_id' => self::id($ticket->relationLoaded('contact')
                ? $ticket->contact?->user_id
                : $ticket->contact()->value('user_id')),
        ];
    }

    public function messageCreated(TicketMessage $message): void
    {
        // The message touches its ticket, which reports the workspace.
        $activity = $this->activityFor((int) $message->ticket_id);

        match (true) {
            $message->kind === 'reply' && $message->is_from_contact => $activity->customerReplied = true,
            $message->kind === 'reply' => $activity->staffReplied = true,
            $message->kind === 'note' => $activity->noteAdded = true,
            default => null,
        };
    }

    /** A contact's tickets are removed by a database cascade, which fires no model events. */
    public function contactDeleting(Contact $contact): void
    {
        $contact->tickets()
            ->get(['id', 'workspace_id', 'number', 'subject', 'status', 'priority', 'team_id', 'assignee_id', 'contact_id'])
            ->each(fn (Ticket $ticket) => $this->deleted($ticket->setRelation('contact', $contact)));
    }

    /**
     * Query-builder updates fire no model events either. Pass the tickets as
     * they were before the update.
     *
     * @param  Collection<int, Ticket>  $before
     * @param  list<string>  $attributes
     */
    public function bulkUpdated(Collection $before, array $attributes): void
    {
        foreach ($before as $ticket) {
            $activity = $this->activityFor($ticket->getKey(), $ticket->workspace_id);
            $activity->rememberPrevious($this->placementOf($ticket));
            $activity->addChanges($attributes);
        }
    }

    /** Broadcast and clear everything recorded so far. Runs automatically at the end of the unit of work. */
    public function flush(): void
    {
        [$pending, $actor, $socket] = [$this->pending, $this->actor, $this->socket];
        $this->pending = [];
        $this->scheduled = false;
        $this->actor = null;
        $this->socket = null;

        if ($pending === []) {
            return;
        }

        $tickets = Ticket::query()
            ->whereKey(array_keys($pending))
            ->with('contact:id,user_id')
            ->get(['id', 'workspace_id', 'number', 'subject', 'status', 'priority', 'team_id', 'assignee_id', 'contact_id'])
            ->keyBy('id');

        $events = [];
        $workspaceIds = [];

        foreach ($pending as $ticketId => $activity) {
            $ticket = $tickets->get($ticketId);

            // Missing without a delete means the write was rolled back.
            $state = $ticket
                ? [...$this->stateOf($ticket), 'customer_user_id' => self::id($ticket->contact?->user_id)]
                : $activity->deletedState;

            if ($state === null) {
                continue;
            }

            $workspaceIds[$state['workspace_id']] = true;
            $action = match (true) {
                $ticket === null => 'deleted',
                $activity->created => 'created',
                default => 'updated',
            };

            $events[] = new TicketActivity(
                TicketChannels::forTicketChange(
                    $state['workspace_id'],
                    ['team_id' => $state['team_id'], 'assignee_id' => $state['assignee_id']],
                    $activity->previousKnown ? $activity->previous : null,
                ),
                $ticketId,
                [
                    'id' => $ticketId,
                    'workspace_id' => $state['workspace_id'],
                    'number' => $state['number'],
                    'subject' => Str::limit($state['subject'], 120),
                    'action' => $action,
                    'changes' => $activity->changes(),
                    'status' => $state['status'],
                    'priority' => $state['priority'],
                    'team_id' => $state['team_id'],
                    'assignee_id' => $state['assignee_id'],
                    'previous_assignee_id' => $activity->previous['assignee_id'] ?? null,
                    'customer_replied' => $activity->customerReplied,
                    'staff_replied' => $activity->staffReplied,
                    'note_added' => $activity->noteAdded,
                    'actor' => $actor,
                    'at' => now()->toIso8601String(),
                ],
                $socket,
            );

            if ($state['customer_user_id'] !== null && $activity->isVisibleToCustomer()) {
                $events[] = new CustomerTicketActivity($state['customer_user_id'], [
                    'id' => $ticketId,
                    'number' => $state['number'],
                    'subject' => Str::limit($state['subject'], 120),
                    'action' => $action,
                    'changes' => $activity->customerVisibleChanges(),
                    'status' => $state['status'],
                    'priority' => $state['priority'],
                    'support_replied' => $activity->staffReplied,
                    'at' => now()->toIso8601String(),
                ], $socket);
            }
        }

        // Figures cached while this unit of work was still writing are stale too.
        foreach (array_keys($workspaceIds) as $workspaceId) {
            $this->cache->flush($workspaceId);
        }

        if (! Realtime::broadcasting()) {
            return;
        }

        foreach ($events as $event) {
            event($event);
        }
    }

    private function activityFor(int $ticketId, ?int $workspaceId = null): PendingTicketActivity
    {
        $activity = $this->pending[$ticketId] ??= new PendingTicketActivity($ticketId);

        if ($workspaceId !== null) {
            $activity->workspaceId ??= $workspaceId;

            // Drop cached figures on every write, so a redirect or a later
            // read in this same request already sees the change. One small
            // cache write; cheaper than recomputing stale figures.
            $this->cache->flush($workspaceId);
        }

        if (! $this->scheduled) {
            $this->scheduled = true;
            $this->captureContext();
            defer(fn () => $this->flush(), 'ticket-activity', always: true);
        }

        return $activity;
    }

    /** Who made the change, and which browser connection to leave out of the broadcast. */
    private function captureContext(): void
    {
        $user = auth()->user();
        $this->actor = $user instanceof User ? ['id' => (int) $user->id, 'name' => $user->name] : null;

        $socket = request()->header('X-Socket-ID');
        $this->socket = is_string($socket) && preg_match('/^\d+\.\d+$/', $socket) ? $socket : null;
    }

    /** @return array{team_id: int|null, assignee_id: int|null} */
    private function placementOf(Ticket $ticket): array
    {
        return ['team_id' => self::id($ticket->team_id), 'assignee_id' => self::id($ticket->assignee_id)];
    }

    /** @return array{workspace_id: int, number: int, subject: string, status: string, priority: string, team_id: int|null, assignee_id: int|null} */
    private function stateOf(Ticket $ticket): array
    {
        return [
            'workspace_id' => (int) $ticket->workspace_id,
            'number' => (int) $ticket->number,
            'subject' => (string) $ticket->subject,
            'status' => $ticket->status?->value ?? (string) $ticket->getRawOriginal('status'),
            'priority' => $ticket->priority?->value ?? (string) $ticket->getRawOriginal('priority'),
            ...$this->placementOf($ticket),
        ];
    }

    private static function id(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }
}
