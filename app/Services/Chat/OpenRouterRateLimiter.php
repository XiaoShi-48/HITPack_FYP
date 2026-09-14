<?php

namespace App\Services\Chat;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

// Tracks OpenRouter free-tier quota/outage state so a known-bad model isn't retried on every message.
class OpenRouterRateLimiter
{
    protected const CACHE_KEY = 'openrouter:free_tier_exhausted_until';

    // True if the free-tier daily quota is still marked as exhausted.
    public function isExhausted(): bool
    {
        $until = Cache::get(self::CACHE_KEY);

        return $until !== null && now()->timestamp < $until;
    }

    // Caches the quota reset time from a 429 response, so later calls skip straight to paid.
    public function markExhaustedFromResponse(Response $res): void
    {
        $body = $res->json();

        if (($body['error']['metadata']['limit_source'] ?? null) !== 'openrouter_free_tier_daily') {
            return;
        }

        $resetMs = $res->header('X-RateLimit-Reset') ?: ($body['error']['metadata']['headers']['X-RateLimit-Reset'] ?? null);
        $resetTimestamp = $resetMs ? (int) ($resetMs / 1000) : now()->addHour()->timestamp;

        Cache::put(self::CACHE_KEY, $resetTimestamp, max(60, $resetTimestamp - now()->timestamp));
    }

    protected const FLAKY_CACHE_KEY = 'openrouter:free_tier_recently_flaky_until';
    // 120s window — long enough to catch the next message during a sustained free-tier outage.
    protected const FLAKY_TTL_SECONDS = 120;

    // True if free-tier just failed (e.g. timed out) a moment ago, even without an explicit 429.
    public function isRecentlyFlaky(): bool
    {
        $until = Cache::get(self::FLAKY_CACHE_KEY);

        return $until !== null && now()->timestamp < $until;
    }

    // Marks free-tier as flaky for the next FLAKY_TTL_SECONDS, so the next call skips straight to paid.
    public function markRecentlyFlaky(): void
    {
        Cache::put(self::FLAKY_CACHE_KEY, now()->addSeconds(self::FLAKY_TTL_SECONDS)->timestamp, self::FLAKY_TTL_SECONDS);
    }

    protected const CREDIT_CACHE_KEY = 'openrouter:credit_remaining';

    // Checks if enough paid credit remains, cached for 5 minutes, fails closed if the balance can't be confirmed.
    public function paidFallbackAvailable(string $apiKey, float $minRemaining): bool
    {
        $remaining = Cache::remember(self::CREDIT_CACHE_KEY, 300, function () use ($apiKey) {
            try {
                $res = Http::withToken($apiKey)->timeout(5)->get('https://openrouter.ai/api/v1/auth/key');

                if (!$res->successful()) {
                    return null;
                }

                return $res->json('data.limit_remaining');
            } catch (\Throwable $e) {
                Log::warning('OpenRouterRateLimiter: failed to check remaining credit', ['error' => $e->getMessage()]);
                return null;
            }
        });

        // Unknown balance: block paid calls.
        if ($remaining === null) {
            return false;
        }

        // Check the minimum credit.
        return (float) $remaining >= $minRemaining;
    }
}
