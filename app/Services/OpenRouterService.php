<?php

namespace App\Services;

use App\Services\Chat\{
    LanguageService,
    DomainGuard,
    RuleResponder,
    ScenarioResponder,
    KnowledgeResponder,
    CartonQueryResponder,
    ProductRecommender,
    PromptBuilder,
    LLMClient,
    IntentExtractor,
    IntentClassifier,
    KnowledgeFallbackService
};

class OpenRouterService
{
    protected string $apiKey;

    public function __construct(
        protected LanguageService $lang,
        protected DomainGuard $guard,
        protected RuleResponder $rules,
        protected ScenarioResponder $scenario,
        protected CartonQueryResponder $cartonQuery,
        protected KnowledgeResponder $knowledge,
        protected ProductRecommender $products,
        protected PromptBuilder $prompt,
        protected LLMClient $llm,
        protected IntentExtractor $intentExtractor,
        protected SupabaseService $supabase,
        protected KnowledgeFallbackService $knowledgeFallback
    ) {
        $this->apiKey = config('openrouter.api.key');
    }

    public function chat(string $message, array $history = [], array $contextProducts = []): array
    {
        // A bare reply with no language signal of its own (e.g. "16oz" mid-Chinese-conversation) should
        // stay in whatever language the conversation was already in, not silently default to English.
        $lastTurn = !empty($history) ? end($history) : null;
        $fallbackLang = $lastTurn ? $this->lang->detect($lastTurn['content'] ?? '') : null;

        $lang = $this->lang->detect($message, $fallbackLang);
        $msg  = mb_strtolower(trim($message));

        if ($refusal = $this->guard->block($msg, $lang)) {
            return ['reply' => $refusal, 'products' => []];
        }

        // A compound message (2+ distinct topics — e.g. "show me cups AND do you deliver to Sabah AND
        // how do I pay") skips RuleResponder's early-return shortcut entirely, since answering only the
        // first matched topic and silently dropping the rest is worse than letting the full pipeline
        // (which has the same delivery/payment facts instructed as a fallback) address all of them.
        if (!IntentClassifier::isCompoundIntent($msg) && ($reply = $this->rules->respond($msg, $lang))) {
            return ['reply' => $reply, 'products' => []];
        }

        // "I own a café" describes a business, not a product — needs a guided follow-up, not semantic search.
        if ($scenario = $this->scenario->respond($message, $lang)) {
            // Route through business_categories the same way the LLM-generalized business path already
            // does, so ChatController builds chips matching the actually-recommended categories (e.g.
            // "Show me cups"/"Show me trays" for a café) instead of falling back to its generic default —
            // found this session that this hardcoded scenario path never got that treatment when it was
            // added for the LLM-generalized path.
            return ['reply' => $scenario['text'], 'products' => [], 'business_categories' => $scenario['category_hints']];
        }

        if ($carton = $this->cartonQuery->respond($message, $lang)) {
            return ['reply' => $carton['text'], 'products' => []];
        }

        // "Compare paper vs cornstarch material" is a materials/ingredients question, not a product
        // price comparison — checked first so "compare"/"vs" below doesn't misroute it into comparing
        // whatever unrelated product happened to still be in context (found this session that doing so
        // also confused the LLM into wrongly refusing the question as off-topic, since comparisonMode's
        // instructions assume real product data to compare, which a generic material question doesn't
        // have). Scoped strictly to HITPack's own catalog materials — comparing to a material we don't
        // use (e.g. "vs plastic") is still handled fine by the existing knowledge/domain-scope path below.
        $catalogMaterials = ['cornstarch', 'corn starch', 'bagasse', 'kraft paper', 'paper', 'pla'];
        $mentionedMaterials = array_filter($catalogMaterials, fn ($m) => str_contains($msg, $m));
        $isMaterialComparisonQuestion = count($mentionedMaterials) >= 2
            && (bool) preg_match('/\b(compare|vs\.?|versus|difference between|which is (more|better))\b/i', $msg);

        // "Which one is better value?" / "compare these" style follow-ups about products already shown
        // need the actual price/pcs data from context (not a fresh semantic re-search that might drift
        // to different products), and the LLM needs explicit permission to cite real figures — normally
        // forbidden — to actually answer instead of deflecting with generic "here's how you'd calculate it" advice.
        $isComparisonQuestion = !$isMaterialComparisonQuestion && ((bool) preg_match(
            '/\b(which\s+(one|is|cup|item|product)|better\s+value|worth\s+it|good\s+deal|more\s+worth|compare)\b/iu',
            $message
        ) || (bool) preg_match('/(哪个|哪一个|比较|划算|物有所值)/u', $message));

        if ($isComparisonQuestion && !empty($contextProducts)) {
            $categories = $this->supabase->getCategories();
            $system = $this->prompt->system($contextProducts, $lang, $categories, null, null, true);
            $messages = $this->prompt->messages($system, $history, $message);

            $reply = $this->buildReply($messages, $contextProducts, $lang, $message);

            // Deterministic stock-status note — comparisonMode's product list (PromptBuilder::system())
            // deliberately gives the LLM only name/price/pcs-per-carton, no stock data, so it has no way
            // to know a compared product is unavailable. Found this session that it then confidently
            // recommended ordering an item already confirmed out-of-stock earlier in the SAME
            // conversation. Appended as a correction rather than trusted to a prompt rule, since the LLM
            // has no way to honor a rule about data it was never given in the first place.
            $outOfStockNames = array_values(array_filter(array_map(
                fn ($p) => (array_key_exists('stock_quantity', $p) && (int) $p['stock_quantity'] <= 0) ? $p['name'] : null,
                $contextProducts
            )));

            if (!empty($outOfStockNames)) {
                $list = implode(', ', $outOfStockNames);
                $reply .= "\n\n" . match ($lang) {
                    'ms' => "Nota: {$list} kini kehabisan stok.",
                    'zh' => "注意：{$list} 目前缺货。",
                    default => "Note: {$list} is currently out of stock.",
                };
            }

            return [
                'reply' => $reply,
                'products' => $contextProducts,
            ];
        }

        // Deterministic home-vs-industrial composting answer — checked BEFORE canAnswer() below,
        // because a question like "is bagasse compostable at home or only industrial" contains the
        // literal word "bagasse", which canAnswer() matches on and would otherwise answer with the flat
        // generic material definition, completely ignoring the actual home/industrial question asked.
        // Same reasoning as the microwave-safety block further down: this is a well-defined,
        // high-value factual question where a per-material hardcoded answer is more reliable than
        // routing it through the generic knowledge base or a web-search/LLM synthesis step.
        // No \b around "kompos" — Malay prefixes/suffixes attach directly to the root with no space
        // (e.g. "dikomposkan"), so a word-boundary match misses every inflected form and only catches
        // the bare root itself.
        $hasCompostWord = (bool) preg_match('/\bcompost\w*\b/i', $message)
            || (bool) preg_match('/kompos/iu', $message)
            || str_contains($message, '堆肥');
        $hasHomeOrIndustrialWord = (bool) preg_match('/\b(home|backyard|industrial|commercial)\b/i', $message)
            || (bool) preg_match('/\b(rumah|industri|komersial)\b/iu', $message)
            || str_contains($message, '家庭') || str_contains($message, '工业') || str_contains($message, '商业');

        if ($hasCompostWord && $hasHomeOrIndustrialWord) {
            $materials = [];

            if (!empty($contextProducts[0]['name'])) {
                $contextMaterial = $this->extractMaterialFromName($contextProducts[0]['name']);
                if ($contextMaterial !== null) {
                    $materials[] = $contextMaterial;
                }
            }

            if (empty($materials)) {
                foreach (['bagasse', 'corn starch', 'kraft paper', 'pla', 'wood', 'molded pulp', 'paper'] as $candidate) {
                    if (str_contains($msg, $candidate) || ($candidate === 'pla' && preg_match('/\bpla\b/i', $msg))) {
                        $materials[] = $candidate === 'pla' ? 'PLA' : $candidate;
                    }
                }
            }

            if (empty($materials)) {
                $categoryForMaterial = $this->products->detectCategoryHint($message);
                if ($categoryForMaterial !== null) {
                    $materials = $this->getCategoryMaterials($categoryForMaterial);
                }
            }

            $facts = array_values(array_filter(array_map(
                fn ($m) => $this->materialCompostingFact($m, $lang),
                $materials
            )));

            if (!empty($facts)) {
                if (count($facts) === 1) {
                    $reply = mb_strtoupper(mb_substr($facts[0], 0, 1)) . mb_substr($facts[0], 1);
                } else {
                    $intro = match ($lang) {
                        'ms' => 'Bergantung pada bahan:',
                        'zh' => '取决于材质：',
                        default => 'Depends on the material:',
                    };
                    $reply = $intro . "\n" . implode("\n", array_map(
                        fn ($f) => '- ' . mb_strtoupper(mb_substr($f, 0, 1)) . mb_substr($f, 1),
                        $facts
                    ));
                }

                return [
                    'reply' => $reply,
                    'products' => $contextProducts,
                ];
            }
        }

        if ($this->knowledge->canAnswer($msg)) {
            return [
                'reply' => $this->knowledge->answer($lang, $msg),
                'products' => $this->attachMaterialProducts($this->knowledge->topicFor($msg)),
            ];
        }

        // Deterministic microwave-safety answer — bypasses Tavily/LLM entirely for this specific,
        // well-defined question type. Found this session that even with the material correctly
        // identified and the query properly grounded, the web-search + LLM-judgment steps downstream
        // remained genuinely unreliable — sometimes a clean grounded answer, sometimes a hedge,
        // regardless of how good the retrieval was. That unreliability lives in steps this fix can't
        // reach, so the only way to guarantee a consistent answer is to skip them entirely for this
        // question, same reasoning as the existing payment/shipping/pricing rules.
        if (preg_match('/\bmicrowave\b/i', $message)) {
            $materials = [];

            if (!empty($contextProducts[0]['name'])) {
                $contextMaterial = $this->extractMaterialFromName($contextProducts[0]['name']);
                if ($contextMaterial !== null) {
                    $materials[] = $contextMaterial;
                }
            }

            if (empty($materials)) {
                $categoryForMaterial = $this->products->detectCategoryHint($message);
                if ($categoryForMaterial !== null) {
                    $materials = $this->getCategoryMaterials($categoryForMaterial);
                }
            }

            $facts = array_values(array_filter(array_map(
                fn ($m) => $this->materialMicrowaveFact($m, $lang),
                $materials
            )));

            if (!empty($facts)) {
                if (count($facts) === 1) {
                    $reply = mb_strtoupper(mb_substr($facts[0], 0, 1)) . mb_substr($facts[0], 1);
                } else {
                    $intro = match ($lang) {
                        'ms' => 'Bergantung pada bahan:',
                        'zh' => '取决于材质：',
                        default => 'Depends on the material:',
                    };
                    $reply = $intro . "\n" . implode("\n", array_map(
                        fn ($f) => '- ' . mb_strtoupper(mb_substr($f, 0, 1)) . mb_substr($f, 1),
                        $facts
                    ));
                }

                return [
                    'reply' => $reply,
                    'products' => $contextProducts,
                ];
            }
        }

        // Not a static topic, but still a genuine question — escalate to knowledge_cache/Tavily before falling to generic search.
        if ($this->knowledge->canAnswerGenerically($msg)) {
            // A question about "your/our/these" containers/cups/etc. is asking about OUR actual
            // material, not containers in general — searching the raw question alone (e.g. "can your
            // containers go in the microwave") gives Tavily nothing to ground on, so it can only return
            // generic "check the label" advice. Ground the search in the real material instead: the
            // specific product already in view if there is one, otherwise the category's dominant
            // catalog material — so the web search (and therefore the answer) is actually about what we
            // sell, not containers in the abstract.
            $tavilyQuery = $message;
            if (preg_match('/\b(your|our|these|this|company)\b/i', $message)) {
                $material = null;

                if (!empty($contextProducts[0]['name'])) {
                    $material = $this->extractMaterialFromName($contextProducts[0]['name']);
                }

                if ($material === null) {
                    $categoryForMaterial = $this->products->detectCategoryHint($message);
                    if ($categoryForMaterial !== null) {
                        $categoryMaterials = $this->getCategoryMaterials($categoryForMaterial);
                        if (!empty($categoryMaterials)) {
                            $material = implode(', ', $categoryMaterials);
                        }
                    }
                }

                if ($material !== null) {
                    $tavilyQuery = "{$message} (our products in this category are made from: {$material} — no other material)";
                }
            }

            $externalKnowledge = $this->knowledgeFallback->resolve($tavilyQuery, $lang);

            if ($externalKnowledge !== null) {
                // A near-identical question already answered in this exact language — reuse that
                // phrased reply directly. Skips the LLM call entirely (and the free-tier timeout /
                // paid-fallback latency that comes with it), not just the web search.
                if ($externalKnowledge['exact']) {
                    return [
                        'reply' => $externalKnowledge['content'],
                        'products' => [],
                    ];
                }

                $categories = $this->supabase->getCategories();
                $system = $this->prompt->system([], $lang, $categories, null, $externalKnowledge);
                $messages = $this->prompt->messages($system, $history, $message);

                $reply = $this->stripContradictoryDisclaimer($this->buildReply($messages, [], $lang, $message));

                $this->knowledgeFallback->rememberReply($tavilyQuery, $reply, $lang, $externalKnowledge['source']);

                return [
                    'reply' => $reply,
                    'products' => [],
                ];
            }

            // No cached answer AND Tavily found nothing — do NOT let the LLM freely improvise a factual answer with zero grounding (this is exactly how it previously hallucinated "borosilicate glass" advice). Say so honestly instead.
            return [
                'reply' => match ($lang) {
                    'ms' => 'Maaf, saya tiada maklumat khusus mengenai itu buat masa ini. Bolehkah anda tanya tentang produk kami secara khusus?',
                    'zh' => '抱歉，我目前没有关于这个的具体资料。您可以问我关于我们产品的具体问题吗？',
                    default => "Sorry, I don't have specific information on that right now. Could you ask about our products directly instead?",
                },
                'products' => [],
            ];
        }

        $hasOtherIntent = (bool) preg_match(
            '/\b(lid|lids|tray|trays|compare|comparison|vs|alternative|similar|matching|instead|other|different|cheaper)\b/i',
            $message
        );

        if (!$hasOtherIntent && preg_match('/\b([A-Z]{2,}-[A-Z0-9]+-\d+)\b/i', $message, $codeMatch)) {
            $exact = $this->supabase->getProductByCode(strtoupper($codeMatch[1]));

            if ($exact) {
                $categories = $this->supabase->getCategories();
                $system = $this->prompt->system([$exact], $lang, $categories);
                $messages = $this->prompt->messages($system, $history, $message);

                return [
                    'reply' => $this->buildReply($messages, [$exact], $lang, $message),
                    'products' => [$exact],
                ];
            }
        }

        // "I own/run a ..." — checked on its own so the business-scenario branch below can require it on the CURRENT message, not just trust whatever the LLM inferred from blended history.
        $isOwnershipLanguage = (bool) preg_match('/\b(i\s+(?:own|run|have|operate|sell|manage|do|offer|provide)|we\s+(?:own|run|have|operate|sell|manage|do|offer|provide)|owner|my\s+(?:business|shop|stall|store)\s+(?:is|does|sells)|saya\s+(?:ada|jual|memiliki|uruskan)|我(?:开|卖|经营))\b/iu', $message);

        // "Show me X" / "cheapest X" are self-sufficient fresh requests — blending in the previous message would leak stale details like an old size into them. Continuations ("for hot water") still need it.
        // "I own/run a ..." is the same kind of fresh topic — without this, a business-scenario message inherits whatever size/price filter the previous unrelated turn left behind (e.g. a leftover "20oz" note showing up on "I own a flower shop").
        $isFreshBrowseRequest = (bool) preg_match(
            '/^\s*(show me|recommend|browse|what products|give me|list)\b/i',
            $message
        ) || (bool) preg_match('/\b(products?|items?)\b/i', $message)
            || IntentClassifier::isCheapestQuery($message)
            || $isOwnershipLanguage;

        $searchContext = $message;
        if (!empty($history) && !$isFreshBrowseRequest) {
            $lastUserMessage = collect($history)->where('role', 'user')->last();
            // The assistant's own last clarifying question often names the category explicitly (e.g.
            // "What type of containers do you need for the waffles?") — found this session that a reply
            // which doesn't actually answer that question (e.g. talks about size when asked about type)
            // can leave IntentExtractor with nothing to extract at all, and without this, the category
            // name from the assistant's own question was never even available to the semantic search or
            // the keyword-based category-hint fallback. Capped short since it's only meant to catch a
            // brief clarifying question, not dilute the search with a long product-listing reply.
            $lastAssistantMessage = collect($history)->where('role', 'assistant')->last();
            $assistantHint = $lastAssistantMessage ? mb_substr($lastAssistantMessage['content'] ?? '', 0, 150) : '';

            $searchContext = trim($assistantHint . ' ' . ($lastUserMessage['content'] ?? '') . ' ' . $message);
        }

        // Safety valve: after 2+ clarifying questions in a row with no product ever actually shown,
        // stop asking and fall through to a best-effort search with whatever information is already
        // available, instead of risking another loop. General guard rather than another specific
        // phrasing exception — found this session that individual "customer didn't quite answer what
        // was asked" cases could always be patched one at a time, but new phrasings kept finding new
        // gaps in that approach; this caps the damage regardless of the specific wording involved.
        $recentAssistantContents = array_values(array_filter(array_map(
            fn ($turn) => ($turn['role'] ?? null) === 'assistant' ? ($turn['content'] ?? '') : null,
            $history
        )));
        $lastTwoAssistantTurns = array_slice($recentAssistantContents, -2);
        $hasAskedTooManyClarifications = count($lastTwoAssistantTurns) >= 2
            && collect($lastTwoAssistantTurns)->every(fn ($c) => str_ends_with(trim($c), '?'));

        // Deterministic cup-size ask — doesn't depend on LLM/quota availability like it used to.
        if (!$hasAskedTooManyClarifications && $this->needsCupSizeClarification($message, $history)) {
            return [
                'reply' => match ($lang) {
                    'ms' => 'Saiz berapa (ml atau oz) yang anda perlukan untuk cawan ini?',
                    'zh' => '您需要多大尺寸（毫升或盎司）的杯子？',
                    default => 'What size (in ml or oz) do you need for the cup?',
                },
                'products' => [],
            ];
        }

        // A message that already names a real catalog category AND a concrete quantity (e.g. "need
        // bowls for 300 pax event") is a direct product request, not a business description — it should
        // go straight to recommendation/carton math like "Cups for 2400 pax" does, not detour through
        // any clarification/scenario follow-up, even if the model's own classifier judged otherwise.
        // Computed before the IntentExtractor call below (pure regex over the message) so it can guard
        // BOTH the needs_clarification short-circuit right below AND the is_business_scenario branch
        // further down — found this session that only gating the latter left the former free to still
        // hijack a direct "category + quantity" request (e.g. "need bowls for 300 pax event" sometimes
        // got derailed into "How many items will go in each bowl?" instead of the carton-math
        // recommendation this check was meant to guarantee).
        // "orang" is Malay for "person/people" (e.g. "perlukan mangkuk untuk 4000 orang") — without it,
        // the same guard this line exists for would silently fail to fire for the Malay equivalent of
        // "need bowls for 300 pax event", reopening the exact clarification-hijack bug fixed above.
        $isDirectCategoryRequest = $this->products->detectCategoryHint($message) !== null
            && (bool) preg_match('/\d+\s*(pcs|pieces|units|pax|people|person|orang)\b/i', $message);

        // Same idea as $isDirectCategoryRequest above, for a plain budget question (e.g. "budget rm500
        // je apa boleh dapat") — a price ceiling alone is already answerable directly by filtering the
        // catalog, it doesn't need "clarification" the way an actual ambiguous product detail does.
        // Found this session that this exact message got hijacked by needs_clarification often enough
        // to make the budget question effectively unanswerable, since it has no category to trip
        // $isDirectCategoryRequest above and so wasn't covered by that guard.
        $hasPriceOnlyIntent = (bool) preg_match('/\b(?:under|below|less than|bawah|rm)\s*(?:rm)?\s*\d+\b/i', $message);

        // A message naming 2+ real catalog categories directly (e.g. "containers without compartment
        // and the biggest size of cup you have") is a compound direct product request, not a business
        // description — same reasoning as $isDirectCategoryRequest above, just without requiring an
        // explicit quantity number too. Found this session that this exact kind of message was
        // inconsistently hijacked into the business-scenario follow-up ("How many units of each do you
        // need per month?") instead of actually searching for the named categories.
        $isMultiCategoryDirectRequest = count($this->products->detectAllCategoryHints($message)) >= 2;

        // A "biggest/smallest/medium size you have" reply is a complete, specific answer to whatever
        // size question was just asked — same reasoning as the other direct-request bypasses above.
        // Found this session that this kept getting routed back into ANOTHER business-scenario
        // follow-up question (once even repeating the exact same question verbatim) instead of treating
        // it as resolved information and proceeding to an actual product search.
        $isSizeTierAnswer = IntentClassifier::isBiggestQuery($message)
            || IntentClassifier::isSmallestQuery($message)
            || IntentClassifier::isMediumQuery($message);

        // "Do you have 5 compartments?" is a direct, answerable question about the catalog — check
        // whether it can actually be satisfied first, don't detour into another clarification. Found
        // this session that IntentExtractor didn't even extract compartment_max from this exact
        // phrasing, defaulting instead to its generic "how many items go in the box" clarification —
        // the customer's direct question was never actually answered.
        $compartmentAskedFor = null;
        if (preg_match('/\b(\d+)\s*compartments?\b/i', $message, $compartmentMatch)) {
            $compartmentAskedFor = (int) $compartmentMatch[1];
        }

        // "What do you have?" / "what do you sell?" is a request to browse the whole catalog, not a
        // missing detail — same reasoning as the other direct-request bypasses above. Found this
        // session that IntentExtractor inconsistently classified this as needing clarification despite
        // explicit prompt examples telling it not to (unlike a bare "I need packaging", which genuinely
        // does need it) — a deterministic check here guarantees it regardless of that judgment call.
        $isBrowseEverythingRequest = (bool) preg_match(
            '/\b(what (?:do you have|do you sell|products? do you (?:have|offer|sell))|show me everything|apa (?:yang )?(?:awak|kamu) (?:ada|jual)|你们卖什么)\b/iu',
            $message
        );

        // Same fresh-browse-request rule as the filters below — otherwise IntentExtractor can carry over needs_clarification/is_business_scenario from an unrelated earlier turn (e.g. "show me containers" inheriting a compartment question from a much older kimchi/rice conversation).
        $intentData = $this->intentExtractor->extract($message, $isFreshBrowseRequest ? [] : $history, $lang);

        // If Intent Extraction already had to fall back to the paid model, free tier is very likely
        // still failing a few hundred milliseconds later — skip straight to paid for Reply Synthesis
        // too, instead of paying the same ~6s free-tier timeout twice in one turn.
        $skipFreeTierForReply = !empty($intentData['_used_paid_fallback']);
        if (!$isDirectCategoryRequest && !$hasPriceOnlyIntent && !$isMultiCategoryDirectRequest && !$isSizeTierAnswer && !$isBrowseEverythingRequest && $compartmentAskedFor === null && !$hasAskedTooManyClarifications && !empty($intentData['needs_clarification']) && !empty($intentData['clarification_question'])) {
            return [
                'reply' => $intentData['clarification_question'],
                'products' => [],
            ];
        }

        // Business types outside ScenarioResponder's fixed list — reuses the same IntentExtractor call above, no extra quota cost.
        // No deterministic ownership-language gate here (tried that; real phrasings like "mamak stall owner here" or "office pantry, want to stock..." don't match any fixed pattern, and the list of ways to describe a business is unbounded). The stale-context risk this was guarding against is instead handled at the root: IntentExtractor never sees history for a fresh-browse-style message ($isFreshBrowseRequest below), so it can't inherit is_business_scenario from an unrelated earlier turn.
        // Deliberately NOT gated by !$hasPriceOnlyIntent — that guard exists for a PURE price question
        // ("budget rm500 je apa boleh dapat") which is directly answerable by filtering the catalog. But
        // found this session that a message combining a budget WITH a business description ("budget
        // rm500 saya nak beli untuk kedai, ada apa recommend?") got the whole business-scenario branch
        // skipped just because a price appeared, falling through to an unfocused categoryless search
        // (business_categories never applied), while the reply LLM then improvised its own clarifying
        // question over those weak results anyway — a real business description should still get its
        // proper follow-up regardless of a co-occurring budget; price_max still carries into whatever
        // search eventually happens once the customer answers.
        if (!empty($intentData['is_business_scenario']) && !$isDirectCategoryRequest && !$isMultiCategoryDirectRequest && !$isSizeTierAnswer && $compartmentAskedFor === null && !$hasAskedTooManyClarifications) {
            // The model sometimes fills business_follow_up correctly but leaves business_categories empty
            // (e.g. "I own a flower shop, need wrapping") — fall back to the prompt's own documented
            // non-food default (Carry Bags) instead of silently dropping the whole scenario branch.
            $businessCategories = !empty($intentData['business_categories'])
                ? (array) $intentData['business_categories']
                : ['Carry Bags'];

            $categories = implode(', ', $businessCategories);
            $followUp = $intentData['business_follow_up'] ?? '';

            // Deterministic safety net for the "ask about all named items together" instruction in
            // IntentExtractor's prompt — measured this session that the model only actually follows it
            // roughly 2/3 of the time on its own. When business_items lists 2+ distinct items and the
            // model's own follow-up text didn't actually mention one, append a plain question for it
            // here instead of trusting the prompt instruction alone to hold every single time.
            $businessItems = array_values(array_filter((array) ($intentData['business_items'] ?? [])));
            if (count($businessItems) >= 2) {
                foreach ($businessItems as $item) {
                    if (stripos($followUp, $item) === false) {
                        $followUp = trim($followUp . ' ' . match ($lang) {
                            'ms' => "Dan apakah pembungkusan yang anda perlukan untuk {$item}?",
                            'zh' => "另外，{$item}需要什么包装？",
                            default => "And what packaging do you need for the {$item}?",
                        });
                    }
                }
            }

            // Don't repeat "we'd typically recommend: X" on every follow-up turn of the SAME scenario
            // conversation — found this session that this fired on every single reply (category answer,
            // then quantity, then cup type), each one re-stating the same categories verbatim, which
            // read as robotic/broken. Detected by checking whether ANY earlier assistant turn already
            // gave that same preamble — checking only the immediately preceding turn isn't enough,
            // since once suppressed there, that turn's own reply no longer contains the phrase either,
            // making the very next turn wrongly conclude the scenario was never introduced and repeat
            // it again, flip-flopping on/off every other turn.
            $alreadyIntroducedScenario = collect($history)
                ->where('role', 'assistant')
                ->contains(fn ($turn) => (bool) preg_match(
                    '/(we\'?d typically recommend|kami biasanya cadangkan|我们通常建议)/iu',
                    $turn['content'] ?? ''
                ));

            $text = $alreadyIntroducedScenario
                ? $followUp
                : match ($lang) {
                    'ms' => "Bagus! Untuk perniagaan ini, kami biasanya cadangkan: {$categories}.\n\n{$followUp}",
                    'zh' => "很好！对于这类业务，我们通常建议：{$categories}。\n\n{$followUp}",
                    default => "Great! For this kind of business, we'd typically recommend: {$categories}.\n\n{$followUp}",
                };

            return [
                'reply' => trim($text),
                'products' => [],
                'business_categories' => $businessCategories,
            ];
        }

        // Same fresh-browse-request rule as above — don't inherit a stale price/size filter.
        $extractedFilters = $this->parseSearchFilters($message, $isFreshBrowseRequest ? [] : $history);

        if (!empty($intentData['price_max']) && is_numeric($intentData['price_max'])) {
            $extractedFilters['price_max'] = $intentData['price_max'];
        }
        if (!empty($intentData['categories']) && is_array($intentData['categories'])) {
            $extractedFilters['categories'] = $intentData['categories'];
        }
        if (!empty($intentData['search_term'])) {
            $extractedFilters['search_term'] = $intentData['search_term'];
        }
        if (isset($intentData['compartment_max']) && $intentData['compartment_max'] !== null) {
            $extractedFilters['compartment_max'] = $intentData['compartment_max'];
        }
        // Trust the direct regex extraction over intentData here — found this session that
        // IntentExtractor didn't reliably fill compartment_max for a direct "do you have N
        // compartments?" question at all, so this only had a value to fall back on when the LLM missed
        // it entirely. Compartments only exist on Containers, so lock the category too — a bare
        // "5 compartments?" question has no other category word for the search to go on.
        if ($compartmentAskedFor !== null) {
            $extractedFilters['compartment_max'] = $compartmentAskedFor;
            if (empty($extractedFilters['categories'])) {
                $extractedFilters['categories'] = ['Containers'];
            }
        }
        // Guards against IntentExtractor misreading a bare number that isn't a size at all as one — found
        // this session that "budget rm500 je apa boleh dapat" (a pure price question, no size mentioned)
        // got size_ml: 500 / size_oz: 16 filled in anyway, confusing "rm500" for "500ml". Only trust the
        // model's size fields when the customer's own message actually contains a literal unit.
        $messageStatesUnit = (bool) preg_match('/\d+\s*(?:ml|oz|mm)\b/i', $message);

        // Both set means IntentExtractor itself converted between units for this request (e.g. customer
        // said "500ml", model also filled size_oz: 16 as the rounded equivalent) — used below to tell
        // the customer the match came from a unit conversion, instead of leaving that explanation to the
        // LLM's own narrative (found this session that it inconsistently either omitted it, got it
        // right, or even claimed no matching product existed despite one being attached).
        // Only counts when the customer's OWN message actually said ml — IntentExtractor redundantly
        // back-fills the other field too (e.g. customer says "16oz", model also fills size_ml: 500 as
        // its own rounding), which the comment at the size_oz/size_ml preference below already
        // documents. Found this session that a customer typing "16oz" directly — an exact catalog
        // match needing no conversion at all — still got told "500ml is closest to our 16oz size", a
        // conversion that never actually happened from the customer's own phrasing.
        $messageStatedMl = (bool) preg_match('/\d+\s*ml\b/i', $message);
        $messageStatedOz = (bool) preg_match('/\d+\s*oz\b/i', $message);

        $sizeWasUnitConverted = $messageStatedMl && !$messageStatedOz
            && isset($intentData['size_oz']) && $intentData['size_oz'] !== null
            && isset($intentData['size_ml']) && $intentData['size_ml'] !== null;
        $convertedFromMl = $sizeWasUnitConverted ? $intentData['size_ml'] : null;
        $convertedToOz = $sizeWasUnitConverted ? $intentData['size_oz'] : null;

        // Prefer IntentExtractor's unit-aware size (converts ml<->oz, rounds up) over parseSearchFilters()'s raw regex guess, so they don't disagree.
        if (
            $messageStatesUnit && (
                (isset($intentData['size_oz']) && $intentData['size_oz'] !== null) ||
                (isset($intentData['size_ml']) && $intentData['size_ml'] !== null) ||
                (isset($intentData['size_mm']) && $intentData['size_mm'] !== null)
            )
        ) {
            unset($extractedFilters['size_oz'], $extractedFilters['size_ml'], $extractedFilters['size_mm']);

            // IntentExtractor sometimes fills BOTH size_oz and size_ml as it converts one to the other (e.g. "16oz" -> also sets size_ml: 500 as its rounded equivalent) — filterBySize()'s own oz->ml math (1oz = 30ml) uses 480 for 16oz, so trusting the model's separately-rounded 500ml would falsely mark an exact 16oz match as "downsized". Prefer size_oz when both are present so the unit the customer actually said wins, and it stays consistent with filterBySize()'s own conversion.
            if (isset($intentData['size_oz']) && $intentData['size_oz'] !== null) {
                $extractedFilters['size_oz'] = $intentData['size_oz'];
            } elseif (isset($intentData['size_ml']) && $intentData['size_ml'] !== null) {
                $extractedFilters['size_ml'] = $intentData['size_ml'];
            }
            if (isset($intentData['size_mm']) && $intentData['size_mm'] !== null) {
                $extractedFilters['size_mm'] = $intentData['size_mm'];
            }
        }

        // Pass filters alongside the context query — split across categories when 2+ were named (e.g.
        // "containers without compartment and the biggest size of cup you have"), since
        // ProductRecommender only ever searches ONE category per call. Found this session that using
        // just categories[0] silently dropped every other named category from a compound request, while
        // the LLM's own narrative confidently claimed to have found all of them anyway. Capped to 2 per
        // category so a 2-3 category compound request doesn't flood the reply with too many cards.
        $requestedCategories = (array) ($extractedFilters['categories'] ?? []);

        // Whether a size filter currently in $extractedFilters was actually established for Cups
        // specifically — checked directly against conversation history rather than trusting this
        // turn's category count, since the LLM doesn't reliably re-list every category involved in a
        // multi-category conversation on every turn (found this session: the exact same "cups AND
        // containers" conversation returned categories: ["Cups","Containers"] on one run and just
        // ["Containers"] on an identical retry, silently disabling the multi-category size-stripping
        // fix below whenever that happened). Scans EVERY assistant turn, not just the most recent one —
        // the cup-size question is usually 2+ turns back by the time a later, container-specific
        // question is what's actually being answered right now, so checking only the last turn missed
        // it entirely.
        $sizeWasForCups = false;
        foreach ($history as $turn) {
            if (($turn['role'] ?? null) !== 'assistant') {
                continue;
            }
            $turnMsg = mb_strtolower($turn['content'] ?? '');
            if (preg_match('/\b(cup|cawan|杯)\b/u', $turnMsg) && preg_match('/\b(size|oz|ml)\b/i', $turnMsg)) {
                $sizeWasForCups = true;
                break;
            }
        }

        if (count($requestedCategories) >= 2) {
            $products = [];
            foreach ($requestedCategories as $category) {
                $perCategoryFilters = array_merge($extractedFilters, ['categories' => [$category]]);
                // search_term was extracted for a single focal item (e.g. "bowl") and likely only
                // matches one of the categories well — dropping it for the split search avoids biasing
                // every category toward whichever one it happened to describe, relying instead on the
                // category lock and searchContext's own text (which names both) for relevance.
                unset($perCategoryFilters['search_term']);
                // Same reasoning applies to size — found this session that a cup size ("10oz cup" ->
                // size_ml: 300) was being reused verbatim as the target size for a Containers search in
                // the same compound request, producing a nonsense "our smallest is 400ml" result for a
                // container the customer never gave any capacity for. A size extracted for one focal
                // item shouldn't constrain every other category in the same compound request either,
                // unless that category is Cups (the category the oz/ml size is almost always about).
                $categorySearchContext = $searchContext;
                if ($category !== 'Cups') {
                    unset($perCategoryFilters['size_oz'], $perCategoryFilters['size_ml'], $perCategoryFilters['size_mm']);
                    // The size filters above stop a cup's oz/ml from constraining a different category's
                    // results, but the raw searchContext text is shared across every category in this
                    // loop too — found this session that a lingering "10oz" mention in the text still
                    // biased Containers' semantic search toward small oz-sized items (sauce cups) over
                    // appropriately-sized bowls, even with the size filter itself correctly removed.
                    $categorySearchContext = $this->stripCupLanguage($categorySearchContext);
                }
                $products = array_merge(
                    $products,
                    array_slice($this->products->recommend($categorySearchContext, $perCategoryFilters), 0, 2)
                );
            }
        } else {
            $singleCategoryFilters = $extractedFilters;
            $singleCategorySearchContext = $searchContext;

            // Same fix as the multi-category loop above, for when this turn's extraction only
            // named one category (typically the one the current message is actually answering about)
            // but the size filter it's still carrying was actually established for Cups earlier.
            if (($requestedCategories[0] ?? null) !== 'Cups' && $sizeWasForCups) {
                unset($singleCategoryFilters['size_oz'], $singleCategoryFilters['size_ml'], $singleCategoryFilters['size_mm']);
                $singleCategorySearchContext = $this->stripCupLanguage($singleCategorySearchContext);
            }

            $products = $this->products->recommend($singleCategorySearchContext, $singleCategoryFilters);
        }

        // Deterministic "our largest size is X" notice — never depends on the LLM remembering to mention the requested size wasn't available.
        $sizeExceedsNote = $this->buildSizeExceedsNote($products, $lang);

        // Deterministic "closest match via unit conversion" notice — only for the case sizeExceedsNote
        // doesn't already cover (a downsized substitute explains itself via that note instead).
        // The oz figure is read off the actual matched product, NOT $convertedToOz (IntentExtractor's
        // own raw ml/30 arithmetic) — found this session that those two disagree whenever the naive
        // conversion lands on a size we don't carry (e.g. "300ml" -> 10oz, but filterBySize()'s real
        // distance check against actual catalog volumes correctly matches the 12oz cup instead),
        // producing a reply that names one size while showing a card for another.
        $actualMatchedOz = null;
        if (!empty($products) && preg_match('/(\d+)\s*oz\b/i', $products[0]['name'] ?? '', $ozMatch)) {
            $actualMatchedOz = (int) $ozMatch[1];
        }

        $sizeConvertedNote = (!$sizeExceedsNote && $sizeWasUnitConverted && !empty($products) && $actualMatchedOz !== null)
            ? $this->buildSizeConvertedNote($convertedFromMl, $actualMatchedOz, $lang)
            : null;

        // Deterministic "our smallest size is X" notice — the mirror-image gap of sizeExceedsNote
        // above. Found this session that asking for "5oz" (below our smallest 8oz cup) silently
        // returned the 8oz cup with a reply implying it matched the request, never telling the
        // customer that 8oz is actually BIGGER than what they asked for and nothing smaller exists —
        // filterBySize()'s own '_downsized' flag is false here (8oz genuinely isn't smaller than the
        // request), so neither sizeExceedsNote nor sizeConvertedNote ever catches this case.
        $sizeUndersizedNote = (!$sizeExceedsNote && !$sizeConvertedNote)
            ? $this->buildSizeUndersizedNote($products, $lang)
            : null;

        // Deterministic "our largest option has X compartments" notice for a direct "do you have N
        // compartments?" question when N exceeds what we actually carry — mirrors the size-exceeds note
        // above for the same reason: never depends on the LLM remembering to state a limit it wasn't
        // even given reliably in the first place (found this session it wasn't given at all).
        $compartmentExceedsNote = null;
        if (
            $compartmentAskedFor !== null
            && !empty($products)
            && preg_match('/(\d+)\s*compartment/i', $products[0]['name'] ?? '', $compartmentFoundMatch)
            && (int) $compartmentFoundMatch[1] < $compartmentAskedFor
        ) {
            $actualCompartments = (int) $compartmentFoundMatch[1];
            $compartmentExceedsNote = match ($lang) {
                'ms' => "Maaf, pilihan terbesar kami mempunyai {$actualCompartments} petak. Berikut adalah pilihan yang ada:",
                'zh' => "抱歉，我们最大的选择是{$actualCompartments}格。以下是现有的选项：",
                default => "Sorry, our largest option has {$actualCompartments} compartments. Here's what we have:",
            };
        }

        // ── SAUCE CUP UPSELL ── secondary, best-effort lookup, never blocks the main recommendation.
        // Fires when EITHER IntentExtractor judged it relevant for the current message, OR a wet/messy
        // food was mentioned recently in the conversation — found this session that a message like "I
        // need containers for kimchi and rice" correctly flags this on its own, but that turn triggers a
        // compartment CLARIFICATION question and returns before ever reaching this block; by the time a
        // product is actually recommended a few turns later (e.g. on "8oz"), the current message no
        // longer mentions kimchi at all, and even with full history available the model didn't
        // reliably re-flag it from a turn several messages back. Scoped to the last 10 messages (not
        // the full persisted history, which spans days/accounts) so an old, unrelated mention of these
        // words doesn't keep resurfacing this suggestion indefinitely.
        // Also requires $products (the main recommendation just above) to be non-empty — found this
        // session that this fired on a totally unrelated, generic "What products do you have?" catalog
        // overview (0 main products) just because "kimchi" was still within the 10-message window from
        // an earlier, unrelated part of the same persisted conversation. The suggestion only makes sense
        // attached to an actual specific product recommendation, never a topic-less catalog browse.
        $wetFoodKeywords = ['kimchi', 'achar', 'acar', 'pickle', 'pickles', 'gravy', 'dipping sauce', 'kuah', 'sos', '泡菜', '酸菜', '酱汁', '蘸酱'];
        $recentTurnsText = mb_strtolower($message . ' ' . collect($history)->slice(-10)->pluck('content')->implode(' '));
        $recentWetFoodMention = (bool) array_filter($wetFoodKeywords, fn ($kw) => str_contains($recentTurnsText, $kw));

        $sauceCupReason = null;
        if (!empty($products) && (!empty($intentData['suggest_sauce_cup']) || $recentWetFoodMention)) {
            $sauceCupProducts = $this->products->recommend('sauce cup', [
                'categories' => ['Containers'],
                'search_term' => 'sauce cup',
            ]);

            if (!empty($sauceCupProducts)) {
                // Cap to 2 — a light nudge, not a second result set competing with the main recommendation.
                $sauceCupProducts = array_slice($sauceCupProducts, 0, 2);

                // Falls back to a generic reason when the deterministic recent-mention check is what
                // fired (not IntentExtractor itself this turn), since in that case it has no custom
                // sauce_cup_reason of its own to offer.
                $sauceCupReason = $intentData['sauce_cup_reason'] ?? match ($lang) {
                    'ms' => 'sesuai untuk kandungan berkuah atau berair supaya tidak bercampur',
                    'zh' => '适合装有汤汁或湿润的配菜，避免与其他食物混合',
                    default => 'good for wet or saucy sides so they don\'t mix into the rest',
                };

                foreach ($sauceCupProducts as &$sc) {
                    $sc['is_addon'] = true;
                    $sc['addon_reason'] = $sauceCupReason;
                }
                unset($sc);

                // Don't duplicate a sauce cup already in the main results.
                $existingCodes = array_column($products, 'code');
                $sauceCupProducts = array_values(array_filter(
                    $sauceCupProducts,
                    fn ($p) => !in_array($p['code'] ?? null, $existingCodes, true)
                ));

                $products = array_merge($products, $sauceCupProducts);
            }
        }

        // When the deterministic size-exceeded note above already fires, skip the LLM for the
        // narrative sentence entirely instead of trusting it to honor a "don't repeat this fact"
        // instruction — confirmed live this session that the free-tier model still restates the
        // same unavailability in its own words despite that prompt rule, producing a duplicated
        // message. Same remediation already used for the payment/shipping rules.
        if ($sizeExceedsNote || $sizeConvertedNote || $sizeUndersizedNote || $compartmentExceedsNote) {
            // All three notes already introduce the product being shown — this just needs to ask the
            // next question, not re-describe the product a second time.
            $reply = match ($lang) {
                'ms' => 'Berapa banyak karton yang anda perlukan?',
                'zh' => '您需要多少箱？',
                default => 'How many cartons would you like?',
            };
        } else {
            $categories = $this->supabase->getCategories();
            $system = $this->prompt->system($products, $lang, $categories, $sauceCupReason);
            $messages = $this->prompt->messages($system, $history, $message);

            $reply = $this->buildReply($messages, $products, $lang, $message, $skipFreeTierForReply);
        }

        // Deterministic sauce-cup callout — the prompt asks the LLM to weave $sauceCupReason into its own reply, but that's not guaranteed (verified tonight: the LLM sometimes attaches the right products without explaining why). Appending it in code guarantees the customer always sees the reason.
        if ($sauceCupReason) {
            $reply .= match ($lang) {
                'ms' => "\n\n(Petua: {$sauceCupReason}.)",
                'zh' => "\n\n（小提示：{$sauceCupReason}。）",
                default => "\n\n(Tip: {$sauceCupReason}.)",
            };
        }

        $note = $sizeExceedsNote ?: ($sizeConvertedNote ?: ($sizeUndersizedNote ?: $compartmentExceedsNote));

        return [
            'reply' => $note ? "{$note}\n\n{$reply}" : $reply,
            'products' => $products,
        ];
    }

