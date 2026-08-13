# HITPack Chat Agent — Session Recap (2026-07-31)

Reference notes from an extended debugging/testing session. All fixes below are already saved in the actual code — this file is just a summary for your own tracking and report.

## Current config

- Free models (tried first, $0 cost): `openai/gpt-oss-20b:free`, `openrouter/free`
- Paid fallback (only when both free models fail): `openai/gpt-4o-mini`
- Budget floor: stops using the paid fallback if account credit drops below $4.00 (`.env`: `OPENROUTER_PAID_FALLBACK_MIN_CREDIT`)
- Real spend as of this session: under $0.001 total

## 25 bugs found and fixed this session

**Language / i18n**
1. "pax" in an English sentence misdetected the whole message as Malay (`LanguageService.php`)
2. Basic Malay question words (apa, itu, kenapa...) missing, so plain Malay questions defaulted to English (`LanguageService.php`)
3. Follow-up questions could come back in the wrong language — `IntentExtractor` never received the detected language (`IntentExtractor.php`, `OpenRouterService.php`)
4. Chinese cup searches didn't exclude lids — exclusion regex was English/Malay-only (`ProductRecommender.php`)
5. Suggestion chips stayed in English regardless of reply language — full localization added (`ChatChips.php` new file, `ChatController.php`, `QuickReplyResponder.php`)

**Wrong product / context bugs**
6. Carton math calculated against a stale, wrong-category product ("need bowls" while a cup was in context) (`CartonQueryResponder.php`, `ProductRecommender.php`)
7. Wrong item silently added to cart when purchase intent had no product code and mismatched stale context (`PurchaseResponder.php`)
8. "air" (Malay for cup/drink) falsely matched inside "hair", "chair", "repair" (`ProductRecommender.php`)
9. Size filter showed **every** product unfiltered when nothing matched, instead of the closest size (`ProductRecommender.php`)
10. Stale size filter (e.g. "20oz") bled into a later, unrelated business message (`OpenRouterService.php`)
11. Irrelevant leftover product cards shown under unrelated replies — removed the blanket carry-forward (`ChatController.php`)
12. Exact-size matches (16oz) falsely flagged as "too small" — a redundant size field was taking precedence over the literal one (`OpenRouterService.php`)

**Business-scenario detection**
13. "show me containers" inherited a stale business-scenario reply from an earlier turn (`OpenRouterService.php`)
14. Same message also got misrouted into an unrelated compartment-clarification question (`IntentExtractor.php` prompt)
15. Ownership-language gate was too narrow, blocking real cases ("mamak stall owner here", "office pantry...") — removed in favor of the root-cause fix (limiting history for fresh requests) (`OpenRouterService.php`)
16. "i do catering" / "we offer..." not recognized as ownership language (`OpenRouterService.php`)
17. Bare "stock" (used as a verb, "want to stock disposable stuff") wrongly triggered an availability check (`AvailabilityResponder.php`)
18. Business-scenario-shaped messages ("thinking of opening...") were routing through live web search instead of the business logic, returning off-topic business-permit/legal advice (`KnowledgeResponder.php`)

**Purchase flow**
19. "put X in my cart" not recognized as purchase intent (only "add...to cart" was) (`IntentClassifier.php`, `PurchaseResponder.php`)
20. Quantity silently dropped in "put X in my cart, 3 cartons" (comma-split lost it) (`PurchaseResponder.php`)
21. Natural affirmations like "yes go ahead" not recognized — only exact single words matched (`IntentClassifier.php`)

**Trust / hallucination**
22. LLM hallucinated generic off-brand material advice ("borosilicate glass") when it had no real grounding — added domain-scope rule + honest "I don't know" fallback (`PromptBuilder.php`, `OpenRouterService.php`)
23. LLM told customers "we can discuss discounts" — no such feature exists (`PromptBuilder.php`)
24. LLM hallucinated specific payment methods (credit card, online banking) that don't exist (`PromptBuilder.php`, then hardened further)
25. Shipping/payment questions made fully deterministic (zero LLM involvement) so #24's risk class can never recur, for any model (`RuleResponder.php`)

**Reliability (infra, not correctness)**
- Parallelized free-model fallback attempts (was sequential, now concurrent) — cut worst-case latency ~4x
- Added the paid fallback safety net described above — was initially broken (nested inside the free-tier-exhausted check it was meant to rescue), then fixed

## Known limitations (not fixed, documented on purpose)

- "你们卖什么产品" (general "what do you sell") attaches a somewhat arbitrary product card — cosmetic
- "Which one is better value" gives generic advice instead of calculating from its own available data — helpfulness gap, not an error
- "Got delivery to Penang" style informational side-questions can still inherit unrelated product cards from a recent search (lower severity than the fixed carry-forward bug — root cause is the general history-blending behavior, not specific to this case)
- Free-tier LLM reliability is genuinely poor (external, not app code) — mitigated but not eliminated by the paid fallback
- No general upsell/recommendation engine — only the sauce-cup mechanic exists
- No real payment gateway (by design, out of scope for this project)

## Testing resources

- `HITPack_Chat_Test_Questions.pdf` — full manual test list by level, sent earlier this session
- Test account: `testbuyer@hitpack.local` / `TestPass123!`
