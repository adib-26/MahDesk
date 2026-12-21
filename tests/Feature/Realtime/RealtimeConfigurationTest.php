<?php

namespace Tests\Feature\Realtime;

use App\Models\User;
use App\Realtime\Realtime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RealtimeConfigurationTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_csp_allows_the_reverb_websocket_only_when_live_updates_are_on(): void
    {
        $this->assertStringNotContainsString('ws://', $this->connectSources());

        $this->enableReverb(['host' => 'localhost', 'port' => 8080, 'scheme' => 'http']);
        $this->assertStringContainsString('ws://localhost:8080', $this->connectSources());

        $this->enableReverb(['host' => 'desk.example.com', 'port' => 443, 'scheme' => 'https']);
        $this->assertStringContainsString('wss://desk.example.com:443', $this->connectSources());
    }

    public function test_browsers_get_connection_details_but_never_the_secret(): void
    {
        $this->enableReverb(['host' => 'localhost', 'port' => 8080, 'scheme' => 'http']);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/settings/profile', [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => hash_file('xxh128', public_path('build/manifest.json')),
        ]);

        $response->assertOk()
            ->assertJsonPath('props.realtime', [
                'key' => 'public-key',
                'host' => 'localhost',
                'port' => 8080,
                'scheme' => 'http',
                'portalChannel' => "customers.{$user->id}.tickets",
            ]);
        $this->assertStringNotContainsString('private-secret', $response->getContent());
    }

    public function test_guests_and_unverified_users_get_no_websocket_settings(): void
    {
        $this->enableReverb(['host' => 'localhost', 'port' => 8080, 'scheme' => 'http']);

        $this->get('/login', ['X-Inertia' => 'true', 'X-Inertia-Version' => hash_file('xxh128', public_path('build/manifest.json'))])
            ->assertJsonPath('props.realtime', null);

        $this->actingAs(User::factory()->unverified()->create())
            ->get('/verify-email', ['X-Inertia' => 'true', 'X-Inertia-Version' => hash_file('xxh128', public_path('build/manifest.json'))])
            ->assertJsonPath('props.realtime', null);
    }

    public function test_reverb_without_keys_counts_as_off(): void
    {
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => null]);

        $this->assertFalse(Realtime::enabled());
        $this->assertNull(Realtime::websocketSource());
    }

    /** @param  array{host: string, port: int, scheme: string}  $client */
    private function enableReverb(array $client): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'public-key',
            'broadcasting.connections.reverb.secret' => 'private-secret',
            'broadcasting.connections.reverb.app_id' => 'desk',
            'broadcasting.connections.reverb.client' => $client,
        ]);
    }

    private function connectSources(): string
    {
        $policy = (string) $this->get('/login')->headers->get('Content-Security-Policy');
        preg_match('/connect-src ([^;]+)/', $policy, $match);

        return $match[1] ?? '';
    }
}
