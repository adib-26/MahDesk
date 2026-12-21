<?php

namespace Tests\Feature\Caching;

use App\Enums\MemberRole;
use App\Models\Contact;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AnalyticsService;
use App\Support\WorkspaceCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AnalyticsCacheTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private Team $team;

    private Contact $contact;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Workspace::create(['name' => 'Acme', 'slug' => 'acme']);
        $this->team = $this->workspace->teams()->create(['name' => 'Support']);
        $this->contact = $this->workspace->contacts()->create(['name' => 'Sofia', 'email' => 'sofia@example.com']);
    }

    public function test_figures_are_served_from_cache_until_a_ticket_changes(): void
    {
        $owner = $this->member(MemberRole::Owner);
        $this->createTicket();

        $this->assertSame(1, $this->totalFor($owner));

        // A write that bypasses Eloquent is invisible to the cache, which
        // proves the second read came from it.
        $this->insertTicketQuietly();
        $this->assertSame(1, $this->totalFor($owner));

        // Any Eloquent ticket write flushes the workspace's entries.
        $this->createTicket();
        $this->assertSame(3, $this->totalFor($owner));
    }

    public function test_organization_admins_share_one_entry(): void
    {
        $owner = $this->member(MemberRole::Owner);
        $admin = $this->member(MemberRole::Admin);
        $this->createTicket();

        $this->assertSame(1, $this->totalFor($owner));
        $this->insertTicketQuietly();

        $this->assertSame(1, $this->totalFor($admin), 'The admin read the entry the owner cached.');
    }

    public function test_entries_never_cross_visibility_scopes(): void
    {
        $owner = $this->member(MemberRole::Owner);
        $agent = $this->member(MemberRole::Agent);
        $this->team->members()->attach($agent);
        $this->createTicket(['assignee_id' => $agent->id]);
        $this->createTicket();

        $this->assertSame(2, $this->totalFor($owner));
        $this->assertSame(1, $this->totalFor($agent), 'The agent only counts the ticket assigned to them.');
    }

    public function test_a_scope_change_is_never_served_from_the_old_entry(): void
    {
        $agent = $this->member(MemberRole::Agent);
        $this->team->members()->attach($agent);
        $this->createTicket();

        $this->assertSame(0, $this->totalFor($agent));

        // Allowed to see the team's unassigned tickets: a different cache key.
        $this->workspace->members()->updateExistingPivot($agent->id, ['can_view_unassigned' => true]);
        $this->assertSame(1, $this->totalFor($agent->fresh(), $this->workspace->fresh()));
    }

    public function test_flush_only_affects_its_own_workspace(): void
    {
        $cache = app(WorkspaceCache::class);
        $calls = 0;
        $compute = function () use (&$calls) {
            return ++$calls;
        };

        $this->assertSame(1, $cache->remember(1, 'figures', [30, 120], $compute));
        $this->assertSame(2, $cache->remember(2, 'figures', [30, 120], $compute));

        $cache->flush(2);

        $this->assertSame(1, $cache->remember(1, 'figures', [30, 120], $compute));
        $this->assertSame(3, $cache->remember(2, 'figures', [30, 120], $compute));
    }

    private function totalFor(User $user, ?Workspace $workspace = null): int
    {
        return app(AnalyticsService::class)->forWorkspace($workspace ?? $this->workspace->fresh(), $user)['kpis']['totalTickets'];
    }

    private function member(MemberRole $role): User
    {
        $user = User::factory()->create();
        $this->workspace->members()->attach($user, ['role' => $role->value]);

        return $user;
    }

    private function createTicket(array $attributes = []): void
    {
        $this->workspace->tickets()->create([
            'number' => (int) DB::table('tickets')->max('number') + 1,
            'subject' => 'Scanner offline',
            'contact_id' => $this->contact->id,
            'team_id' => $this->team->id,
            ...$attributes,
        ]);
    }

    private function insertTicketQuietly(): void
    {
        DB::table('tickets')->insert([
            'workspace_id' => $this->workspace->id,
            'number' => (int) DB::table('tickets')->max('number') + 1,
            'subject' => 'Inserted without model events',
            'contact_id' => $this->contact->id,
            'team_id' => $this->team->id,
            'reply_token' => 'quiet',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