    // Fires only when filterBySize()/filterByDiameterMm() had to downsize because nothing met the requested size — tells the customer our largest instead of silently substituting a smaller item.
    // Skipped when the shortfall is only marginal (within 30ml, our own 1oz conversion unit) — e.g. a
    // customer asking for "500ml" is only 20ml over our 16oz (480ml) cup, which is the same real-world
    // size once you account for rounding, not a genuinely unavailable bigger size. Found this session
    // that treating that as "sorry, exceeds" produced a different (and contradictory-feeling) message
    // than the near-identical "300ml" case, which correctly fell through to the closest-match note
    // instead. A true oversize request (e.g. "20oz" / 600ml, 120ml over) still exceeds this tolerance
    // and keeps showing this note.
    protected function buildSizeExceedsNote(array $products, string $lang): ?string
    {
        if (empty($products) || empty($products[0]['_downsized'])) {
            return null;
        }

        if (($products[0]['_distance'] ?? PHP_INT_MAX) <= 30) {
            return null;
        }

        if (!preg_match('/(\d+)\s*(oz|ml|mm)\b/i', $products[0]['name'] ?? '', $m)) {
            return null;
        }

        $largest = $m[1] . $m[2];

        return match ($lang) {
            'ms' => "Maaf, saiz terbesar kami untuk ini ialah {$largest}. Berikut adalah pilihan terbesar yang ada:",
            'zh' => "抱歉，我们目前最大的尺寸是 {$largest}。以下是我们现有的最大选择：",
            default => "Sorry, our largest size for this is {$largest}. Here are the biggest options we have:",
        };
    }

