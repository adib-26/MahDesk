<?php

namespace App\Realtime;

use App\Authorization\RolePermissions;
use App\Enums\MemberRole;
use App\Enums\Permission;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Gate;

/**
 * Channel names for live ticket activity, who may join each one, and which
 * channels hear about a ticket change.
 *
 * Each private channel carries one slice of a workspace that matches a rule in
 * Ticket::scopeVisibleTo(), so members only hear about tickets they can open:
 *
 *   workspace.{w}.tickets               every ticket: owners, admins, platform admins
 *   workspace.{w}.teams.{t}.tickets     tickets in team t: managers on that team
 *   workspace.{w}.teams.{t}.unassigned  unassigned tickets in team t: agents allowed to see them
 *   workspace.{w}.agents.{u}.tickets    tickets assigned to agent u
 *   customers.{u}.tickets               customer-safe activity on u's own tickets
 *   tickets.{id}                        presence: staff who have the ticket open
 */
final class TicketChannels
{
    public static function workspace(int $workspaceId): string
    {
        return "workspace.{$workspaceId}.tickets";
    }

    public static function team(int $workspaceId, int $teamId): string
    {
        return "workspace.{$workspaceId}.teams.{$teamId}.tickets";
    }

    public static function unassigned(int $workspaceId, int $teamId): string
    {
        return "workspace.{$workspaceId}.teams.{$teamId}.unassigned";
    }

    public static function agent(int $workspaceId, int $userId): string
    {
        return "workspace.{$workspaceId}.agents.{$userId}.tickets";
    }

    public static function customer(int $userId): string
    {
        return "customers.{$userId}.tickets";
    }

    public static function presence(int $ticketId): string
    {
        return "tickets.{$ticketId}";
    }

    /**
     * Private channels a staff member listens to on desk pages.
     *
     * @return list<string>
     */
    public static function forMember(User $user, Workspace $workspace): array
    {
        if (self::seesWholeWorkspace($user, $workspace)) {
            return [self::workspace($workspace->id)];
        }

        $role = $workspace->roleOf($user);

        if ($role !== MemberRole::Manager && $role !== MemberRole::Agent) {
            return [];
        }

        $teamIds = $workspace->teamsFor($user)
            ->orderBy('teams.id')
            ->pluck('teams.id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($role === MemberRole::Manager) {
            return array_map(fn (int $teamId) => self::team($workspace->id, $teamId), $teamIds);
        }

        $channels = [self::agent($workspace->id, $user->id)];

        if ($workspace->memberCanViewUnassigned($user)) {
            foreach ($teamIds as $teamId) {
                $channels[] = self::unassigned($workspace->id, $teamId);
            }
        }

        return $channels;
    }

    /**
     * Staff channels that hear about a change. Where the ticket was before the
     * change matters too: a ticket moved to another team or agent has to leave
     * the old queue, not only appear in the new one.
     *
     * @param  array{team_id: int|null, assignee_id: int|null}  $current
     * @param  array{team_id: int|null, assignee_id: int|null}|null  $previous
     * @return list<string>
     */
    public static function forTicketChange(int $workspaceId, array $current, ?array $previous = null): array
    {
        $channels = [self::workspace($workspaceId)];

        foreach (array_filter([$current, $previous]) as $placement) {
            if ($placement['team_id'] !== null) {
                $channels[] = self::team($workspaceId, $placement['team_id']);

                if ($placement['assignee_id'] === null) {
                    $channels[] = self::unassigned($workspaceId, $placement['team_id']);
                }
            }

            if ($placement['assignee_id'] !== null) {
                $channels[] = self::agent($workspaceId, $placement['assignee_id']);
            }
        }

        return array_values(array_unique($channels));
    }

    public static function seesWholeWorkspace(User $user, Workspace $workspace): bool
    {
        return $user->isSuperAdmin()
            || RolePermissions::allows($workspace->roleOf($user), Permission::ViewAllTickets);
    }

    public static function canWatchTeam(User $user, Workspace $workspace, Team $team): bool
    {
        if ((int) $team->workspace_id !== (int) $workspace->id) {
            return false;
        }

        return self::seesWholeWorkspace($user, $workspace)
            || ($workspace->roleOf($user) === MemberRole::Manager && $team->hasMember($user));
    }

    public static function canWatchUnassigned(User $user, Workspace $workspace, Team $team): bool
    {
        if (self::canWatchTeam($user, $workspace, $team)) {
            return true;
        }

        return (int) $team->workspace_id === (int) $workspace->id
            && $workspace->roleOf($user) === MemberRole::Agent
            && $team->hasMember($user)
            && $workspace->memberCanViewUnassigned($user);
    }

    public static function canWatchAgent(User $user, Workspace $workspace, string $agentId): bool
    {
        return ctype_digit($agentId)
            && (int) $agentId === (int) $user->id
            && $workspace->roleOf($user) === MemberRole::Agent;
    }

    public static function canWatchCustomer(User $user, string $customerId): bool
    {
        return ctype_digit($customerId) && (int) $customerId === (int) $user->id;
    }

    /**
     * Presence on an open ticket, for staff who may view it. Customers can view
     * their own tickets but never join: the channel shows staff names and
     * carries their typing notices.
     *
     * @return array{id: int, name: string}|false
     */
    public static function joinTicket(User $user, Ticket $ticket): array|false
    {
        $isStaff = $user->isSuperAdmin()
            || RolePermissions::allows($ticket->workspace->roleOf($user), Permission::AccessDesk);

        if (! $isStaff || Gate::forUser($user)->denies('view', $ticket)) {
            return false;
        }

        return ['id' => (int) $user->id, 'name' => $user->name];
    }
}
