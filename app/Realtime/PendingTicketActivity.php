<?php

namespace App\Realtime;

/**
 * What happened to one ticket during a request, queued job or command.
 */
final class PendingTicketActivity
{
    /** Ticket attributes that do not change what anyone sees. */
    private const IGNORED_ATTRIBUTES = ['created_at', 'updated_at', 'reply_token'];

    /** Ticket attributes the customer portal shows. */
    private const CUSTOMER_VISIBLE_ATTRIBUTES = ['status', 'priority', 'subject', 'satisfaction_rating'];

    public ?int $workspaceId = null;

    public bool $created = false;

    public bool $deleted = false;

    public bool $customerReplied = false;

    public bool $staffReplied = false;

    public bool $noteAdded = false;

    /** @var array<string, true> */
    private array $changes = [];

    /**
     * Team and assignee before this unit of work started. Null for a new ticket.
     *
     * @var array{team_id: int|null, assignee_id: int|null}|null
     */
    public ?array $previous = null;

    public bool $previousKnown = false;

    /**
     * Captured when the ticket is deleted, because the row is gone by the time
     * the activity is broadcast.
     *
     * @var array{workspace_id: int, number: int, subject: string, status: string, priority: string, team_id: int|null, assignee_id: int|null, customer_user_id: int|null}|null
     */
    public ?array $deletedState = null;

    public function __construct(public readonly int $ticketId) {}

    /** @param  array{team_id: int|null, assignee_id: int|null}|null  $placement */
    public function rememberPrevious(?array $placement): void
    {
        if (! $this->previousKnown) {
            $this->previous = $placement;
            $this->previousKnown = true;
        }
    }

    /** @param  iterable<string>  $attributes */
    public function addChanges(iterable $attributes): void
    {
        foreach ($attributes as $attribute) {
            if (! in_array($attribute, self::IGNORED_ATTRIBUTES, true)) {
                $this->changes[$attribute] = true;
            }
        }
    }

    /** @return list<string> */
    public function changes(): array
    {
        return array_keys($this->changes);
    }

    /** @return list<string> the changed attributes the customer portal shows */
    public function customerVisibleChanges(): array
    {
        return array_values(array_intersect($this->changes(), self::CUSTOMER_VISIBLE_ATTRIBUTES));
    }

    /**
     * Customers hear about public replies and the fields their portal shows.
     * Internal notes, assignment and tags stay private.
     */
    public function isVisibleToCustomer(): bool
    {
        return $this->created
            || $this->deleted
            || $this->customerReplied
            || $this->staffReplied
            || $this->customerVisibleChanges() !== [];
    }
}