    // Mirror image of buildSizeExceedsNote() above — fires when the customer asked for something
    // SMALLER than anything we carry, so the closest match had to be sized UP instead of down (e.g.
    // "5oz" -> our smallest is 8oz). filterBySize()'s '_downsized' flag is explicitly false in this
    // case (the match genuinely isn't smaller than requested), which is exactly why neither
    // buildSizeExceedsNote() nor buildSizeConvertedNote() ever catches it — this was a real gap where
    // the customer silently got a bigger item than asked for with no explanation at all. Same 30ml
    // tolerance as buildSizeExceedsNote() for a near-miss that's practically the same real-world size.
    protected function buildSizeUndersizedNote(array $products, string $lang): ?string
    {
        if (empty($products) || !array_key_exists('_downsized', $products[0]) || $products[0]['_downsized'] !== false) {
            return null;
        }

        if (($products[0]['_distance'] ?? 0) <= 30) {
            return null;
        }

        if (!preg_match('/(\d+)\s*(oz|ml|mm)\b/i', $products[0]['name'] ?? '', $m)) {
            return null;
        }

        $smallest = $m[1] . $m[2];

        return match ($lang) {
            'ms' => "Maaf, saiz terkecil kami untuk ini ialah {$smallest}. Berikut adalah pilihan terkecil yang ada:",
            'zh' => "抱歉，我们目前最小的尺寸是 {$smallest}。以下是我们现有的最小选择：",
            default => "Sorry, our smallest size for this is {$smallest}. Here are the smallest options we have:",
        };
    }

