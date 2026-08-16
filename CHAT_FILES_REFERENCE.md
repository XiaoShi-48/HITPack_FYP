# Chat System File Reference — Quick Lookup

Not for memorizing. Tier 1 = know deeply, use these for the demo walkthrough.
Tier 2/3 = know the one-liner, so you can point to the right file if asked.

---

## Tier 1 — Demo walkthrough files (know deeply)

| File | Role |
|---|---|
| `app/Http/Controllers/ChatController.php` | Entry point — handles `/chat`, `/chat/history`, `/chat/clear`. Decides how to answer one message, following numbered steps (shortcuts → AI core → suggestions → persistence). |
| `app/Services/OpenRouterService.php` | The orchestrator. Every message not caught by a quick responder flows through `chat()` here — guards, rule shortcuts, scenario/carton detection, material/product comparison, knowledge escalation, business scenario, filter extraction, multi-category search, size notes. 630 lines (was 1013 before two refactors this session). |
| `app/Services/Chat/IntentExtractor.php` | LLM call #1 — extracts structured filters (category, size, price, clarification need) from free text. |
| `app/Services/Chat/LLMClient.php` | LLM call #2 — generates the natural-language reply, free-tier pool with paid fallback. |
| `app/Services/Chat/MaterialSafetyResponder.php` | Extracted from `OpenRouterService` this session — composting/microwave deterministic answers, hardcoded per-material facts. Good example to cite for "why I split this out." |
| `app/Services/Chat/ProductRecommender.php` | Catalog search/filtering — category detection, negation-aware exclusion (`isNegatedKeyword`), size matching, and (after the 2nd refactor) search-filter parsing + size-mismatch note builders. |
| `app/Services/Chat/IntentClassifier.php` | Static "is this message an X-type query?" checks — `isCheapestQuery`, `isBiggestQuery`, `isPriceOnlyIntent`, `isCompoundIntent`, etc. Single source of truth for these checks. |
| `app/Services/Chat/PromptBuilder.php` | Builds the system prompt for the reply-generation LLM call — includes the NO-HALLUCINATION, PRICING, PAYMENT rules etc. |
| `app/Services/Chat/LanguageService.php` | Detects English/Malay/Chinese — Chinese via Unicode range, English/Malay via keyword scoring + fallback to previous turn's language. |
| `app/Services/Chat/ChatChips.php` | Single source of truth for every quick-reply chip's text, in all 3 languages. |

---

## Tier 2 — Supporting responders (know the one-liner)

| File | One-liner |
|---|---|
| `DomainGuard.php` | Blocks off-topic (non-packaging) requests before anything else runs. |
| `RuleResponder.php` | Fixed-answer shortcuts for payment/shipping/pricing policy questions. |
| `ScenarioResponder.php` | Hardcoded business-scenario detection ("I own a café"). |
| `CartonQueryResponder.php` | Answers "how many cartons do I need for X people." |
| `QuickReplyResponder.php` | Intercepts deterministic chip clicks (Custom quantity, Compare, View Details) before they'd become nonsense search queries. |
| `ComparisonResponder.php` | Builds product comparisons directly from on-screen cards, no LLM needed. |
| `CartonCalculator.php` | `ceil(pax / pcsPerCarton)` — the actual carton-count math. |
| `AlternativeProductFinder.php` | Finds a real in-stock substitute when a requested product is out of stock. |
| `AvailabilityResponder.php` | Answers "is this still available?" from real stock data. |
| `PurchaseResponder.php` | Detects purchase intent, parses multi-item "add to cart" requests, gates guests behind login. |
| `IntentSignals.php` | Small read-only value object bundling intent boolean flags. |
| `OpenRouterRateLimiter.php` | Tracks free-tier quota/outage state so failed calls skip straight to paid fallback. |
| `KnowledgeResponder.php` | Answers static material/educational questions without an LLM call. |
| `KnowledgeFallbackService.php` | Routes unanswered educational questions to Tavily web search, caches results. |

---

## Tier 3 — Peripheral (outside `app/Services/Chat/`)

| File | One-liner |
|---|---|
| `app/Services/SupabaseService.php` | Database access layer — products, orders, categories, via Supabase REST. |
| `app/Services/EmbeddingService.php` | Generates embeddings for semantic product search. |
| `app/Services/TavilyService.php` | Raw HTTP client for the Tavily web search API. |
| `app/Services/CartService.php` | Cart add/update/remove logic. |

---

## The overall flow (what actually matters most)

```
Customer message
  -> ChatController::handle()
    -> deterministic shortcuts (QuickReply, alternatives, affirmation, purchase, availability, carton)
    -> OpenRouterService::chat()
      -> guards / rules / scenario / carton / material comparison / product comparison
      -> MaterialSafetyResponder (composting / microwave)
      -> KnowledgeResponder / KnowledgeFallbackService (Tavily)
      -> IntentExtractor (LLM call #1: structured filters)
      -> business scenario branch
      -> ProductRecommender (search + filters + size notes)
      -> PromptBuilder + LLMClient (LLM call #2: natural-language reply)
    -> attach suggestions/chips
    -> persist turn to database
  -> JSON reply + product cards -> chat-widget.blade.php renders it
```

If you can draw this flow from memory and explain each arrow, you don't need to have memorized every Tier 2/3 file's internals.
