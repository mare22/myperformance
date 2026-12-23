<?php

namespace App\Providers;

use App\Domain\Strength\StrengthLinker;
use App\Session\TieredCacheSessionHandler;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Every digit of a float reaches the database. PDO binds a float as its string, and
        // PHP's default precision (14) rounded 133.18795180722893 to 133.18795180723 on the way
        // in, so every re-read looked changed to Eloquent. docker/php/php.ini says the same;
        // this keeps it true in any PHP the code runs on.
        ini_set('precision', '-1');
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // a gym activity that arrives links the standalone session logged for it
        StrengthLinker::register();

        // SESSION_DRIVER=redis-tiered: Laravel's redis session driver, with a TTL that follows who
        // holds the session (App\Session\TieredCacheSessionHandler, config/session.php).
        Session::extend('redis-tiered', function (Application $app): TieredCacheSessionHandler {
            $config = $app['config'];
            $cache = clone $app['cache']->store($config->get('session.store') ?: 'redis');

            if ($cache->getStore() instanceof RedisStore) {
                $cache->getStore()->setConnection($config->get('session.connection'));
            }

            return new TieredCacheSessionHandler(
                $cache,
                (int) $config->get('session.lifetime'),
                (int) $config->get('session.signed_in_lifetime'),
                (int) $config->get('session.anonymous_lifetime'),
                $config->get('session.encrypt') ? $app['encrypter'] : null,
            );
        });
    }
}