    // Fires when the customer's stated size was converted to our catalog's unit (e.g. "500ml" -> our
    // 16oz cup) and the match isn't a downsize (that case is already covered by buildSizeExceedsNote) —
    // states the conversion as fact instead of leaving the LLM to explain it, which was inconsistent
    // (sometimes correct, sometimes vague, occasionally even claiming no matching product existed
    // despite one being attached).
    protected function buildSizeConvertedNote(int|float $fromMl, int|float $toOz, string $lang): string
    {
        return match ($lang) {
            'ms' => "Saiz {$fromMl}ml paling hampir dengan saiz {$toOz}oz kami:",
            'zh' => "{$fromMl}ml 最接近我们的 {$toOz}oz 尺寸：",
            default => "{$fromMl}ml is closest to our {$toOz}oz size:",
        };
    }

    // Attaches real matching products to a static material-definition answer (e.g. "what is bagasse")
    // so a natural follow-up like "are they still available?" has something real to resolve against,
    // instead of a text-only reply with no product in context. Name-based lookup (not semantic search)
    // to stay precise — scoped to only the topics with one literal, exact material keyword that reliably
    // matches real product names; 'compostable'/'general' have no single product that specifically "is"
    // that concept any more than any other item, so attaching one there would just be an arbitrary card.
    protected function attachMaterialProducts(string $topic): array
    {
        $term = match ($topic) {
            'pla' => 'PLA',
            'bagasse' => 'Bagasse',
            default => null,
        };

        if ($term === null) {
            return [];
        }

        return $this->supabase->getProducts(3, ['q' => $term]);
    }

