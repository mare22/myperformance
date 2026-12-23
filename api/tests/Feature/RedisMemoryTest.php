<?php

use App\Console\Commands\CheckRedisMemoryCommand;
use App\Support\RedisMemory;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;

/** RedisMemory that reports fixed numbers per connection (MB used, MB max). */
function fakeRedisMemory(array $mb): void
{
    app()->instance(RedisMemory::class, new class($mb) extends RedisMemory
    {
        public function __construct(private array $mb) {}

        public function usage(string $connection): array
        {
            if (! isset($this->mb[$connection])) {
                throw new RuntimeException('connection refused');
            }
            [$used, $max] = $this->mb[$connection];

            return ['used' => $used * 1048576, 'max' => $max * 1048576];
        }
    });
}

it('stays quiet while Redis has room', function () {
    Log::spy();
    fakeRedisMemory(['default' => [10, 96], 'sessions' => [5, 64]]);

    $this->artisan('mp:redis-memory')->assertSuccessful();

    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
});

it('warns at 75 % and raises an error at 90 %', function () {
    Log::spy();
    fakeRedisMemory(['default' => [88, 96], 'sessions' => [50, 64]]);

    $this->artisan('mp:redis-memory')->assertFailed();

    Log::shouldHaveReceived('error')->once()
        ->withArgs(fn (string $message, array $context) => $context['connection'] === 'default');
    Log::shouldHaveReceived('warning')->once()
        ->withArgs(fn (string $message, array $context) => $context['connection'] === 'sessions');
});

it('raises an error when an instance cannot be read', function () {
    Log::spy();
    fakeRedisMemory(['default' => [10, 96]]);

    $this->artisan('mp:redis-memory')->assertFailed();

    Log::shouldHaveReceived('error')->once();
});

it('watches both instances, every five minutes', function () {
    expect(CheckRedisMemoryCommand::CONNECTIONS)->toBe(['default', 'sessions']);

    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains($event->command ?? '', 'mp:redis-memory'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/5 * * * *');
});

it('reads used_memory and maxmemory from INFO', function () {
    // The real instances (read-only INFO): both have a limit, and the app is far from it.
    $memory = new RedisMemory;

    foreach (['default', 'sessions'] as $connection) {
        $usage = $memory->usage($connection);
        expect($usage['max'])->toBeGreaterThan(0)
            ->and($usage['used'])->toBeGreaterThan(0)->toBeLessThan($usage['max']);
    }
});
