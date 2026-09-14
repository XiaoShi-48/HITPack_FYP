<?php

namespace App\Services\Chat;

use App\Services\SupabaseService;
use App\Services\TavilyService;
use Illuminate\Support\Facades\Log;

// Checks the knowledge_cache first, falling back to a live Tavily search only when nothing's cached.
class KnowledgeFallbackService
{
    // Above this similarity + matching language, a hit is reused verbatim instead of just as grounding.
    protected const EXACT_REUSE_THRESHOLD = 0.95;

    public function __construct(
        protected SupabaseService $supabase,
        protected TavilyService $tavily
    ) {}

    // Returns a cached or freshly-searched answer for the query, or null if neither source has one.
    public function resolve(string $query, string $lang): ?array
    {
        // Check cached knowledge first.
        $cached = $this->supabase->searchKnowledgeCache($query);

        if ($cached !== null) {
            // Check similarity for direct reuse.
            $exact = $cached['similarity'] >= self::EXACT_REUSE_THRESHOLD
                // Require the same language too.
                && $cached['language'] === $lang;

            // Diagnostic logging kept from RT-02 testing, to see the actual similarity/language values behind a cache-hit decision.
            Log::info('KnowledgeFallbackService: cache hit', [
                'query' => $query,
                'similarity' => $cached['similarity'],
                'cached_language' => $cached['language'],
                'requested_language' => $lang,
                'exact' => $exact,
            ]);

            return ['content' => $cached['answer'], 'source' => $cached['source'], 'exact' => $exact];
        }

        // Cache miss: search the web.
        $result = $this->tavily->search($query);

        if ($result === null) {
            return null;
        }

        return ['content' => $result['content'], 'source' => $result['source'], 'exact' => false];
    }

    // Stores the final LLM-phrased reply (not the raw search snippet) so a repeat question is served verbatim next time.
    public function rememberReply(string $query, string $reply, string $lang, ?string $source): void
    {
        $this->supabase->saveKnowledgeCacheEntry($query, $reply, $source, $lang);
    }
}
