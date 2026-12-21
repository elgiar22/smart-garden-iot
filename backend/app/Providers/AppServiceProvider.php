<?php

namespace App\Providers;

use App\Models\Device;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $trustedProxies = config('smart_garden.security.trusted_proxies');
        if (is_string($trustedProxies) && trim($trustedProxies) !== '') {
            if (trim($trustedProxies) === '*') {
                TrustProxies::at('*');
            } else {
                $proxies = array_values(array_filter(array_map('trim', explode(',', $trustedProxies))));
                // Trust only explicitly configured proxies.
                if ($proxies !== []) {
                    TrustProxies::at($proxies);
                }
            }
        }

        if ($this->app->isProduction() && (bool) config('smart_garden.security.require_https_in_production', true)) {
            URL::forceScheme('https');
        }

        RateLimiter::for('device-telemetry', function (Request $request) {
            /** @var Device|null $device */
            $device = $request->attributes->get('device');
            $key = $device !== null ? 'device:'.$device->id : 'ip:'.$request->ip();

            return Limit::perMinute(60)->by($key);
        });

        RateLimiter::for('device-config', function (Request $request) {
            /** @var Device|null $device */
            $device = $request->attributes->get('device');
            $key = $device !== null ? 'device-cfg:'.$device->id : 'ip-cfg:'.$request->ip();

            return Limit::perMinute(60)->by($key);
        });

        RateLimiter::for('dashboard-api', function (Request $request) {
            $key = $request->user()?->id ? 'user:'.$request->user()->id : 'ip:'.$request->ip();

            return Limit::perMinute(120)->by($key);
        });
    }
}
