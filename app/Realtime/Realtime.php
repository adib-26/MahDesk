<?php

namespace App\Realtime;

/**
 * Reads the broadcasting configuration for live updates. Live updates use
 * Laravel Reverb, a WebSocket server this app runs itself, so no hosted
 * service or account is involved.
 */
final class Realtime
{
    /** Whether ticket activity is broadcast at all ("log" is useful while debugging). */
    public static function broadcasting(): bool
    {
        return config('broadcasting.default', 'null') !== 'null';
    }

    /** Whether browsers should open a WebSocket connection to Reverb. */
    public static function enabled(): bool
    {
        return config('broadcasting.default') === 'reverb'
            && filled(config('broadcasting.connections.reverb.key'))
            && filled(config('broadcasting.connections.reverb.secret'));
    }

    /**
     * Connection details for the browser. The key is public by design; the
     * secret never leaves the server.
     *
     * @return array{key: string, host: string, port: int, scheme: string}
     */
    public static function client(): array
    {
        $client = config('broadcasting.connections.reverb.client', []);
        $scheme = ($client['scheme'] ?? 'https') === 'http' ? 'http' : 'https';

        return [
            'key' => (string) config('broadcasting.connections.reverb.key'),
            'host' => (string) ($client['host'] ?? 'localhost'),
            'port' => (int) ($client['port'] ?? ($scheme === 'https' ? 443 : 80)),
            'scheme' => $scheme,
        ];
    }

    /** CSP connect-src entry for the WebSocket, e.g. "ws://localhost:8080". */
    public static function websocketSource(): ?string
    {
        if (! self::enabled()) {
            return null;
        }

        $client = self::client();
        $scheme = $client['scheme'] === 'https' ? 'wss' : 'ws';

        return "{$scheme}://{$client['host']}:{$client['port']}";
    }
}
