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

    // Fires the free-tier model pool in parallel, falling back to a paid model if all free models fail.
    public function reply(array $messages, string $apiKey, bool $skipFreeTier = false): ?string
    {
        $baseUrl   = config('openrouter.api.base_url');

        // Skip the free tier if it's already known to be exhausted or flaky this request.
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

            // Try all free models in parallel, returning the first successful response. 
            // If all fail, mark them as exhausted so the next call skips straight to paid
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

            // Check models in configured order.
            foreach ($models as $model) {
                $result = $this->processResponse($model, $responses[$model] ?? null);

                // Return the first usable reply.
                if ($result !== null) {
                    return $result;
                }

                // All free models share one account-wide daily quota — once one reports exhaustion, the rest will 429 the same way.
                if ($this->rateLimiter->isExhausted()) {
                    break;
                }
            }

            // Remember the failure briefly so the next call skips straight to paid.
            $this->rateLimiter->markRecentlyFlaky();
        }

        // Paid safety net — only if there's enough account credit left.
        $paidModel = config('openrouter.models.paid_fallback');

        // Check the paid model and credit.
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

    // Cleans and validates one model's response, discarding it if it still looks like leaked reasoning.
    protected function processResponse(string $model, mixed $res): ?string
    {
        // Reject connection failures.
        if (!$res instanceof Response) {
            Log::warning("LLMClient: {$model} connection failed, skipping to next model", [
                'error' => $res instanceof Throwable ? $res->getMessage() : 'unknown error',
            ]);
            return null;
        }

        if ($res->successful()) {
            $content = $res->json('choices.0.message.content');

            if ($content !== null) {
            $content = preg_replace('/<think>.*?<\/think>/is', '', $content); // strip reasoning tags
            $content = preg_replace('/(?:User|Response)\s+Safety:\s*\w+/i', '', $content); // strip safety-log lines
            $content = preg_replace('/^okay,\s+the\s+user\s+is\s+asking\s+(?:for|if|about|whether|to)\b.*?(?:\n|$)/i', '', $content); // strip leaked monologue
            $content = preg_replace('/^let\s+me\s+(?:recall|calculate|think|check).*?(?:\n|$)/i', '', $content);

            $content = trim($content);

            // Reject empty filtered replies.
            if (empty($content)) {
                return null;
            }

            // Discard the whole reply if it still reads like internal reasoning after cleanup.
            $contentForCheck = preg_replace('/^(?:okay|alright|so|well),?\s+/i', '', $content); // strip filler opener first

            // Phrases that signal leaked internal reasoning rather than a real answer.
            $reasoningPhrases = [
                'we (?:need|must|should)\s+to',
                'the (?:user|customer) (?:is|wants)',
                'according to the\s+\w+\s+rule',
                "let(?:'s| us)\s+\w",
                'so the\s+\w',
                'since the (?:user|customer)',
                'i (?:need|must|should|have to)\s+to',
            ];

            if (preg_match('/^(' . implode('|', $reasoningPhrases) . ')/i', $contentForCheck)) {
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