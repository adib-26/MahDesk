<?php

namespace Tests\Feature;

use App\Enums\MemberRole;
use App\Models\InboundEmail;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class QualityFollowUpTest extends TestCase
{
    use RefreshDatabase;

    public function test_array_search_query_does_not_crash_the_ticket_queue(): void
    {
        $owner = User::factory()->create();
        $workspace = $this->workspace();
        $workspace->members()->attach($owner->id, ['role' => MemberRole::Owner->value]);

        $this->actingAs($owner)
            ->get('/w/'.$workspace->slug.'/tickets?q[]=scan&status[]=open')
            ->assertOk();
    }

    public function test_agent_inbox_hides_other_agents_mail_and_raw_html(): void
    {
        $agent = User::factory()->create();
        $other = User::factory()->create();
        $workspace = $this->workspace();
        $workspace->members()->attach($agent->id, ['role' => MemberRole::Agent->value]);
        $workspace->members()->attach($other->id, ['role' => MemberRole::Agent->value]);
        $contact = $workspace->contacts()->create([
            'name' => 'Sofia',
            'email' => 'sofia@northline.com',
        ]);
        $mine = $workspace->tickets()->create([
            'number' => 1,
            'subject' => 'Mine',
            'contact_id' => $contact->id,
            'assignee_id' => $agent->id,
        ]);
        $theirs = $workspace->tickets()->create([
            'number' => 2,
            'subject' => 'Theirs',
            'contact_id' => $contact->id,
            'assignee_id' => $other->id,
        ]);
        $this->email($workspace->id, $mine->id, 'Scanner arrived', '<script>alert(1)</script>');
        $this->email($workspace->id, $theirs->id, 'Payroll spreadsheet', 'secret payroll');

        $this->actingAs($agent)
            ->get('/w/'.$workspace->slug.'/emails')
            ->assertOk()
            ->assertSee('Scanner arrived')
            ->assertDontSee('Payroll spreadsheet')
            ->assertDontSee('<script>alert(1)</script>');
    }

    public function test_inbound_webhook_rejects_a_json_array_and_counts_addresses(): void
    {
        config([
            'services.inbound_email.secret' => 's3cret',
            'services.inbound_email.max_recipients' => 2,
        ]);

        $this->call('POST', '/api/v1/inbound/email/postmark', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_INBOUND_SECRET' => 's3cret',
        ], '[1,2]')->assertStatus(422);

        $this->postJson('/api/v1/inbound/email/postmark', [
            'To' => 'a@example.com, b@example.com, c@example.com',
        ], ['X-Inbound-Secret' => 's3cret'])->assertStatus(422)
            ->assertJsonPath('message', 'Inbound email has too many recipients.');
    }

    private function workspace(): Workspace
    {
        return Workspace::create([
            'name' => 'Northwind',
            'slug' => 'northwind-'.Str::random(8),
        ]);
    }

    private function email(int $workspaceId, int $ticketId, string $subject, string $html): void
    {
        InboundEmail::create([
            'provider' => 'postmark',
            'message_id' => (string) Str::uuid(),
            'workspace_id' => $workspaceId,
            'ticket_id' => $ticketId,
            'from_email' => 'sofia@northline.com',
            'subject' => $subject,
            'status' => InboundEmail::STATUS_REPLIED,
            'payload' => ['html' => $html],
        ]);
    }
}
