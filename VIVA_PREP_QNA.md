# FYP Viva/Defense Prep — Q&A

Prepared answers for likely examiner questions. Add more as they come up.

---

## Q: Why did you choose gpt-oss-20b as your LLM?

**Lead with the architecture, not the specific model:**

> "gpt-oss-20b:free was selected as the primary model for its efficient Mixture-of-Experts architecture, open Apache 2.0 license, and large 131K-token context window suitable for maintaining conversation history. However, the more important design decision is that the system doesn't depend on this one model alone — it's paired with OpenRouter's Free Models Router as an automatic second option, and a paid model as a final safety net. If the primary model becomes unavailable or rate-limited, the system automatically fails over without any code changes."

**If pushed further** ("but why not Gemma or Nemotron specifically?"):

> "Because free-tier model availability on OpenRouter changes over time — during this project, I found that a model I'd initially compared in my literature review (LFM2.5-1.2B-Thinking) was actually removed from the platform entirely, and another (Llama 3.3 70B) moved to paid-only. That's exactly why the architecture uses a pooled fallback approach instead of hard-depending on one specific model — the system is designed to keep working even as the free-tier landscape shifts, rather than betting everything on one model staying available forever."

**Why this answer holds up:** it doesn't require defending a specific model pick with no documented original rationale (there isn't one in the codebase). It reframes the question around the system's actual strength — architectural resilience via pooling/fallback — and uses a real, verified event (LFM2.5's removal from OpenRouter) as evidence the design choice was justified in hindsight.

---

## Q: How does the system detect and switch between languages (English/Malay/Chinese)?

> "The system detects language fresh on every single message, not once for the whole conversation. It checks for Chinese characters first — if there are any, it's Chinese, full stop. Otherwise it counts how many Malay keywords versus English keywords appear in that message, and whichever count is higher wins. If a message has no clear signal either way — like someone just typing a bare number — it falls back to whatever language the assistant was already replying in, so the conversation doesn't suddenly jump to English mid-topic."

**The mechanism, if pushed for detail:**

1. **Per-message, not per-conversation** — `LanguageService::detect()` is called fresh on every new customer message, in both `OpenRouterService::chat()` and `ChatController::handle()`. There's no stored "conversation language" — it's recalculated every turn.
2. **Chinese is checked first and wins outright** — a hard Unicode-range check (`containsChinese()`, matching `\x{4e00}-\x{9fff}`), not a keyword score. Chinese characters are unambiguous, so there's no need for a scoring contest.
3. **Malay vs. English is a keyword score comparison** — `scoreLanguage()` counts keyword matches for each language, and `detect()` picks whichever score is strictly higher.
4. **The fallback is what makes it "switch" smoothly** — when a message has no keywords from either list (a bare "16oz", "yes", a product code), both scores tie at 0, and instead of defaulting to English every time, the *previous assistant message's* detected language is passed in as a fallback.

**If pushed further** ("what if the customer explicitly switches languages mid-conversation?"):

> "That's already covered by the same mechanism — a real message in the new language, with real keywords in it, always outscores the fallback, since the fallback is only used when the *current* message itself has zero language signal."

**Why this answer holds up:** it demonstrates the design handles a genuine edge case (bare replies like "16oz" or "yes" carrying no language signal of their own) that a naive per-message-only detector would get wrong, without needing a separate "language switch" feature at all — switching and staying-the-same are both just outcomes of the same scoring + fallback logic.

**Worked example, if asked to demo the calculation live:**

Message: `"bolehkah bagasse dikomposkan di rumah atau industri sahaja"` (fully Malay)

