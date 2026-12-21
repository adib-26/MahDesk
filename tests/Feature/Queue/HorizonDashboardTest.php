<?php

namespace Tests\Feature\Queue;

use App\Enums\MemberRole;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HorizonDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_sent_to_the_login_page(): void
    {
        $this->get('/horizon')->assertRedirect('/login');
    }

    public function test_workspace_owners_cannot_open_the_dashboard(): void
    {
        $owner = User::factory()->create();
        Workspace::create(['name' => 'Acme', 'slug' => 'acme'])->members()->attach($owner, ['role' => MemberRole::Owner->value]);

        $this->actingAs($owner)->get('/horizon')->assertForbidden();
    }

    public function test_the_local_environment_does_not_open_the_dashboard_to_everyone(): void
    {
        $this->app['env'] = 'local';

        $this->actingAs(User::factory()->create())->get('/horizon')->assertForbidden();
    }

    public function test_platform_admins_get_a_dashboard_that_runs_under_the_csp(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_super_admin' => true])->save();

        $response = $this->actingAs($admin)->get('/horizon')->assertOk();

        $policy = (string) $response->headers->get('Content-Security-Policy');
        preg_match("/'nonce-([^']+)'/", $policy, $nonce);

        $this->assertNotEmpty($nonce, 'The page policy carries a nonce.');
        $this->assertStringContainsString("'unsafe-eval'", $policy);
        $this->assertStringContainsString('<script type="module" nonce="'.$nonce[1].'"', $response->getContent());
    }

    public function test_other_pages_keep_the_strict_script_policy(): void
    {
        $policy = (string) $this->get('/login')->headers->get('Content-Security-Policy');

        $this->assertStringNotContainsString("'unsafe-eval'", $policy);
    }
}
