# Report Notes — Ch6 Implementation & Bug-Fix List (for later review)

Draft notes from the 2026-08-09 performance/caching session. Not final report text — review and adapt to your own voice before pasting into the actual chapters.

---

## Ch6 Implementation — Knowledge Cache Optimization

Draft paragraph:

> The AI agent's material/educational question handling (e.g. "is biodegradable packaging safe for hot food?") uses a two-tier caching design built on the `knowledge_cache` table (pgvector embeddings, cosine similarity via Supabase's `search_knowledge_cache` RPC function). A loosely-similar cached match (similarity ≥ 0.82) is used only as grounding context for a fresh LLM-written answer — the same role a live Tavily web search result plays on a full cache miss. A near-identical match in the same language (similarity ≥ 0.95, matching `language` column) is instead reused verbatim, skipping the LLM rewrite step entirely. This distinction matters because what is cached is the final, LLM-phrased reply — not the raw web-search snippet — so a verbatim reuse still reads as a properly formed answer rather than a copy-pasted search result. The `language` column (added via migration `2026_08_09_210000_add_language_to_knowledge_cache_table`) lets the same cached fact serve as grounding for a different-language question without being wrongly reused verbatim in the wrong language.

Key points to keep if you rewrite this:
- Two distinct similarity thresholds serving two distinct purposes (grounding vs. verbatim reuse), not just one generic "cache".
- What's cached is the *final phrased reply*, not the raw search result — deliberate design choice for answer quality on reuse.
- Language-awareness prevents a wrong-language verbatim reuse.

Relevant files if you want to reference specific implementation details:
- `app/Services/Chat/KnowledgeFallbackService.php` — `resolve()` (grounding lookup + exact-match flag), `rememberReply()` (saves final phrased reply)
- `app/Services/SupabaseService.php` — `searchKnowledgeCache()`, `saveKnowledgeCacheEntry()`
- `database/migrations/2026_07_29_171130_create_knowledge_cache_table.php` — original table + RPC function
- `database/migrations/2026_08_09_210000_add_language_to_knowledge_cache_table.php` — language column + RPC update

---

## Bug Fix — Prepared Statement Error (500) on `/chat`

Add to your existing found-and-fixed bug list (alongside the sales-table writer gap, admin product form view, etc.):

> **Symptom**: `Illuminate\Database\QueryException`: `SQLSTATE[26000]: Invalid sql statement name ... prepared statement "pdo_stmt_00000005" does not exist`, occurring intermittently on `/chat` requests during burst testing.
>
> **Root cause**: Supabase's connection pooler (Supavisor) runs in transaction-pooling mode on the app's configured port (6543), meaning a single logical PHP connection can be handed a different physical Postgres backend per transaction. Laravel's `pgsql` driver defaulted to real server-side prepared statements (`PDO::ATTR_EMULATE_PREPARES` unset), which are tied to one specific backend — when the pooler switched backends mid-session, the next query using an already-prepared statement handle failed outright.
>
> **Fix**: Set `PDO::ATTR_EMULATE_PREPARES => true` on the `pgsql` connection in `config/database.php`, making PDO substitute values into SQL client-side instead of relying on named server-side statements that don't survive a backend switch.

---

## Bug Fix — AI Response Time Regression (context for 7.4.1, if you want a condensed version here too)

Already covered in detail for the Ch7 Response Time Testing writeup — short version if you want it cross-referenced here:

> Sequential two-LLM-call architecture (intent extraction, then reply synthesis) meant a degraded OpenRouter free tier could cost up to two independent ~6s timeouts per message before falling back to a paid model. Three complementary fixes: reduced free-tier timeout (10s→6s), skip free tier on the second call if the first needed paid fallback, and a short-lived (120s) "free tier just failed" flag shared across calls and across messages.
