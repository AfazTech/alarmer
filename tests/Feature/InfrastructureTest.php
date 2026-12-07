<?php

namespace Tests\Feature;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class InfrastructureTest extends TestCase
{
    public function test_readiness_and_redis_queue(): void
    {
        if (getenv('ALARMER_INFRA_TEST') !== '1') {
            $this->markTestSkipped('Requires isolated MariaDB and Redis.');
        }
        $this->get('/ready')->assertOk()->assertJson(['status' => 'ready']);
        $id = (string) Str::uuid();
        $queue = 'foundation-test-'.$id;
        Queue::connection('redis')->push(new FoundationProbe($id), '', $queue);
        $this->assertSame(0, Artisan::call('queue:work', ['connection' => 'redis', '--queue' => $queue, '--once' => true, '--sleep' => 0]));
        $this->assertSame('ok', Cache::store('redis')->pull($id));
        $this->get('/horizon')->assertForbidden();
    }
}

class FoundationProbe implements ShouldQueue
{
    public function __construct(public string $id) {}

    public function handle(): void
    {
        Cache::store('redis')->put($this->id, 'ok', 60);
    }
}
