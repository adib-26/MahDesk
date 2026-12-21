<?php

namespace Tests\Feature\Realtime;

use App\Enums\MemberRole;
use App\Enums\TicketStatus;
use App\Events\CustomerTicketActivity;
use App\Events\TicketActivity;
use App\Models\Contact;
use App\Models\Team;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Workspace;
use App\Realtime\TicketActivityRecorder;
use App\Realtime\TicketChannels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TicketActivityBroadcastTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private Team $team;

    private User $agent;

    private User $customer;

    private Contact $contact;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();

        // "log" counts as broadcasting without a WebSocket server.
        config(['broadcasting.default' => 'log']);
        Notification::fake();
        Event::fake([TicketActivity::class, CustomerTicketActivity::class]);

        $this->workspace = Workspace::create(['name' => 'Acme', 'slug' => 'acme']);
        $this->team = $this->workspace->teams()->create(['name' => 'Support']);
        $this->agent = $this->member(MemberRole::Agent);
        $this->team->members()->attach($this->agent);
        $this->customer = $this->member(MemberRole::Customer);
        $this->contact = $this->workspace->contacts()->create([
            'name' => 'Sofia Nguyen',
            'email' => 'sofia@example.com',
            'user_id' => $this->customer->id,
        ]);
        $this->ticket = $this->workspace->tickets()->create([
            'number' => 1,
            'subject' => 'Scanner offline',
            'contact_id' => $this->contact->id,
            'team_id' => $this->team->id,
            'assignee_id' => $this->agent->id,
        ]);

        // Ignore the setup writes above.
        app(TicketActivityRecorder::class)->flush();
        Event::fake([TicketActivity::class, CustomerTicketActivity::class]);
    }

    public function test_a_reply_with_a_status_change_is_one_event_per_audience(): void
    {
        $this->actingAs($this->agent)
            ->withHeader('X-Socket-ID', '1234.5678')
            ->post($this->deskUrl('/messages'), ['kind' => 'reply', 'body' => 'A replacement is on its way.', 'status' => 'pending'])
            ->assertSessionHasNoErrors();

        // The message, the touch, the status change and the first-response
        // timestamp are several saves, but each audience gets one event.
        Event::assertDispatchedTimes(TicketActivity::class, 1);
        Event::assertDispatchedTimes(CustomerTicketActivity::class, 1);

        Event::assertDispatched(TicketActivity::class, function (TicketActivity $event) {
            $w = $this->workspace->id;

            $this->assertEqualsCanonicalizing([
                "workspace.{$w}.tickets",
                "workspace.{$w}.teams.{$this->team->id}.tickets",
                "workspace.{$w}.agents.{$this->agent->id}.tickets",
            ], $event->channels);
            $this->assertSame('1234.5678', $event->socket, 'The tab that made the change is left out.');
            $this->assertSame('updated', $event->payload['action']);
            $this->assertTrue($event->payload['staff_replied']);
            $this->assertFalse($event->payload['customer_replied']);
            $this->assertContains('status', $event->payload['changes']);
            $this->assertNotContains('updated_at', $event->payload['changes']);
            $this->assertSame('pending', $event->payload['status']);
            $this->assertSame(['id' => $this->agent->id, 'name' => $this->agent->name], $event->payload['actor']);

            return true;
        });

        Event::assertDispatched(CustomerTicketActivity::class, function (CustomerTicketActivity $event) {
            $this->assertSame(['private-'.TicketChannels::customer($this->customer->id)], array_map(fn ($channel) => $channel->name, $event->broadcastOn()));
            $this->assertTrue($event->payload['support_replied']);
            $this->assertSame(['status'], $event->payload['changes']);
            // Customer-safe: no staff names, team or assignee.
            $this->assertSame(
                ['id', 'number', 'subject', 'action', 'changes', 'status', 'priority', 'support_replied', 'at'],
                array_keys($event->payload),
            );

            return true;
        });
    }

    public function test_an_internal_note_never_reaches_the_customer(): void
    {
        $this->actingAs($this->agent)
            ->post($this->deskUrl('/messages'), ['kind' => 'note', 'body' => 'Customer is on the old firmware.'])
            ->assertSessionHasNoErrors();

        Event::assertDispatched(TicketActivity::class, fn (TicketActivity $event) => $event->payload['note_added'] === true);
        Event::assertNotDispatched(CustomerTicketActivity::class);
    }

    public function test_reassignment_updates_both_agents_and_skips_the_customer(): void
    {
        $other = $this->member(MemberRole::Agent);
        $this->team->members()->attach($other);
        $admin = $this->member(MemberRole::Admin);

        $this->actingAs($admin)
            ->patch($this->deskUrl(), ['assignee_id' => $other->id])
            ->assertSessionHasNoErrors();

        Event::assertNotDispatched(CustomerTicketActivity::class);
        Event::assertDispatched(TicketActivity::class, function (TicketActivity $event) use ($other) {
            $w = $this->workspace->id;

            // Both agents' queues update: one gains the ticket, one loses it.
            $this->assertContains("workspace.{$w}.agents.{$this->agent->id}.tickets", $event->channels);
            $this->assertContains("workspace.{$w}.agents.{$other->id}.tickets", $event->channels);
            $this->assertSame($this->agent->id, $event->payload['previous_assignee_id']);
            $this->assertSame($other->id, $event->payload['assignee_id']);
            $this->assertNull($event->socket);

            return true;
        });
    }

    public function test_unassigning_puts_the_ticket_on_the_teams_unassigned_channel(): void
    {
        $this->actingAs($this->member(MemberRole::Admin))
            ->patch($this->deskUrl(), ['assignee_id' => null])
            ->assertSessionHasNoErrors();

        Event::assertDispatched(TicketActivity::class, fn (TicketActivity $event) => in_array(
            TicketChannels::unassigned($this->workspace->id, $this->team->id),
            $event->channels,
            true,
        ));
    }

    public function test_a_customer_portal_reply_reaches_staff_and_reopens_the_ticket(): void
    {
        $this->ticket->forceFill(['status' => TicketStatus::Resolved, 'resolved_at' => now()])->save();
        app(TicketActivityRecorder::class)->flush();
        Event::fake([TicketActivity::class, CustomerTicketActivity::class]);

        $this->actingAs($this->customer)
            ->post("/customer/tickets/{$this->ticket->id}/messages", ['body' => 'It broke again.'])
            ->assertSessionHasNoErrors();

        Event::assertDispatched(TicketActivity::class, function (TicketActivity $event) {
            return $event->payload['customer_replied'] === true
                && $event->payload['status'] === 'open'
                && $event->payload['actor']['id'] === $this->customer->id;
        });
        Event::assertDispatched(CustomerTicketActivity::class, fn (CustomerTicketActivity $event) => $event->payload['support_replied'] === false);
    }

    public function test_deleting_a_contact_reports_its_cascaded_tickets(): void
    {
        $owner = $this->member(MemberRole::Owner);

        $this->actingAs($owner)
            ->delete("/w/{$this->workspace->slug}/contacts/{$this->contact->id}")
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('tickets', ['id' => $this->ticket->id]);
        Event::assertDispatched(TicketActivity::class, fn (TicketActivity $event) => $event->ticketId === $this->ticket->id
            && $event->payload['action'] === 'deleted'
            && in_array(TicketChannels::agent($this->workspace->id, $this->agent->id), $event->channels, true));
        Event::assertDispatched(CustomerTicketActivity::class, fn (CustomerTicketActivity $event) => $event->payload['action'] === 'deleted');
    }

    public function test_removing_a_member_returns_their_tickets_to_the_unassigned_queue_live(): void
    {
        $this->actingAs($this->member(MemberRole::Owner))
            ->delete("/w/{$this->workspace->slug}/settings/members/{$this->agent->id}")
            ->assertSessionHasNoErrors();

        $this->assertNull($this->ticket->fresh()->assignee_id);
        Event::assertDispatched(TicketActivity::class, fn (TicketActivity $event) => $event->payload['changes'] === ['assignee_id']
            && in_array(TicketChannels::unassigned($this->workspace->id, $this->team->id), $event->channels, true));
    }

    public function test_a_malformed_socket_header_is_ignored(): void
    {
        $this->actingAs($this->agent)
            ->withHeader('X-Socket-ID', 'not-a-socket')
            ->post($this->deskUrl('/messages'), ['kind' => 'note', 'body' => 'Checking firmware.'])
            ->assertSessionHasNoErrors();

        Event::assertDispatched(TicketActivity::class, fn (TicketActivity $event) => $event->socket === null);
    }

    public function test_nothing_is_broadcast_when_broadcasting_is_off(): void
    {
        config(['broadcasting.default' => 'null']);

        $this->actingAs($this->agent)
            ->post($this->deskUrl('/messages'), ['kind' => 'note', 'body' => 'Quiet note.'])
            ->assertSessionHasNoErrors();

        Event::assertNotDispatched(TicketActivity::class);
    }

    public function test_broadcasts_use_the_realtime_queue(): void
    {
        $event = new TicketActivity(['workspace.1.tickets'], 5, ['id' => 5]);

        $this->assertSame('realtime', $event->broadcastQueue());
        $this->assertSame('ticket.activity', $event->broadcastAs());
        $this->assertSame('portal.ticket.activity', (new CustomerTicketActivity(9, []))->broadcastAs());
    }

    private function deskUrl(string $suffix = ''): string
    {
        return "/w/{$this->workspace->slug}/tickets/{$this->ticket->id}{$suffix}";
    }

    private function member(MemberRole $role): User
    {
        $user = User::factory()->create();
        $this->workspace->members()->attach($user, ['role' => $role->value]);

        return $user;
    }
}
