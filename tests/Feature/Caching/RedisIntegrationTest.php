<?php

namespace Tests\Feature\Caching;

use App\Enums\QueueName;
use App\Jobs\RunWorkspaceEscalations;
use App\Support\WorkspaceCache;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Runs against a real Redis server. CI starts one; locally, run
 * `docker compose up -d redis` and `REDIS_TESTS=1 php artisan test --group=redis`.
 */
#[Group('redis')]
class RedisIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! env('REDIS_TESTS')) {
            $this->markTestSkipped('Set REDIS_TESTS=1 with a Redis server running.');
        }

        // Databases 14 and 15, so a local run never wipes the dev queues or cache.
        config([
            'database.redis.default.database' => '14',
            'database.redis.cache.database' => '15',
        ]);
        Redis::connection('default')->flushdb();
        Redis::connection('cache')->flushdb();
    }

    public function test_workspace_cache_entries_live_in_redis_and_flush_together(): void
    {
        /** @var Repository $store */
        $store = Cache::store('redis');
        $cache = new WorkspaceCache($store);
        $calls = 0;

        $first = $cache->remember(7, 'analytics:all', [30, 120], function () use (&$calls) {
            return ['total' => ++$calls];
        });
        $cached = $cache->remember(7, 'analytics:all', [30, 120], fn () => ['total' => ++$calls]);

        $this->assertSame(['total' => 1], $first);
        $this->assertSame(['total' => 1], $cached);

        $cache->flush(7);

        $this->assertSame(['total' => 2], $cache->remember(7, 'analytics:all', [30, 120], fn () => ['total' => ++$calls]));
    }

    public function test_jobs_wait_on_their_named_redis_queues(): void
    {
        $queue = Queue::connection('redis');

        $queue->pushOn(QueueName::Automations->value, new RunWorkspaceEscalations(7));

        $this->assertSame(1, $queue->size(QueueName::Automations->value));
        $this->assertSame(0, $queue->size(QueueName::Default->value));
    }

    public function test_locks_are_atomic_across_processes(): void
    {
        $first = Cache::store('redis')->lock('desk:escalations:7', 30);
        $second = Cache::store('redis')->lock('desk:escalations:7', 30);

        $this->assertTrue($first->get());
        $this->assertFalse($second->get());

        $first->release();

        $this->assertTrue($second->get());
        $second->release();
    }
}
