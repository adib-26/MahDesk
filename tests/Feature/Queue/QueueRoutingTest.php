<?php

namespace Tests\Feature\Queue;

use App\Enums\MemberRole;
use App\Enums\QueueName;
use App\Jobs\ProcessInboundEmail;
use App\Jobs\RunWorkspaceEscalations;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Notifications\AgentRepliedNotification;
use App\Notifications\WorkspaceInvitationNotification;
use App\Services\AutomationEngine;
use App\Services\EscalationRunner;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class QueueRoutingTest extends TestCase
{
    use RefreshDatabase;

    public function test_workers_drain_live_updates_first(): void
    {
        $this->assertSame('realtime,notifications,inbound,automations,default', QueueName::priorityList());
    }

    public function test_a_reply_queues_mail_and_the_live_update_on_separate_queues(): void
    {
        config(['broadcasting.default' => 'log']);
        Queue::fake();

        $workspace = Workspace::create(['name' => 'Acme', 'slug' => 'acme']);
        $agent = User::factory()->create();
        $workspace->members()->attach($agent, ['role' => MemberRole::Agent->value]);
        $contact = $workspace->contacts()->create(['name' => 'Sofia', 'email' => 'sofia@example.com']);
        $ticket = $workspace->tickets()->create(['number' => 1, 'subject' => 'Scanner offline', 'contact_id' => $contact->id, 'assignee_id' => $agent->id]);

        $this->actingAs($agent)
            ->post("/w/acme/tickets/{$ticket->id}/messages", ['kind' => 'reply', 'body' => 'On its way.'])
            ->assertSessionHasNoErrors();

        Queue::assertPushedOn('notifications', SendQueuedNotifications::class, fn ($job) => $job->notification instanceof AgentRepliedNotification);
        Queue::assertPushedOn('realtime', BroadcastEvent::class);
    }

    public function test_inbound_email_is_processed_on_its_own_queue(): void
    {
        Queue::fake();

        ProcessInboundEmail::dispatch(42);

        Queue::assertPushedOn('inbound', ProcessInboundEmail::class);
    }

    public function test_the_scheduler_queues_one_escalation_run_per_workspace_without_piling_up(): void
    {
        Queue::fake();

        $withRules = collect(['acme', 'beta'])->map(function (string $slug) {
            $workspace = Workspace::create(['name' => ucfirst($slug), 'slug' => $slug]);
            $workspace->automationRules()->create([
                'name' => 'Escalate stale tickets',
                'event' => AutomationEngine::EVENT_TICKET_ESCALATION,
                'conditions' => [['field' => 'unresolved_hours', 'operator' => 'greater_than_or_equal', 'value' => '4']],
                'actions' => [['type' => 'escalate_to_manager', 'value' => 'auto']],
                'is_active' => true,
            ]);

            return $workspace;
        });
        Workspace::create(['name' => 'No rules', 'slug' => 'quiet']);

        $this->artisan('desk:run-automations', ['--queue' => true])->assertSuccessful();
        // A minute later the first runs are still pending: nothing new is queued.
        $this->artisan('desk:run-automations', ['--queue' => true])->assertSuccessful();

        Queue::assertPushedTimes(RunWorkspaceEscalations::class, 2);
        foreach ($withRules as $workspace) {
            Queue::assertPushedOn('automations', RunWorkspaceEscalations::class, fn ($job) => $job->workspaceId === $workspace->id);
        }
    }

    public function test_escalation_runs_for_one_workspace_never_overlap(): void
    {
        $workspace = Workspace::create(['name' => 'Acme', 'slug' => 'acme']);
        $lock = Cache::lock("desk:escalations:{$workspace->id}", 60);
        $lock->get();

        $this->assertNull(app(EscalationRunner::class)->run($workspace));

        $lock->release();

        $this->assertSame(['evaluated' => 0, 'triggered' => 0, 'summaries' => []], app(EscalationRunner::class)->run($workspace));
    }

    public function test_the_run_escalations_button_reports_a_run_in_progress(): void
    {
        $workspace = Workspace::create(['name' => 'Acme', 'slug' => 'acme']);
        $owner = User::factory()->create();
        $workspace->members()->attach($owner, ['role' => MemberRole::Owner->value]);
        Cache::lock("desk:escalations:{$workspace->id}", 60)->get();
        // Do not actually wait ten seconds for the lock in a test.
        $this->app->bind(EscalationRunner::class, fn ($app) => new class($app->make(AutomationEngine::class)) extends EscalationRunner
        {
            public function run(Workspace $workspace, int $waitSeconds = 0): ?array
            {
                return parent::run($workspace, 0);
            }
        });

        $this->actingAs($owner)
            ->post('/w/acme/settings/automations/run-escalations')
            ->assertSessionHas('error', 'An escalation run is already in progress for this workspace. Try again in a minute.');
    }

    public function test_invitation_mail_is_queued_encrypted_with_a_working_link(): void
    {
        Queue::fake();

        $workspace = Workspace::create(['name' => 'Acme', 'slug' => 'acme']);
        $invitation = WorkspaceInvitation::issue($workspace, 'new.agent@example.com', MemberRole::Agent);

        Notification::route('mail', $invitation->email)->notify(new WorkspaceInvitationNotification($invitation));

        Queue::assertPushedOn('notifications', SendQueuedNotifications::class, function (SendQueuedNotifications $job) use ($invitation) {
            $mail = $job->notification->toMail(new AnonymousNotifiable);

            // The database keeps only a hash; the queued mail carries the plain token.
            $this->assertStringEndsWith('/invitations/'.$invitation->plainToken, $mail->actionUrl);

            return $job->shouldBeEncrypted === true;
        });
    }
}