Malay keyword matches (only the ones that hit — the other ~45 MS keywords don't appear):

| Keyword | Length | Match method (`>4` letters → substring, else `\b`) | Found in text? | Why |
|---|---|---|---|---|
| `boleh` | 5 | substring | ✅ | inside `"bolehkah"` |
| `kompos` | 6 | substring | ✅ | inside `"dikomposkan"` |
| `rumah` | 5 | substring | ✅ | whole word `"rumah"` |
| `atau` | 4 | `\b` boundary | ✅ | whole word `"atau"` |
| `industri` | 8 | substring | ✅ | whole word `"industri"` |
| `sahaja` | 6 | substring | ✅ | whole word `"sahaja"` |

`$msScore = 6`

English keyword matches: none of the ~78 English keywords (`how`, `you`, `the`, `a`, `in`, `to`, `cup`, ...) appear as whole words anywhere in this sentence. `$enScore = 0`

| | Score |
|---|---|
| Malay | 6 |
| English | 0 |

`$msScore (6) > $enScore (0)` → `detect()` returns `'ms'`. Correctly identified as Malay.

This isn't a cherry-picked example — it's the actual regression case documented in `LanguageService.php`, where this same sentence previously scored **0-0** (before `atau`/`sahaja`/`rumah`/`industri`/`kompos` were added to the keyword list) and silently defaulted to English despite being fully Malay. Demoing the before/after shows both the mechanism and a real bug found and fixed in it.

---

## Q: How does the system "know" a word like "boleh" is Malay? Could it detect the wrong language?

> "It doesn't have any real linguistic knowledge — it's a hardcoded list of common Malay and English words that I built up through testing. A word only counts toward a language's score if it's literally been typed into that list. So yes, it can misdetect: if a genuine message uses vocabulary that isn't on either list, both scores can tie at zero, and the system falls back to whatever language the previous turn was in — or defaults to English if there's no previous turn at all, like on the very first message of a conversation."

**Why this is a disclosed, limited-impact limitation rather than a hidden flaw:**

1. **The lists were built iteratively from real test messages**, not written as an exhaustive dictionary upfront — words get added whenever testing surfaces a message that was misdetected (documented directly in the code's own comments, e.g. the `atau`/`sahaja`/`rumah`/`industri`/`kompos` fix in the worked example above).
2. **The fallback limits the real-world impact.** In a real conversation, language is usually established on the first message and stays consistent — every message *after* that benefits from the fallback even if its own specific words aren't listed. The genuine failure case is narrow: an unlisted-vocabulary message with no prior conversation turn to fall back on.
3. **It's a deliberate speed/cost tradeoff, not an oversight.** A proper language-detection library, or a dedicated LLM call just to classify language, would be more robust — but that adds latency and API cost to every single message. The keyword-list approach is fast (pure PHP, no network call) and was refined against real observed failures rather than built as a general-purpose solution.

**If asked "what would you improve":**

> "I'd either expand the keyword lists further based on more real user testing, or replace this heuristic with a dedicated language-detection library — the current approach is a deliberate tradeoff for speed and simplicity, not something I consider finished or fully robust."

---

## Q: Why not use a proper NLP library for language detection instead of a keyword list?

**One-line answer to memorize:** *"Fast and dependency-free, at the cost of only recognizing words already on the list — a deliberate tradeoff, not a limitation I was unaware of."*

> "It's a deliberate speed and simplicity tradeoff, not an oversight. The keyword approach is pure string matching — no network call, no external dependency, runs in microseconds. A proper NLP library, or asking the LLM itself to classify the language, would be more linguistically robust — but each comes with a real cost I chose to avoid."

**Tradeoff table, if asked to compare:**

| | Current (keyword list) | NLP library / LLM call |
|---|---|---|
| Speed | Microseconds, in-process | Slower — model inference or a network round-trip |
| Dependencies | None — plain PHP | New Composer package, or reliance on OpenRouter |
| Reliability | Can never time out or rate-limit | LLM route inherits the free-tier's documented flakiness |
| Vocabulary coverage | Only words manually added to the list | Recognizes language patterns generally, not a fixed list |
| Best fit | A fast, always-available first pass | Higher accuracy, if the latency/cost is acceptable |

**Two concrete alternatives to name if pushed for specifics:**
1. A statistical language-detection library (e.g. `patrickschur/language-detection`) — trained on real text corpora, detects patterns instead of exact word matches.
2. Reuse the existing `IntentExtractor` LLM call to also classify language — no extra API call needed, but inherits that call's own free-tier timeout risk.

---