    // Hardcoded, zero-LLM microwave-safety fact per material — DRAFT WORDING, review before relying on
    // this for real customers. Based on general packaging-industry knowledge, not HITPack-specific lab
    // testing, so treat as a reasonable starting point to correct rather than a verified claim.
    protected function materialMicrowaveFact(string $material, string $lang): ?string
    {
        $facts = [
            'corn starch' => [
                'en' => "corn starch-based packaging generally isn't recommended for the microwave — it can soften or warp under sustained heat, so it's best suited for cold or briefly warm contents rather than direct microwaving",
                'ms' => 'pembungkusan berasaskan kanji jagung secara umumnya tidak disyorkan untuk microwave — ia boleh melembut atau melengkung akibat haba berpanjangan, jadi lebih sesuai untuk kandungan sejuk atau suam seketika',
                'zh' => '玉米淀粉包装通常不建议用于微波炉——持续加热可能导致其变软或变形，更适合装冷或短暂温热的食物',
            ],
            'bagasse' => [
                'en' => 'bagasse packaging can typically be microwaved for short periods at low-to-moderate heat, though prolonged heating or very high temperatures can still cause damage',
                'ms' => 'pembungkusan bagasse biasanya boleh dimasukkan ke dalam microwave untuk tempoh singkat pada haba rendah hingga sederhana, tetapi pemanasan berpanjangan atau suhu sangat tinggi masih boleh merosakkannya',
                'zh' => '蔗渣包装通常可以在低至中等温度下短时间微波加热，但长时间或高温加热仍可能造成损坏',
            ],
            'paper' => [
                'en' => "plain paper packaging isn't designed for microwave use — it's intended for dry or ambient-temperature contents, not direct heating",
                'ms' => 'pembungkusan kertas biasa tidak direka untuk kegunaan microwave — ia untuk kandungan kering atau suhu bilik, bukan pemanasan terus',
                'zh' => '普通纸质包装不适合微波使用——它适用于干燥或常温内容物，而非直接加热',
            ],
            'kraft paper' => [
                'en' => "kraft paper packaging isn't designed for microwave use — it's intended for dry or ambient-temperature contents, not direct heating",
                'ms' => 'pembungkusan kertas kraf tidak direka untuk kegunaan microwave — ia untuk kandungan kering atau suhu bilik, bukan pemanasan terus',
                'zh' => '牛皮纸包装不适合微波使用——它适用于干燥或常温内容物，而非直接加热',
            ],
            'PLA' => [
                'en' => 'PLA has a low melting point and is not microwave-safe — it can warp or soften well below typical microwave temperatures',
                'ms' => 'PLA mempunyai takat lebur yang rendah dan tidak selamat untuk microwave — ia boleh melengkung atau melembut pada suhu yang jauh lebih rendah daripada suhu microwave biasa',
                'zh' => 'PLA 熔点较低，不适合微波炉使用——在远低于一般微波炉温度时就可能变形或软化',
            ],
            'wood' => [
                'en' => "wooden items can generally tolerate brief microwave exposure (e.g. stirring while heating something else), but aren't intended for prolonged or repeated heating",
                'ms' => 'barangan kayu secara amnya boleh tahan pendedahan microwave yang singkat, tetapi tidak direka untuk pemanasan berpanjangan atau berulang',
                'zh' => '木制品通常可以承受短暂的微波接触，但不适合长时间或反复加热',
            ],
            'molded pulp' => [
                'en' => "molded pulp packaging, similar to bagasse, can typically tolerate short periods of microwave use at low heat, but isn't designed for prolonged or high-heat use",
                'ms' => 'pembungkusan pulpa acuan, seperti bagasse, biasanya boleh tahan penggunaan microwave singkat pada haba rendah, tetapi tidak direka untuk penggunaan berpanjangan atau haba tinggi',
                'zh' => '模压纸浆包装与蔗渣类似，通常可以在低温下短时间使用微波炉，但不适合长时间或高温使用',
            ],
        ];

        return $facts[$material][$lang] ?? $facts[$material]['en'] ?? null;
    }

