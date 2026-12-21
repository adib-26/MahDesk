<?php

use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Workspace;
use App\Realtime\TicketChannels;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast channels
|--------------------------------------------------------------------------
| Live ticket activity. App\Realtime\TicketChannels documents what each
| channel carries. Every subscription is re-checked here against the same
| rules as Ticket::scopeVisibleTo(); the channel list a page receives is a
| hint, not a grant.
*/

Broadcast::channel('workspace.{workspace}.tickets', fn (User $user, Workspace $workspace) => TicketChannels::seesWholeWorkspace($user, $workspace));

Broadcast::channel('workspace.{workspace}.teams.{team}.tickets', fn (User $user, Workspace $workspace, Team $team) => TicketChannels::canWatchTeam($user, $workspace, $team));

Broadcast::channel('workspace.{workspace}.teams.{team}.unassigned', fn (User $user, Workspace $workspace, Team $team) => TicketChannels::canWatchUnassigned($user, $workspace, $team));

Broadcast::channel('workspace.{workspace}.agents.{agent}.tickets', fn (User $user, Workspace $workspace, string $agent) => TicketChannels::canWatchAgent($user, $workspace, $agent));

Broadcast::channel('customers.{customer}.tickets', fn (User $user, string $customer) => TicketChannels::canWatchCustomer($user, $customer));

// Presence: who else has this ticket open, and who is typing.
Broadcast::channel('tickets.{ticket}', fn (User $user, Ticket $ticket) => TicketChannels::joinTicket($user, $ticket));
