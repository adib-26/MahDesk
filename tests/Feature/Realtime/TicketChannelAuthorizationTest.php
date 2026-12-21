<?php

namespace Tests\Feature\Realtime;

use App\Enums\MemberRole;
use App\Events\CustomerTicketActivity;
use App\Events\TicketActivity;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Workspace;
use App\Realtime\TicketChannels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class TicketChannelAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private Team $support;

    private Team $billing;

    protected function setUp(): void
    {
        parent::setUp();

        // Channel callbacks are registered on the broadcaster that exists at
        // boot (null in tests). Sign subscriptions with Reverb instead.
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);
        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');
        // Tickets created below would otherwise be broadcast to a Reverb server that is not running.
        Event::fake([TicketActivity::class, CustomerTicketActivity::class]);

        $this->workspace = Workspace::create(['name' => 'Acme', 'slug' => 'acme']);
        $this->support = $this->workspace->teams()->create(['name' => 'Support']);
        $this->billing = $this->workspace->teams()->create(['name' => 'Billing']);
    }

    public function test_only_whole_workspace_viewers_join_the_workspace_channel(): void
    {
        $channel = TicketChannels::workspace($this->workspace->id);

        $this->subscribe($this->member(MemberRole::Owner), $channel)->assertOk();
        $this->subscribe($this->member(MemberRole::Admin), $channel)->assertOk();
        $this->subscribe($this->superAdmin(), $channel)->assertOk();
        $this->subscribe($this->member(MemberRole::Manager, [$this->support]), $channel)->assertForbidden();
        $this->subscribe($this->member(MemberRole::Agent, [$this->support]), $channel)->assertForbidden();
        $this->subscribe($this->member(MemberRole::Customer), $channel)->assertForbidden();
        $this->subscribe(User::factory()->create(), $channel)->assertForbidden();
    }

    public function test_managers_join_only_their_own_team_channels(): void
    {
        $manager = $this->member(MemberRole::Manager, [$this->support]);

        $this->subscribe($manager, TicketChannels::team($this->workspace->id, $this->support->id))->assertOk();
        $this->subscribe($manager, TicketChannels::team($this->workspace->id, $this->billing->id))->assertForbidden();

        // A team from another workspace, addressed through this workspace.
        $other = Workspace::create(['name' => 'Other', 'slug' => 'other']);
        $foreign = $other->teams()->create(['name' => 'Foreign']);
        $foreign->members()->attach($manager);
        $this->subscribe($manager, TicketChannels::team($this->workspace->id, $foreign->id))->assertForbidden();
    }

    public function test_agents_never_join_a_whole_team_channel(): void
    {
        $agent = $this->member(MemberRole::Agent, [$this->support], canViewUnassigned: true);

        $this->subscribe($agent, TicketChannels::team($this->workspace->id, $this->support->id))->assertForbidden();
    }

    public function test_unassigned_queue_follows_the_agents_membership_setting(): void
    {
        $channel = TicketChannels::unassigned($this->workspace->id, $this->support->id);

        $this->subscribe($this->member(MemberRole::Agent, [$this->support], canViewUnassigned: true), $channel)->assertOk();
        $this->subscribe($this->member(MemberRole::Agent, [$this->support], canViewUnassigned: false), $channel)->assertForbidden();
        $this->subscribe($this->member(MemberRole::Agent, [$this->billing], canViewUnassigned: true), $channel)->assertForbidden();
        $this->subscribe($this->member(MemberRole::Manager, [$this->support]), $channel)->assertOk();
    }

    public function test_agents_join_only_their_own_assignment_channel(): void
    {
        $agent = $this->member(MemberRole::Agent, [$this->support]);
        $colleague = $this->member(MemberRole::Agent, [$this->support]);

        $this->subscribe($agent, TicketChannels::agent($this->workspace->id, $agent->id))->assertOk();
        $this->subscribe($agent, TicketChannels::agent($this->workspace->id, $colleague->id))->assertForbidden();
        $this->subscribe($agent, "workspace.{$this->workspace->id}.agents.abc.tickets")->assertForbidden();
    }

    public function test_customers_join_only_their_own_portal_channel(): void
    {
        $customer = $this->member(MemberRole::Customer);
        $other = $this->member(MemberRole::Customer);

        $this->subscribe($customer, TicketChannels::customer($customer->id))->assertOk();
        $this->subscribe($customer, TicketChannels::customer($other->id))->assertForbidden();
    }

    public function test_ticket_presence_is_for_staff_who_can_open_the_ticket(): void
    {
        $customer = $this->member(MemberRole::Customer);
        $contact = $this->workspace->contacts()->create(['name' => 'Sofia', 'email' => 'sofia@example.com', 'user_id' => $customer->id]);
        $assignee = $this->member(MemberRole::Agent, [$this->support]);
        $bystander = $this->member(MemberRole::Agent, [$this->support]);
        $ticket = $this->ticket(['contact_id' => $contact->id, 'team_id' => $this->support->id, 'assignee_id' => $assignee->id]);
        $channel = 'presence-'.TicketChannels::presence($ticket->id);

        $response = $this->subscribe($assignee, $channel)->assertOk();
        $this->assertSame(
            ['user_id' => (string) $assignee->id, 'user_info' => ['id' => $assignee->id, 'name' => $assignee->name]],
            json_decode($response->json('channel_data'), true),
        );

        $this->subscribe($this->member(MemberRole::Owner), $channel)->assertOk();
        $this->subscribe($bystander, $channel)->assertForbidden();
        // The customer may view the ticket, but presence shows staff names and typing.
        $this->subscribe($customer, $channel)->assertForbidden();
    }

    public function test_desk_pages_list_the_channels_that_match_the_members_queue(): void
    {
        $owner = $this->member(MemberRole::Owner);
        $manager = $this->member(MemberRole::Manager, [$this->support, $this->billing]);
        $agent = $this->member(MemberRole::Agent, [$this->support], canViewUnassigned: true);
        $lockedAgent = $this->member(MemberRole::Agent, [$this->support]);
        $w = $this->workspace->id;

        $this->assertSame(["workspace.{$w}.tickets"], TicketChannels::forMember($owner, $this->workspace));
        $this->assertSame(
            ["workspace.{$w}.teams.{$this->support->id}.tickets", "workspace.{$w}.teams.{$this->billing->id}.tickets"],
            TicketChannels::forMember($manager, $this->workspace),
        );
        $this->assertSame(
            ["workspace.{$w}.agents.{$agent->id}.tickets", "workspace.{$w}.teams.{$this->support->id}.unassigned"],
            TicketChannels::forMember($agent, $this->workspace),
        );
        $this->assertSame(["workspace.{$w}.agents.{$lockedAgent->id}.tickets"], TicketChannels::forMember($lockedAgent, $this->workspace));

        $this->actingAs($agent)
            ->get("/w/{$this->workspace->slug}/tickets", $this->inertiaHeaders())
            ->assertOk()
            ->assertJsonPath('props.ticketChannels', TicketChannels::forMember($agent, $this->workspace))
            ->assertJsonPath('props.realtime.key', 'test-key')
            ->assertJsonPath('props.realtime.portalChannel', "customers.{$agent->id}.tickets");
    }

    public function test_a_change_reaches_the_old_and_the_new_queue(): void
    {
        $w = $this->workspace->id;

        $channels = TicketChannels::forTicketChange(
            $w,
            ['team_id' => $this->billing->id, 'assignee_id' => null],
            ['team_id' => $this->support->id, 'assignee_id' => 7],
        );

        $this->assertEqualsCanonicalizing([
            "workspace.{$w}.tickets",
            "workspace.{$w}.teams.{$this->billing->id}.tickets",
            "workspace.{$w}.teams.{$this->billing->id}.unassigned",
            "workspace.{$w}.teams.{$this->support->id}.tickets",
            "workspace.{$w}.agents.7.tickets",
        ], $channels);
    }

    public function test_guests_cannot_sign_subscriptions(): void
    {
        $this->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-'.TicketChannels::workspace($this->workspace->id),
        ])->assertUnauthorized();
    }

    private function subscribe(User $user, string $channel)
    {
        $name = str_starts_with($channel, 'presence-') ? $channel : 'private-'.$channel;

        return $this->actingAs($user)->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => $name,
        ]);
    }

    /** @param  list<Team>  $teams */
    private function member(MemberRole $role, array $teams = [], bool $canViewUnassigned = false): User
    {
        $user = User::factory()->create();
        $this->workspace->members()->attach($user, ['role' => $role->value, 'can_view_unassigned' => $canViewUnassigned]);

        foreach ($teams as $team) {
            $team->members()->attach($user);
        }

        return $user;
    }

    private function superAdmin(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['is_super_admin' => true])->save();

        return $user;
    }

    private function ticket(array $attributes): Ticket
    {
        return $this->workspace->tickets()->create([
            'number' => (int) $this->workspace->tickets()->max('number') + 1,
            'subject' => 'Printer offline',
            ...$attributes,
        ]);
    }

    /** @return array<string, string> */
    private function inertiaHeaders(): array
    {
        return [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => hash_file('xxh128', public_path('build/manifest.json')),
        ];
    }
}