    // Hardcoded, zero-LLM home-vs-industrial composting fact per material — DRAFT WORDING, review
    // before relying on this for real customers. Based on general packaging-industry knowledge, not
    // HITPack-specific lab/facility testing, so treat as a reasonable starting point to correct rather
    // than a verified claim. Same reasoning as materialMicrowaveFact() above: this is a well-defined,
    // frequently-asked, correctness-sensitive question where a wrong or hedged answer matters, so it
    // bypasses Tavily/LLM synthesis entirely instead of trusting that pipeline to stay reliable.
    protected function materialCompostingFact(string $material, string $lang): ?string
    {
        $facts = [
            'corn starch' => [
                'en' => "corn starch-based packaging is generally designed for industrial composting facilities, which sustain the high heat needed to break it down — it typically won't break down reliably in a home compost bin",
                'ms' => 'pembungkusan berasaskan kanji jagung secara umumnya direka untuk kemudahan pengkomposan industri, yang mengekalkan haba tinggi yang diperlukan untuk menguraikannya — ia biasanya tidak akan terurai dengan baik dalam tong kompos rumah',
                'zh' => '玉米淀粉包装通常是为工业堆肥设施设计的，这些设施能维持分解所需的高温——在家庭堆肥箱中通常无法可靠地分解',
            ],
            'bagasse' => [
                'en' => 'bagasse packaging generally breaks down fine in a home compost pile, though an industrial composting facility will break it down faster',
                'ms' => 'pembungkusan bagasse secara amnya boleh terurai dengan baik dalam timbunan kompos rumah, walaupun kemudahan pengkomposan industri akan menguraikannya dengan lebih cepat',
                'zh' => '蔗渣包装通常可以在家庭堆肥堆中顺利分解，不过工业堆肥设施能让它分解得更快',
            ],
            'paper' => [
                'en' => 'plain paper packaging generally breaks down fine in a home compost pile',
                'ms' => 'pembungkusan kertas biasa secara amnya boleh terurai dengan baik dalam timbunan kompos rumah',
                'zh' => '普通纸质包装通常可以在家庭堆肥堆中顺利分解',
            ],
            'kraft paper' => [
                'en' => 'kraft paper packaging generally breaks down fine in a home compost pile',
                'ms' => 'pembungkusan kertas kraf secara amnya boleh terurai dengan baik dalam timbunan kompos rumah',
                'zh' => '牛皮纸包装通常可以在家庭堆肥堆中顺利分解',
            ],
            'PLA' => [
                'en' => "PLA is generally designed for industrial composting facilities, which sustain the high heat needed to break it down — it typically won't break down reliably in a home compost bin",
                'ms' => 'PLA secara umumnya direka untuk kemudahan pengkomposan industri, yang mengekalkan haba tinggi yang diperlukan untuk menguraikannya — ia biasanya tidak akan terurai dengan baik dalam tong kompos rumah',
                'zh' => 'PLA 通常是为工业堆肥设施设计的，这些设施能维持分解所需的高温——在家庭堆肥箱中通常无法可靠地分解',
            ],
            'wood' => [
                'en' => 'wood items generally break down in a home compost pile, though more slowly than softer materials',
                'ms' => 'barangan kayu secara amnya boleh terurai dalam timbunan kompos rumah, walaupun lebih perlahan berbanding bahan yang lebih lembut',
                'zh' => '木制品通常可以在家庭堆肥堆中分解，但比较柔软的材质分解得慢',
            ],
            'molded pulp' => [
                'en' => 'molded pulp packaging, similar to paper, generally breaks down fine in a home compost pile',
                'ms' => 'pembungkusan pulpa acuan, seperti kertas, secara amnya boleh terurai dengan baik dalam timbunan kompos rumah',
                'zh' => '模压纸浆包装与纸张类似，通常可以在家庭堆肥堆中顺利分解',
            ],
        ];

        return $facts[$material][$lang] ?? $facts[$material]['en'] ?? null;
    }

