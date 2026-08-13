<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TavilyService
{
    protected string $apiKey;
    protected string $baseUrl;

    public function __construct()
    {
        $this->apiKey  = config('tavily.api_key');
        $this->baseUrl = rtrim(config('tavily.base_url', 'https://api.tavily.com'), '/');
    }

    /**
     * @return array{content: string, source: ?string}|null
     */
    public function search(string $query): ?array
    {
        try {
            $response = Http::timeout(10)->post("{$this->baseUrl}/search", [
                'api_key'       => $this->apiKey,
                'query'         => $query,
                'search_depth'  => 'basic',
                'max_results'   => 3,
                'include_answer' => true,
            ]);

            if ($response->failed()) {
                Log::warning('TavilyService: search failed', [
                    'status' => $response->status(),
                    'query'  => $query,
                ]);
                return null;
            }

            $body = $response->json();

            // Tavily's own synthesized answer is the most useful string to hand the LLM — fall back to stitching snippets if it didn't return one.
            $content = $body['answer'] ?? null;
            $source = $body['results'][0]['url'] ?? null;

            if (empty($content)) {
                $snippets = collect($body['results'] ?? [])
                    ->take(2)
                    ->map(fn ($r) => $r['content'] ?? null)
                    ->filter()
                    ->implode(' ');

                $content = $snippets ?: null;
            }

            if (empty($content)) {
                return null;
            }

            return ['content' => $content, 'source' => $source];
        } catch (\Throwable $e) {
            Log::error('TavilyService: exception during search', [
                'query' => $query,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }
}
