<?php

namespace App\Services;

use App\Contracts\HealthProbeLimiter;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Throwable;

class FileHealthProbeLimiter implements HealthProbeLimiter
{
    public function __construct(private CacheFactory $cache) {}

    public function allows(string $endpoint, string $identity, int $maximumAttempts): bool
    {
        try {
            // This deliberately names Laravel's local persistent file store rather
            // than using the configured default, which may be database-backed.
            $store = $this->cache->store('file');
            $key = 'health-probe-window:'.hash('sha256', $endpoint.'|'.$identity);
            // File-store locks serialize the read/modify/write sequence. Wait at
            // most one second: that covers the tiny critical section without
            // making a health probe a long blocking request.
            $result = $store->lock($key.':lock', 1)->block(1, function () use ($store, $key, $maximumAttempts): array {
                // Fixed one-minute window (issue #74). The end of the window is
                // stored with the count, so nothing the cache store does with
                // its own expiry can move it.
                $now = now()->getTimestamp();
                $window = $store->get($key);
                if (! is_array($window) || (int) ($window['expires_at'] ?? 0) <= $now) {
                    $window = ['count' => 0, 'expires_at' => $now + 60];
                }
                $window['count'] = (int) ($window['count'] ?? 0) + 1;
                $store->put($key, $window, max(1, $window['expires_at'] - $now));

                return ['allowed' => $window['count'] <= max(1, $maximumAttempts)];
            });

            return $result['allowed'];
        } catch (LockTimeoutException) {
            // Contention is not a limiter/backend failure. Reject rather than
            // letting a contested request bypass the protective limit.
            return false;
        } catch (Throwable) {
            // A probe must still report the outage it observes if its limiter's
            // filesystem/cache backend is itself unavailable.
            return true;
        }
    }
}