    // Strips a self-contradicting "I don't have verified information... However, [real answer anyway]"
    // opening — found this session that an explicit prompt instruction against this had zero effect
    // across repeated tries (unlike every other prompt-based fix today, which at least partially
    // helped), so this is handled deterministically instead of continuing to negotiate with the prompt.
    // Only strips when real content follows the disclaimer — if the disclaimer is truly all there is,
    // it's left alone rather than risk leaving an empty reply.
    protected function stripContradictoryDisclaimer(string $reply): string
    {
        $stripped = preg_replace(
            '/^(?:i don\'?t have (?:verified|specific) information[^.]*\.\s*(?:however|but|though),?\s*)/i',
            '',
            $reply,
            1,
            $count
        );

        if (!$count || trim($stripped) === '') {
            return $reply;
        }

        $stripped = trim($stripped);

        return mb_strtoupper(mb_substr($stripped, 0, 1)) . mb_substr($stripped, 1);
    }

    // Pulls the real material out of a product name (e.g. "Oval Bio Bagasse Box with Bio Lid" -> "bagasse")
    // so a material-safety web search can be grounded in what a specific shown product is actually made
    // from, rather than guessing from category alone.
    protected function extractMaterialFromName(string $name): ?string
    {
        $name = strtolower($name);

        return match (true) {
            str_contains($name, 'bagasse') => 'bagasse',
            str_contains($name, 'corn starch') || str_contains($name, 'cornstarch') => 'corn starch',
            str_contains($name, 'kraft') => 'kraft paper',
            str_contains($name, 'pla') => 'PLA',
            str_contains($name, 'wooden') || str_contains($name, 'wood') => 'wood',
            str_contains($name, 'moulded pulp') || str_contains($name, 'molded pulp') || str_contains($name, 'pulp') => 'molded pulp',
            str_contains($name, 'paper') => 'paper',
            default => null,
        };
    }

