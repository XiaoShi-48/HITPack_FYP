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
