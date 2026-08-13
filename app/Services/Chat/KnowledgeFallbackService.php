<?php

namespace App\Services\Chat;

use App\Services\SupabaseService;
use App\Services\TavilyService;
use Illuminate\Support\Facades\Log;

/**
 * The "AI Agent" knowledge-fallback path from the proposed architecture:
 * check the pgvector knowledge_cache first, and only fall back to a live
 * Tavily web search when nothing similar enough is cached. The caller
 * remembers the final LLM-phrased reply (via rememberReply()) so the next
 * near-identical question in the same language is served straight from
 * cache — skipping both the web search AND the LLM rewrite, not just search.
 */
class KnowledgeFallbackService
{
    // Above this similarity AND with a matching cached language, a hit is close enough to the
    // current question to reuse its stored reply verbatim rather than just as grounding context
    // for a fresh (LLM-dependent, and therefore free-tier/paid-fallback-latency-exposed) rewrite.
    protected const EXACT_REUSE_THRESHOLD = 0.95;

    public function __construct(
        protected SupabaseService $supabase,
        protected TavilyService $tavily
    ) {}

    /**
     * @return array{content: string, source: ?string, exact: bool}|null
     */
    public function resolve(string $query, string $lang): ?array
    {
        $cached = $this->supabase->searchKnowledgeCache($query);

        if ($cached !== null) {
            $exact = $cached['similarity'] >= self::EXACT_REUSE_THRESHOLD
                && $cached['language'] === $lang;

            // Temporary diagnostic: RT-02 testing showed a cache hit with no LLM timeout and no new
            // row written, but also not landing on the near-instant exact-match path — this makes the
            // actual similarity/language values visible instead of guessing at why.
            Log::info('KnowledgeFallbackService: cache hit', [
                'query' => $query,
                'similarity' => $cached['similarity'],
                'cached_language' => $cached['language'],
                'requested_language' => $lang,
                'exact' => $exact,
            ]);

            return ['content' => $cached['answer'], 'source' => $cached['source'], 'exact' => $exact];
        }

        $result = $this->tavily->search($query);

        if ($result === null) {
            return null;
        }

        return ['content' => $result['content'], 'source' => $result['source'], 'exact' => false];
    }

    /**
     * Called once the caller has a final, LLM-phrased reply grounded in this query's content —
     * stores THAT (not the raw search snippet resolve() may have returned) so a genuine repeat
     * of this question in the same language can be served verbatim next time.
     */
    public function rememberReply(string $query, string $reply, string $lang, ?string $source): void
    {
        $this->supabase->saveKnowledgeCacheEntry($query, $reply, $source, $lang);
    }
}