    // Scans the real catalog for a category and returns the distinct materials its products are
    // actually made from — retrieved from the real data rather than a single guessed default, so a
    // material-safety query is grounded in the true, complete set (e.g. Containers is corn starch,
    // bagasse, AND paper — not just corn starch), which also makes it explicit to the LLM which
    // materials do NOT apply, reducing the chance it invents one (e.g. PLA) that isn't actually used.
    // Cached since catalog material composition changes rarely, unlike stock/price.
    protected function getCategoryMaterials(string $category): array
    {
        return \Illuminate\Support\Facades\Cache::remember(
            'category_materials_' . strtolower($category),
            3600,
            function () use ($category) {
                $products = $this->supabase->getProducts(50, ['category' => [$category]]);

                $materials = [];
                foreach ($products as $product) {
                    $material = $this->extractMaterialFromName($product['name'] ?? '');
                    if ($material !== null && !in_array($material, $materials, true)) {
                        $materials[] = $material;
                    }
                }

                return $materials;
            }
        );
    }

    protected function buildReply(array $messages, array $products, string $lang, string $userMessage, bool $skipFreeTier = false): string
    {
        $reply = $this->llm->reply($messages, $this->apiKey, $skipFreeTier);

        if (!empty($reply)) {
            return $reply;
        }

        \Log::warning('OpenRouterService: Empty LLM reply', [
            'message' => $userMessage,
            'product_count' => count($products),
            'products' => array_column($products, 'code'),
        ]);

        if (!empty($products)) {
            return match ($lang) {
                'ms' => 'Saya menemui beberapa produk yang sesuai untuk anda. Sila lihat kad produk di bawah dan beritahu saya yang mana anda ingin pilih.',
                'zh' => '我已为您找到合适的产品，请查看下方的产品卡，并告诉我您想选择哪一个。',
                default => 'I found some suitable products for your request. Please see the product cards below and let me know which one you would like to choose.',
            };
        }

        return match ($lang) {
            'ms' => 'Maaf, saya tidak dapat memproses permintaan anda sekarang. Sila cuba lagi sebentar.',
            'zh' => '抱歉，我暂时无法处理您的请求，请稍后再试。',
            default => 'Sorry, I could not process your request right now. Please try again.',
        };
    }

    // An explicit product code already pins an exact size — only ask when a cup is requested with no size given anywhere recent.
    // Used when searching a non-Cups category in a compound request that also mentioned cups —
    // stripping the oz/ml/mm numbers alone (the original fix) left the literal word "cup"/"cups" in
    // the shared search text, which still semantically biased a Containers search toward small
    // cup-shaped items (sauce cups) ahead of appropriately-sized bowls, even with every numeric size
    // filter and unit correctly removed.
    protected function stripCupLanguage(string $text): string
    {
        $text = preg_replace('/\b\d+\s*(oz|ml|mm)\b/i', '', $text);
        $text = preg_replace('/\b(cups?|cawan)\b/i', '', $text);
        $text = str_replace('杯', '', $text);

        return $text;
    }

    protected function needsCupSizeClarification(string $message, array $history): bool
    {
        if (preg_match('/\b[A-Z]{2,}-[A-Z0-9]+-\d+\b/i', $message)) {
            return false;
        }

        // "Cheapest" is itself a complete, size-agnostic request — asking for a size first defeats the point.
        if (IntentClassifier::isCheapestQuery($message)) {
            return false;
        }

        // Same idea — "the biggest/smallest/medium size you have" already answers the size question
        // (their largest/smallest/middle available option), so asking "what size do you need?" again
        // is redundant and ignores what the customer just said.
        if (
            IntentClassifier::isBiggestQuery($message)
            || IntentClassifier::isSmallestQuery($message)
            || IntentClassifier::isMediumQuery($message)
        ) {
            return false;
        }

        // "Compare all your cup options" / "which is most cost-effective" is asking about the whole
        // category, not picking one SKU — asking for a size first misreads the request entirely.
        if (IntentClassifier::isCompareAllQuery($message)) {
            return false;
        }

        if ($this->products->detectCategoryHint($message) !== 'Cups') {
            return false;
        }

        $sizePattern = '/\b\d+\s*(?:ml|oz|mm)\b/i';

        if (preg_match($sizePattern, $message)) {
            return false;
        }

        // Only the most recent exchange — checking the full history let an old size answer pin every later cup search to it indefinitely.
        foreach (array_slice($history, -2) as $turn) {
            if (preg_match($sizePattern, $turn['content'] ?? '')) {
                return false;
            }
        }

        return true;
    }

    protected function parseSearchFilters(string $message, array $history): array
    {
        $filters = [];

        $fullText = strtolower($message);

        // Recent turns only — an old size/price shouldn't keep filtering every later search for the rest of the chat.
        foreach (array_slice($history, -4) as $turn) {
            if (($turn['role'] ?? null) !== 'user') {
                continue;
            }
            $fullText .= ' ' . strtolower($turn['content']);
        }

        // Price — requires a signal word (under/below/etc) before the number, so "500ml" doesn't get misread as price_max=500.
        if (preg_match('/\b(?:under|below|less than|bawah|rm)\s*(?:rm)?\s*(\d+)/i', $fullText, $m)) {
            $filters['price_max'] = (int) $m[1];
        }

        // A message naming 2+ distinct sizes of the same unit (e.g. "compare 2oz and 4oz sauce cup")
        // wants to see both, not have the search collapsed down to whichever one this regex happens to
        // match first — found this session that grabbing only the first size silently dropped the
        // second product from the search results before the LLM ever saw it, making it truthfully (but
        // misleadingly) report "we don't have a 4oz" when the catalog genuinely has one. Checked against
        // the current message only — a size mentioned twice across different history turns isn't the
        // same "compare both" intent this guards against.
        preg_match_all('/(\d+)\s*ml\b/i', strtolower($message), $mlMatches);
        $hasMultipleMlInMessage = count(array_unique($mlMatches[1] ?? [])) >= 2;

        preg_match_all('/(\d+)\s*oz\b/i', strtolower($message), $ozMatches);
        $hasMultipleOzInMessage = count(array_unique($ozMatches[1] ?? [])) >= 2;

        // ml
        if (!$hasMultipleMlInMessage && preg_match('/(\d+)\s*ml\b/i', $fullText, $m)) {
            $filters['size_ml'] = (int) $m[1];
        }

        // oz
        if (!$hasMultipleOzInMessage && preg_match('/(\d+)\s*oz\b/i', $fullText, $m)) {
            $filters['size_oz'] = (int) $m[1];
        }

        // mm
        if (preg_match('/(\d+)\s*mm\b/i', $fullText, $m)) {
            $filters['size_mm'] = (int) $m[1];
        }

        return $filters;
    }
}