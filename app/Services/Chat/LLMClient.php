<?php

namespace App\Services\Chat;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class LLMClient
{
    public function __construct(protected OpenRouterRateLimiter $rateLimiter) {}

    public function reply(array $messages, string $apiKey, bool $skipFreeTier = false): ?string
    {
        $baseUrl   = config('openrouter.api.base_url');

        // Skip straight past the free models when we already know they're exhausted, or when this
        // same request's earlier Intent Extraction call already had to fall back to paid — free tier
        // failing once is a strong signal it'll fail again a few hundred milliseconds later, so don't
        // make the customer wait out a second identical timeout in the same turn.
        if ($skipFreeTier) {
            Log::info('LLMClient: skipping free tier — intent extraction already needed the paid fallback this request');
        } elseif ($this->rateLimiter->isExhausted()) {
            Log::info('LLMClient: free-tier daily quota exhausted, skipping straight to paid fallback');
        } elseif ($this->rateLimiter->isRecentlyFlaky()) {
            Log::info('LLMClient: free tier looked flaky moments ago, skipping straight to paid fallback');
        } else {
            $primary   = config('openrouter.models.chat');
            $fallbacks = config('openrouter.models.fallbacks', []);
            $models    = array_unique(array_merge([$primary], $fallbacks));

            // Fire all fallback models at once instead of a sequential waterfall — worst case becomes the slowest single model, not the sum of all timeouts.
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $model) => $pool->as($model)->timeout(6)->withHeaders([
                    'Authorization' => 'Bearer ' . $apiKey,
                    'Content-Type'  => 'application/json',
                    'HTTP-Referer'  => config('app.url', 'http://localhost'),
                    'X-Title'       => config('app.name', 'HITPack AI'),
                ])->post("{$baseUrl}/chat/completions", [
                    'model'       => $model,
                    'messages'    => $messages,
                    'temperature' => 0.3,
                    'max_tokens'  => 600,
                    'reasoning'   => ['exclude' => true],
                ]),
                $models
            ));

            foreach ($models as $model) {
                $result = $this->processResponse($model, $responses[$model] ?? null);

                if ($result !== null) {
                    return $result;
                }

                // All free models share one account-wide daily quota — once one reports exhaustion, the rest will 429 the same way.
                if ($this->rateLimiter->isExhausted()) {
                    break;
                }
            }

            // Every pooled free model failed this call — remember that briefly so the next
            // call (this or the next customer message) skips straight to paid instead of
            // paying the same ~6s timeout tax to rediscover it.
            $this->rateLimiter->markRecentlyFlaky();
        }

        // Every free model failed (or was already known exhausted) — try the paid safety net, but only if there's still enough account credit left to protect the demo budget.
        $paidModel = config('openrouter.models.paid_fallback');

        if ($paidModel && $this->rateLimiter->paidFallbackAvailable($apiKey, config('openrouter.paid_fallback_min_credit', 4.0))) {
            try {
                $res = Http::timeout(10)->withHeaders([
                    'Authorization' => 'Bearer ' . $apiKey,
                    'Content-Type'  => 'application/json',
                    'HTTP-Referer'  => config('app.url', 'http://localhost'),
                    'X-Title'       => config('app.name', 'HITPack AI'),
                ])->post("{$baseUrl}/chat/completions", [
                    'model'       => $paidModel,
                    'messages'    => $messages,
                    'temperature' => 0.3,
                    'max_tokens'  => 600,
                    'reasoning'   => ['exclude' => true],
                ]);
            } catch (Throwable $e) {
                Log::warning("LLMClient: paid fallback {$paidModel} connection failed", ['error' => $e->getMessage()]);
                return null;
            }

            return $this->processResponse($paidModel, $res);
        }

        return null;
    }

    protected function processResponse(string $model, mixed $res): ?string
    {
        if (!$res instanceof Response) {
            Log::warning("LLMClient: {$model} connection failed, skipping to next model", [
                'error' => $res instanceof Throwable ? $res->getMessage() : 'unknown error',
            ]);
            return null;
        }

        if ($res->successful()) {
            $content = $res->json('choices.0.message.content');

            if ($content !== null) {
            // 1. Strip structural HTML-style reasoning tags if present
            $content = preg_replace('/<think>.*?<\/think>/is', '', $content);

            // 2. Wipe out raw safety validation logs
            $content = preg_replace('/(?:User|Response)\s+Safety:\s*\w+/i', '', $content);

            // 3. Clean out un-tagged internal monologues. Broadened from the original "asking for" only —
            // found this session that "asking if" slipped straight through this exact same class of leak.
            $content = preg_replace('/^okay,\s+the\s+user\s+is\s+asking\s+(?:for|if|about|whether|to)\b.*?(?:\n|$)/i', '', $content);
            $content = preg_replace('/^let\s+me\s+(?:recall|calculate|think|check).*?(?:\n|$)/i', '', $content);

            $content = trim($content);

            if (empty($content)) {
                return null;
            }

            // 4. A reply that OPENS with reasoning-style narration (some free models leak their whole chain-of-thought as content instead of using the reasoning field) usually never reaches a real answer within the token budget — discard it entirely rather than show the customer raw internal deliberation.
            // A casual filler opener ("Okay,", "Alright,", "So,", "Well,") is stripped first — found this
            // session that a leaked "Okay, the user is asking if..." slipped past every check above AND
            // this one, because "Okay, " sitting before "the user is..." broke the ^-anchored match here
            // too, the exact same root cause defeating both safeguards in one go.
            $contentForCheck = preg_replace('/^(?:okay|alright|so|well),?\s+/i', '', $content);
            if (preg_match('/^(we (?:need|must|should)\s+to|the (?:user|customer) (?:is|wants)|according to the\s+\w+\s+rule|let(?:\'s| us)\s+\w|so the\s+\w|since the (?:user|customer)|i (?:need|must|should|have to)\s+to)/i', $contentForCheck)) {
                Log::warning("LLMClient: {$model} leaked reasoning as content, discarding");
                return null;
            }
        }
            return $content;
        }

        if ($res->status() === 429) {
            Log::warning("LLMClient: {$model} rate-limited, skipping to next model");
            $this->rateLimiter->markExhaustedFromResponse($res);
        } else {
            Log::warning("LLMClient: {$model} failed", [
                'status' => $res->status(),
                'body'   => $res->body(),
            ]);
        }

        return null;
    }
}