<?php

namespace Tests\Feature;

use App\Enums\MemberRole;
use App\Enums\TicketStatus;
use App\Http\Resources\V1\CustomerResource;
use App\Models\Contact;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\AgentRepliedNotification;
use App\Services\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuditFixFirstTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_links_a_contact_only_after_the_email_is_verified(): void
    {
        $workspace = $this->workspace('Northwind');
        $contact = $workspace->contacts()->create([
            'name' => 'Sofia',
            'email' => 'sofia@northline.com',
        ]);

        $this->post('/register', [
            'name' => 'Sofia',
            'email' => 'sofia@northline.com',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])->assertRedirect(route('verification.notice', absolute: false));

        $this->assertNull($contact->fresh()->user_id);
        $this->assertFalse($workspace->members()->where('email', 'sofia@northline.com')->exists());

        $user = User::query()->where('email', 'sofia@northline.com')->firstOrFail();
        $user->markEmailAsVerified();

        $this->assertSame($user->id, $contact->fresh()->user_id);
        $this->assertSame(
            MemberRole::Customer->value,
            $workspace->members()->whereKey($user->id)->first()->pivot->role,
        );
    }

    public function test_changing_email_detaches_the_old_contacts(): void
    {
        $user = User::factory()->create(['email' => 'sofia@northline.com']);
        $workspace = $this->workspace('Northwind');
        $workspace->members()->attach($user->id, ['role' => MemberRole::Customer->value]);
        $contact = $workspace->contacts()->create([
            'name' => 'Sofia',
            'email' => 'sofia@northline.com',
            'user_id' => $user->id,
        ]);

        $this->actingAs($user)->patch('/settings/profile', [
            'name' => $user->name,
            'email' => 'sofia@other.test',
            'current_password' => 'password',
        ])->assertRedirect('/settings/profile');

        $this->assertNull($contact->fresh()->user_id);
        $this->assertFalse($workspace->members()->whereKey($user->id)->exists());
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_manager_cannot_delete_a_contact_that_has_tickets(): void
    {
        $manager = User::factory()->create();
        $admin = User::factory()->create();
        $workspace = $this->workspace('Northwind');
        $workspace->members()->attach($manager->id, ['role' => MemberRole::Manager->value]);
        $workspace->members()->attach($admin->id, ['role' => MemberRole::Admin->value]);
        $contact = $workspace->contacts()->create([
            'name' => 'Sofia',
            'email' => 'sofia@northline.com',
        ]);
        $workspace->tickets()->create([
            'number' => 1,
            'subject' => 'Where is my order',
            'contact_id' => $contact->id,
        ]);

        $this->actingAs($manager)
            ->delete(route('desk.contacts.destroy', [$workspace, $contact]))
            ->assertForbidden();
        $this->assertNotNull(Contact::query()->find($contact->id));

        $empty = $workspace->contacts()->create([
            'name' => 'No tickets',
            'email' => 'empty@northline.com',
        ]);
        $this->actingAs($manager)
            ->delete(route('desk.contacts.destroy', [$workspace, $empty]))
            ->assertRedirect();
        $this->assertNull(Contact::query()->find($empty->id));

        $this->actingAs($admin)
            ->delete(route('desk.contacts.destroy', [$workspace, $contact]))
            ->assertRedirect();
        $this->assertNull(Contact::query()->find($contact->id));
    }

    public function test_customer_api_hides_staff_notes(): void
    {
        $customer = User::factory()->create();
        $agent = User::factory()->create();
        $workspace = $this->workspace('Northwind');
        $workspace->members()->attach($customer->id, ['role' => MemberRole::Customer->value]);
        $workspace->members()->attach($agent->id, ['role' => MemberRole::Agent->value]);
        $contact = $workspace->contacts()->create([
            'name' => 'Sofia',
            'email' => $customer->email,
            'user_id' => $customer->id,
            'notes' => 'Staff only: prefers email',
        ]);

        $customerRequest = request()->duplicate();
        $customerRequest->setUserResolver(fn () => $customer);
        $agentRequest = request()->duplicate();
        $agentRequest->setUserResolver(fn () => $agent);

        $customerPayload = CustomerResource::make($contact)->resolve($customerRequest);
        $agentPayload = CustomerResource::make($contact)->resolve($agentRequest);

        $this->assertArrayNotHasKey('notes', $customerPayload);
        $this->assertSame('Staff only: prefers email', $agentPayload['notes']);
    }

    public function test_agent_reply_is_emailed_to_the_customer(): void
    {
        Notification::fake();

        $agent = User::factory()->create();
        $workspace = $this->workspace('Northwind');
        $workspace->members()->attach($agent->id, ['role' => MemberRole::Agent->value]);
        $contact = $workspace->contacts()->create([
            'name' => 'Sofia',
            'email' => 'sofia@northline.com',
        ]);
        $ticket = $workspace->tickets()->create([
            'number' => 4,
            'subject' => 'Broken scanner',
            'contact_id' => $contact->id,
        ]);

        $message = app(TicketService::class)->addMessage($agent, $ticket, 'reply', 'The replacement shipped today.');

        $this->assertNotNull($message->fresh()->message_id);
        Notification::assertSentOnDemand(AgentRepliedNotification::class);
    }

    public function test_portal_reply_reopens_a_resolved_ticket(): void
    {
        $customer = User::factory()->create();
        $workspace = $this->workspace('Northwind');
        $workspace->members()->attach($customer->id, ['role' => MemberRole::Customer->value]);
        $contact = $workspace->contacts()->create([
            'name' => $customer->name,
            'email' => $customer->email,
            'user_id' => $customer->id,
        ]);
        $ticket = $workspace->tickets()->create([
            'number' => 8,
            'subject' => 'Resolved request',
            'status' => TicketStatus::Resolved,
            'resolved_at' => now(),
            'contact_id' => $contact->id,
        ]);

        $this->actingAs($customer)
            ->post("/customer/tickets/{$ticket->id}/messages", ['body' => 'It broke again'])
            ->assertRedirect();

        $fresh = $ticket->fresh();
        $this->assertSame(TicketStatus::Open, $fresh->status);
        $this->assertNull($fresh->resolved_at);
    }

    private function workspace(string $name): Workspace
    {
        return Workspace::create([
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(8),
        ]);
    }
}
