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
    KnowledgeFallbackService,
    MaterialSafetyResponder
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
        protected KnowledgeFallbackService $knowledgeFallback,
        protected MaterialSafetyResponder $materialSafety
    ) {
        $this->apiKey = config('openrouter.api.key');
    }

    public function chat(string $message, array $history = [], array $contextProducts = []): array
    {
        // A bare reply with no language signal of its own
        // stay in whatever language the conversation was already in
        // not silently default to English.
        $lastTurn = !empty($history) ? end($history) : null;
        $fallbackLang = $lastTurn ? $this->lang->detect($lastTurn['content'] ?? '') : null;

        $lang = $this->lang->detect($message, $fallbackLang);
        $msg  = mb_strtolower(trim($message));

        if ($refusal = $this->guard->block($msg, $lang)) {
            return ['reply' => $refusal, 'products' => []];
        }

        // Compound messages (2+ topics) skip RuleResponder's shortcut
        // so the full pipeline answers all of them, not just the first match.
        if (!IntentClassifier::isCompoundIntent($msg) && ($reply = $this->rules->respond($msg, $lang))) {
            return ['reply' => $reply, 'products' => []];
        }

        // scenario needs a guided follow-up, not semantic search.
        if ($scenario = $this->scenario->respond($message, $lang)) {
            // Route through business_categories 
            // so ChatController builds chips for the actually-recommended categories.
            return ['reply' => $scenario['text'], 'products' => [], 'business_categories' => $scenario['category_hints']];
        }

        if ($carton = $this->cartonQuery->respond($message, $lang)) {
            return ['reply' => $carton['text'], 'products' => []];
        }

        // materials question
        // list the materials in catalog
        $catalogMaterials = ['cornstarch', 'corn starch', 'bagasse', 'kraft paper', 'paper', 'pla'];
        // get the materials in message and save them in an array
        $mentionedMaterials = array_filter($catalogMaterials, fn ($m) => str_contains($msg, $m));
        
        // check count of mentioned materials >= 2 
        $isMaterialComparisonQuestion = count($mentionedMaterials) >= 2
            // check for comparison keywords 
            && (bool) preg_match('/\b(compare|vs\.?|versus|difference between|which is (more|better))\b/i', $msg);

        // check if this is a product comparison question
        $isComparisonQuestion = !$isMaterialComparisonQuestion && ((bool) preg_match(
            // check for comparison keywords in english
            '/\b(which\s+(one|is|cup|item|product)|better\s+value|worth\s+it|good\s+deal|more\s+worth|compare)\b/iu',
            $message
        ) || (bool) preg_match('/(哪个|哪一个|比较|划算|物有所值)/u', $message)); // check for comparison keywords in chinese

        // only compare if there are products already shown
        if ($isComparisonQuestion && !empty($contextProducts)) {
            // get all categories
            $categories = $this->supabase->getCategories();
            // build the system prompt in comparison mode (true)
            $system = $this->prompt->system($contextProducts, $lang, $categories, null, null, true);
            // build the full message list to send to the AI
            $messages = $this->prompt->messages($system, $history, $message);

            // ask the AI to generate a comparison reply
            $reply = $this->buildReply($messages, $contextProducts, $lang, $message);

            // find products that are out of stock among the products being compared
            $outOfStockNames = array_values(array_filter(array_map(
                fn ($p) => (array_key_exists('stock_quantity', $p) && (int) $p['stock_quantity'] <= 0) ? $p['name'] : null,
                $contextProducts
            )));

            // if any product is out of stock, add a note to the reply
            if (!empty($outOfStockNames)) {
                $list = implode(', ', $outOfStockNames);
                $reply .= "\n\n" . match ($lang) {
                    'ms' => "Nota: {$list} kini kehabisan stok.",
                    'zh' => "注意：{$list} 目前缺货。",
                    default => "Note: {$list} is currently out of stock.",
                };
            }

            // return the comparison reply and the products
            return [
                'reply' => $reply,
                'products' => $contextProducts,
            ];
        }

        // Deterministic home-vs-industrial composting answer — see MaterialSafetyResponder.
        if ($reply = $this->materialSafety->respondComposting($message, $msg, $lang, $contextProducts)) {
            return $reply;
        }

        // Deterministic microwave-safety answer — checked before canAnswer() below for the same reason
        // as composting above: a message like "can I microwave a bagasse container?" contains the
        // literal word "bagasse", which canAnswer() matches on and would otherwise answer with the
        // flat generic material definition, completely ignoring the actual microwave question asked.
        if ($reply = $this->materialSafety->respondMicrowave($message, $msg, $lang, $contextProducts)) {
            return $reply;
        }

        // Deterministic hot-liquid-tolerance answer — same reasoning as composting/microwave above,
        // grounds "can it hold hot soup" in the actual context product's material instead of a
        // generic LLM answer about hot packaging in general.
        if ($reply = $this->materialSafety->respondHotLiquid($message, $msg, $lang, $contextProducts)) {
            return $reply;
        }

        if ($this->knowledge->canAnswer($msg)) {
            return [
                'reply' => $this->knowledge->answer($lang, $msg),
                'products' => $this->attachMaterialProducts($this->knowledge->topicFor($msg)),
            ];
        }

        // Not a static topic, but still a genuine question — escalate to knowledge_cache/Tavily before falling to generic search.
        if ($this->knowledge->canAnswerGenerically($msg)) {
            // "Your/our containers" needs to be grounded in our real material, not searched as-is — otherwise Tavily has nothing to ground on and returns generic advice.
            $tavilyQuery = $message;
            if (preg_match('/\b(your|our|these|this|company)\b/i', $message)) {
                $material = null;

                if (!empty($contextProducts[0]['name'])) {
                    $material = $this->materialSafety->extractMaterialFromName($contextProducts[0]['name']);
                }

                if ($material === null) {
                    $categoryForMaterial = $this->products->detectCategoryHint($message);
                    if ($categoryForMaterial !== null) {
                        $categoryMaterials = $this->materialSafety->getCategoryMaterials($categoryForMaterial);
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
                // A near-identical question already answered in this language — reuse it directly, skipping the LLM call entirely, not just the web search.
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
        // Also covers a third-person subject ("our stall does economy rice") and a gerund construction
        // ("started a small business selling kuih") — found this session that neither matched the
        // original i/we+verb pattern (no "I/we" immediately before the verb), so a message like this
        // wasn't guaranteed fresh treatment even once IntentExtractor's own prompt was taught to
        // recognize it as a business scenario.
        $isOwnershipLanguage = (bool) preg_match('/\b(i\s+(?:own|run|have|operate|sell|manage|do|offer|provide)|we\s+(?:own|run|have|operate|sell|manage|do|offer|provide)|owner|my\s+(?:business|shop|stall|store)\s+(?:is|does|sells)|our\s+(?:business|shop|stall|store)\s+(?:is|does|sells|serves)|business\s+selling|stall\s+selling|saya\s+(?:ada|jual|memiliki|uruskan)|我(?:开|卖|经营))\b/iu', $message);

        // "Show me X" / "cheapest X" are self-sufficient fresh requests — blending in the previous message would leak stale details like an old size into them. Continuations ("for hot water") still need it.
        // "I own/run a ..." is the same kind of fresh topic — without this, a business-scenario message inherits whatever size/price filter the previous unrelated turn left behind (e.g. a leftover "20oz" note showing up on "I own a flower shop").
        // A message that directly names a category (e.g. "cups under RM50") is the same kind of
        // self-sufficient fresh topic — without this, a stale, topically unrelated category from an
        // earlier turn (e.g. containers) still gets blended into both the search context AND the
        // IntentExtractor history, sometimes confusing its category extraction enough that it returns
        // a completely different category than the one actually named in the current message.
        //
        // Exception: a BARE category word ("containers") with nothing else, sent right after the
        // assistant's own clarifying question, is answering that question, not starting a new topic —
        // found this session that treating it as fresh dropped an earlier material qualifier (e.g.
        // "bagasse products" -> "which category?" -> "containers") from the actual search, even though
        // the reply text (written by a separate call that still sees full history) kept mentioning
        // bagasse, showing corn starch products mislabeled as bagasse options. A longer message like
        // "cups under RM50" still counts as fresh even after a question, since it's clearly its own
        // self-contained request, not just a one-word answer.
        $categoryHint = $this->products->detectCategoryHint($message);
        $lastAssistantWasQuestion = str_ends_with(trim($lastTurn['content'] ?? ''), '?');
        $isBareCategoryAnswer = $categoryHint !== null
            && $lastAssistantWasQuestion
            && str_word_count(trim($message)) <= 2;

        $isFreshBrowseRequest = (bool) preg_match(
            '/^\s*(show me|recommend|browse|what products|give me|list)\b/i',
            $message
        ) || (bool) preg_match('/\b(products?|items?)\b/i', $message)
            || IntentClassifier::isCheapestQuery($message)
            || $isOwnershipLanguage
            || ($categoryHint !== null && !$isBareCategoryAnswer)
            || IntentClassifier::isBrowseEverythingQuery($message);

        $searchContext = $message;
        if (!empty($history) && !$isFreshBrowseRequest) {
            $lastUserMessage = collect($history)->where('role', 'user')->last();
            // The assistant's own last clarifying question often names the category explicitly, so it's included here in case the reply itself doesn't answer it directly. Capped short to avoid diluting the search with a long reply.
            $lastAssistantMessage = collect($history)->where('role', 'assistant')->last();
            $assistantHint = $lastAssistantMessage ? mb_substr($lastAssistantMessage['content'] ?? '', 0, 150) : '';

            $searchContext = trim($assistantHint . ' ' . ($lastUserMessage['content'] ?? '') . ' ' . $message);

            // A material qualifier mentioned further back than the single immediately-preceding turn
            // can otherwise get silently dropped here — found this session that "recommend bagasse
            // products" -> "cheapest" -> [assistant asks which category] -> "containers" lost "bagasse"
            // entirely, since only the immediately-preceding user turn ("cheapest") is blended in above,
            // not the original request several turns back. Scans a bounded recent window for a material
            // keyword the blended context doesn't already carry, and prepends it so it isn't lost.
            if ($this->products->detectMaterialHint($searchContext) === null) {
                $recentUserMessages = collect($history)->slice(-10)->where('role', 'user')->pluck('content')->reverse();
                foreach ($recentUserMessages as $pastMessage) {
                    $materialFromHistory = $this->products->detectMaterialHint($pastMessage ?? '');
                    if ($materialFromHistory !== null) {
                        $searchContext = $materialFromHistory . ' ' . $searchContext;
                        break;
                    }
                }
            }
        }

        // Safety valve: after 2+ clarifying questions in a row with no product shown, stop asking and fall through to a best-effort search instead of risking another loop.
        $recentAssistantContents = array_values(array_filter(array_map(
            fn ($turn) => ($turn['role'] ?? null) === 'assistant' ? ($turn['content'] ?? '') : null,
            $history
        )));
        $lastTwoAssistantTurns = array_slice($recentAssistantContents, -2);
        $hasAskedTooManyClarifications = count($lastTwoAssistantTurns) >= 2
            && collect($lastTwoAssistantTurns)->every(fn ($c) => str_ends_with(trim($c), '?'));

        // Deterministic cup-size ask — doesn't depend on LLM/quota availability like it used to.
        if (!$hasAskedTooManyClarifications && $this->products->needsCupSizeClarification($message, $history)) {
            return [
                'reply' => match ($lang) {
                    'ms' => 'Saiz berapa (ml atau oz) yang anda perlukan untuk cawan ini?',
                    'zh' => '您需要多大尺寸（毫升或盎司）的杯子？',
                    default => 'What size (in ml or oz) do you need for the cup?',
                },
                'products' => [],
            ];
        }

        // A category + explicit quantity (e.g. "need bowls for 300 pax") is a direct product request, not a business description — skips clarification/scenario detour below.
        $isDirectCategoryRequest = $this->products->isDirectCategoryRequest($message);

        // Same idea as $isDirectCategoryRequest above, for a plain budget question — a price ceiling alone is directly answerable by filtering the catalog, no clarification needed.
        $hasPriceOnlyIntent = IntentClassifier::isPriceOnlyIntent($message);

        // A message naming 2+ real catalog categories directly is a compound direct product request, not a business description — same reasoning as $isDirectCategoryRequest above.
        $isMultiCategoryDirectRequest = $this->products->isMultiCategoryDirectRequest($message);

        // A "biggest/smallest/medium size you have" reply is a complete answer to the size question already asked — same reasoning as the other direct-request bypasses above.
        $isSizeTierAnswer = IntentClassifier::isBiggestQuery($message)
            || IntentClassifier::isSmallestQuery($message)
            || IntentClassifier::isMediumQuery($message);

        // "Do you have 5 compartments?" is a direct, answerable catalog question — check it directly instead of detouring into another clarification.
        $compartmentAskedFor = null;
        if (preg_match('/\b(\d+)\s*compartments?\b/i', $message, $compartmentMatch)) {
            $compartmentAskedFor = (int) $compartmentMatch[1];
        }

        // "What do you have/sell?" is a request to browse the whole catalog, not a missing detail — same reasoning as the other direct-request bypasses above.
        $isBrowseEverythingRequest = IntentClassifier::isBrowseEverythingQuery($message);

        // Same fresh-browse-request rule as the filters below — otherwise IntentExtractor can carry over needs_clarification/is_business_scenario from an unrelated earlier turn (e.g. "show me containers" inheriting a compartment question from a much older kimchi/rice conversation).
        $intentData = $this->intentExtractor->extract($message, $isFreshBrowseRequest ? [] : $history, $lang);

        // Intent extraction already fell back to paid — free tier is still likely down, so skip it for the reply too instead of paying the same timeout twice.
        $skipFreeTierForReply = !empty($intentData['_used_paid_fallback']);
        // Deliberately excludes is_business_scenario too — IntentExtractor can set both flags at once
        // for a message like "i run a fried chicken stall" (needs_clarification with a question that
        // duplicates business_follow_up almost word for word), and since this check runs first, it was
        // silently swallowing the warm "Great! For this kind of business, we'd typically recommend..."
        // intro the business-scenario branch below adds, leaving just the bare follow-up question with
        // no business framing at all.
        if (!$isDirectCategoryRequest && !$hasPriceOnlyIntent && !$isMultiCategoryDirectRequest && !$isSizeTierAnswer && !$isBrowseEverythingRequest && $compartmentAskedFor === null && !$hasAskedTooManyClarifications && empty($intentData['is_business_scenario']) && !empty($intentData['needs_clarification']) && !empty($intentData['clarification_question'])) {
            return [
                'reply' => $intentData['clarification_question'],
                'products' => [],
            ];
        }

        // Business types outside ScenarioResponder's fixed list — reuses the IntentExtractor call above, no extra quota cost.
        // Deliberately NOT gated by !$hasPriceOnlyIntent — a budget combined with a business description ("budget rm500 for my shop") should still get its proper business follow-up, not be skipped just because a price appeared.
        if (!empty($intentData['is_business_scenario']) && !$isDirectCategoryRequest && !$isMultiCategoryDirectRequest && !$isSizeTierAnswer && $compartmentAskedFor === null && !$hasAskedTooManyClarifications) {
            // The model sometimes leaves business_categories empty — fall back to the documented non-food default (Carry Bags) instead of dropping the scenario branch.
            $businessCategories = !empty($intentData['business_categories'])
                ? (array) $intentData['business_categories']
                : ['Carry Bags'];

            // Don't repeat "we'd typically recommend: X" on every follow-up turn of the same scenario — checks ANY earlier assistant turn, not just the last one, to avoid flip-flopping on/off every other turn.
            $alreadyIntroducedScenario = collect($history)
                ->where('role', 'assistant')
                ->contains(fn ($turn) => (bool) preg_match(
                    '/(we\'?d typically recommend|kami biasanya cadangkan|我们通常建议)/iu',
                    $turn['content'] ?? ''
                ));

            // Ask the business follow-up ONLY on the turn that introduces the scenario. IntentExtractor
            // keeps returning is_business_scenario: true (and a freshly worded business_follow_up) on
            // every later turn too, since the conversation still reads as a business description — without
            // this gate that regenerates a "new" clarifying question forever, sometimes re-asking something
            // the customer already answered (e.g. asking cold-drink type again after they already said
            // "cold drinks"). Once introduced, treat the customer's next reply as the answer and fall
            // through to a real product search instead of asking again.
            if (!$alreadyIntroducedScenario) {
                $categories = implode(', ', $businessCategories);
                $followUp = $intentData['business_follow_up'] ?? '';

                // Safety net for IntentExtractor's "ask about all named items" prompt instruction, which the model only follows ~2/3 of the time — append a question for any item its own reply missed.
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

                $text = match ($lang) {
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

            // Scenario already introduced — IntentExtractor was told to leave categories/search_term null
            // while is_business_scenario is true, so backfill the categories established on the intro turn
            // (size_oz/size_ml/search_term etc. from THIS message still come through normally below).
            if (empty($intentData['categories'])) {
                $intentData['categories'] = $businessCategories;
            }
        }

        // Same fresh-browse-request rule as above — don't inherit a stale price/size filter.
        $extractedFilters = $this->products->parseSearchFilters($message, $isFreshBrowseRequest ? [] : $history);

        if (!empty($intentData['price_max']) && is_numeric($intentData['price_max'])) {
            $extractedFilters['price_max'] = $intentData['price_max'];
        }
        if (!empty($intentData['categories']) && is_array($intentData['categories'])) {
            $extractedFilters['categories'] = $intentData['categories'];
        } elseif (empty($extractedFilters['categories'])) {
            // IntentExtractor (an LLM call) doesn't always reliably extract a category from every
            // phrasing — found this session that "你好，你们卖什么杯子？" sometimes came back with no
            // category at all, so the search ran catalog-wide and matched nothing, while the reply
            // synthesis step still generically claimed product cards were shown. Falls back to the
            // same deterministic keyword map used elsewhere (categoryKeywordMap()) so a category
            // named directly in the message is never lost to one inconsistent LLM call.
            $categoryHint = $this->products->detectCategoryHint($message);
            if ($categoryHint !== null) {
                $extractedFilters['categories'] = [$categoryHint];
            }
        }
        if (!empty($intentData['search_term'])) {
            $extractedFilters['search_term'] = $intentData['search_term'];
        }
        if (isset($intentData['compartment_max']) && $intentData['compartment_max'] !== null) {
            $extractedFilters['compartment_max'] = $intentData['compartment_max'];
        }
        // Trust the direct regex extraction over intentData — IntentExtractor doesn't reliably fill compartment_max for this exact phrasing. Locks the category too, since compartments only exist on Containers.
        if ($compartmentAskedFor !== null) {
            $extractedFilters['compartment_max'] = $compartmentAskedFor;
            if (empty($extractedFilters['categories'])) {
                $extractedFilters['categories'] = ['Containers'];
            }
        }
        // Guards against IntentExtractor misreading a bare number as a size (e.g. "rm500" mistaken for "500ml") — only trust its size fields when the message actually contains a literal unit.
        $messageStatesUnit = (bool) preg_match('/\d+\s*(?:ml|oz|mm)\b/i', $message);

        // Both set means IntentExtractor itself converted units (e.g. "500ml" -> also filled size_oz: 16) — used below to state the conversion as fact instead of leaving it to the LLM's inconsistent narrative.
        // Only counts when the customer's OWN message said ml — IntentExtractor redundantly back-fills the other unit too, which would otherwise wrongly claim a conversion that never happened.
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

        // Split across categories when 2+ were named, since ProductRecommender only searches ONE category per call — using just categories[0] would silently drop every other named category. Capped to 2 per category to avoid flooding the reply with cards.
        // Deduplicated — the LLM's extracted categories array has been observed to repeat the same category
        // twice, which without this would run that category's search twice and append the same product
        // pair to the reply twice (e.g. Carry Bags showing up as two identical cards back to back).
        $requestedCategories = array_values(array_unique((array) ($extractedFilters['categories'] ?? [])));

        // Whether the current size filter was actually established for Cups — checked against history directly rather than trusting this turn's category list, since the LLM doesn't reliably re-list every category every turn. Scans EVERY assistant turn, since the cup-size question is often 2+ turns back.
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
                // 1. Drop search_term — it was extracted for one focal item and would bias every category toward it.
                unset($perCategoryFilters['search_term']);
                $categorySearchContext = $searchContext;
                if ($category !== 'Cups') {
                    // 2. Drop the size filter for non-Cups categories — an oz/ml size is almost always about a cup, not this category.
                    unset($perCategoryFilters['size_oz'], $perCategoryFilters['size_ml'], $perCategoryFilters['size_mm']);
                    // 3. Also strip cup wording from the raw search text, since a lingering "10oz cup" mention still biases the semantic search even with the filter removed.
                    $categorySearchContext = $this->products->stripCupLanguage($categorySearchContext);
                }
                $products = array_merge(
                    $products,
                    array_slice($this->products->recommend($categorySearchContext, $perCategoryFilters), 0, 2)
                );
            }
        } else {
            $singleCategoryFilters = $extractedFilters;
            $singleCategorySearchContext = $searchContext;

            if (($requestedCategories[0] ?? null) !== 'Cups') {
                // Same fix as the multi-category loop above, for when only one category was named this turn but its size filter was actually established for Cups earlier.
                if ($sizeWasForCups) {
                    unset($singleCategoryFilters['size_oz'], $singleCategoryFilters['size_ml'], $singleCategoryFilters['size_mm']);
                }
                // Strip stray "cups" wording unconditionally (not just when $sizeWasForCups) — found this
                // session that $searchContext can carry the word "cups" from the ASSISTANT's own multi-option
                // clarifying question (e.g. "cups, containers, bags, trays, or utensils?"), not just from an
                // actual cup mention. That word alone falsely triggered excludeByIntent()'s $cupIntent, which
                // then wrongly stripped out the one real bagasse container from the results because its name
                // contains "Lid" (the lid included with the container, not a lid being sold separately) —
                // producing an honest-but-wrong "couldn't find an exact match" instead of showing it.
                $singleCategorySearchContext = $this->products->stripCupLanguage($singleCategorySearchContext);
            }

            $products = $this->products->recommend($singleCategorySearchContext, $singleCategoryFilters);
        }

        // Deterministic "our largest size is X" notice — never depends on the LLM remembering to mention the requested size wasn't available.
        $sizeExceedsNote = $this->products->buildSizeExceedsNote($products, $lang);

        // Deterministic "nothing under your budget" notice — mirrors sizeExceedsNote, but for price: never depends on the LLM noticing the shown product exceeds the stated price ceiling.
        $priceExceedsNote = $this->products->buildPriceExceedsNote($products, $lang);

        // The oz figure is read off the actual matched product, not IntentExtractor's own raw ml/30 conversion — those two can disagree when the naive conversion lands on a size we don't carry.
        $actualMatchedOz = null;
        if (!empty($products) && preg_match('/(\d+)\s*oz\b/i', $products[0]['name'] ?? '', $ozMatch)) {
            $actualMatchedOz = (int) $ozMatch[1];
        }

        $sizeConvertedNote = (!$sizeExceedsNote && $sizeWasUnitConverted && !empty($products) && $actualMatchedOz !== null)
            ? $this->products->buildSizeConvertedNote($convertedFromMl, $actualMatchedOz, $lang)
            : null;

        // Mirror image of sizeExceedsNote — catches when the closest match is actually BIGGER than requested (e.g. "5oz" -> our smallest is 8oz), which neither sizeExceedsNote nor sizeConvertedNote ever catches.
        $sizeUndersizedNote = (!$sizeExceedsNote && !$sizeConvertedNote)
            ? $this->products->buildSizeUndersizedNote($products, $lang)
            : null;

        // Mirrors the size-exceeds note above, for compartment count — never depends on the LLM stating a limit it wasn't reliably given.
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
        // Fires on an IntentExtractor flag OR a wet food mention in the last 10 messages, but only when $products is non-empty — never attached to a topic-less catalog browse.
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

                // Falls back to a generic reason when the recent-mention check (not IntentExtractor) is what fired, since that path has no custom reason to offer.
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

        // When a deterministic size/price note above already fires, skip the LLM narrative entirely — it was found to restate the same unavailability anyway, producing a duplicated message.
        if ($sizeExceedsNote || $sizeConvertedNote || $sizeUndersizedNote || $compartmentExceedsNote || $priceExceedsNote) {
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

        $note = $sizeExceedsNote ?: ($sizeConvertedNote ?: ($sizeUndersizedNote ?: ($compartmentExceedsNote ?: $priceExceedsNote)));

        return [
            'reply' => $note ? "{$note}\n\n{$reply}" : $reply,
            'products' => $products,
        ];
    }

    // Attaches real products to a static material-definition answer (e.g. "what is bagasse") so a follow-up like "still available?" has something to resolve against. Name-based lookup, scoped to topics with one exact, reliable material keyword.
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

    // Strips a self-contradicting "I don't have verified information... However, [answer anyway]" opening — a prompt instruction against this had zero effect, so it's handled deterministically instead. Only strips when real content follows, to avoid leaving an empty reply.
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

}