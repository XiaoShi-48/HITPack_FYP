<?php

namespace App\Services\Chat;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * OpenRouter's free-model daily quota (50 req/day) is shared across every
 * model on the account — once one model 429s with limit_source
 * "openrouter_free_tier_daily", every other free model will too. Without
 * this, LLMClient and IntentExtractor kept cycling through all configured
 * models on every single chat message, each attempt taking up to 15s to
 * fail, making the bot feel hung/broken for the rest of the day once the
 * quota was hit. This caches the reset time from the 429 response so
 * later calls fail instantly instead of re-hitting the API.
 */
class OpenRouterRateLimiter
{
    protected const CACHE_KEY = 'openrouter:free_tier_exhausted_until';

    public function isExhausted(): bool
    {
        $until = Cache::get(self::CACHE_KEY);

        return $until !== null && now()->timestamp < $until;
    }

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
    // Logs from 2026-08-09 showed every pooled free model timing out identically across
    // requests spaced 20-40s+ apart over a continuous 7+ minute stretch — that's sustained
    // outage behaviour, not a brief blip, so a 20s window was expiring between tests before
    // it ever got to skip anything. 120s gives it a real chance to catch a customer's next
    // message (or this request's own second LLM call) during that kind of extended dip,
    // while still self-healing quickly once free tier actually recovers.
    protected const FLAKY_TTL_SECONDS = 120;

    // Daily-quota exhaustion (above) only ever gets set by an explicit 429 — but the far more
    // common failure in practice is a plain connection timeout on every pooled free model,
    // which isn't a quota problem at all and never trips isExhausted(). This is a short-lived
    // "free tier just failed outright a moment ago" flag so the very next call — whether it's
    // this same request's second LLM call, or the next customer message a few seconds later —
    // can skip straight to paid instead of re-discovering the same timeout itself.
    public function isRecentlyFlaky(): bool
    {
        $until = Cache::get(self::FLAKY_CACHE_KEY);

        return $until !== null && now()->timestamp < $until;
    }

    public function markRecentlyFlaky(): void
    {
        Cache::put(self::FLAKY_CACHE_KEY, now()->addSeconds(self::FLAKY_TTL_SECONDS)->timestamp, self::FLAKY_TTL_SECONDS);
    }

    protected const CREDIT_CACHE_KEY = 'openrouter:credit_remaining';

    // Guards the paid fallback so a demo-day budget doesn't get drained by an unattended free-tier outage — checked at most once every 5 minutes, and fails CLOSED (skips the paid model) if the balance can't be confirmed, rather than risking uncontrolled spend.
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

        if ($remaining === null) {
            return false;
        }

        return (float) $remaining >= $minRemaining;
    }
}
