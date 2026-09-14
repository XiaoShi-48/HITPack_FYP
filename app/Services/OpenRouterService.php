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
        // No language signal of its own — stay in the conversation's existing language, not English.
        $lastTurn = !empty($history) ? end($history) : null;
        $fallbackLang = $lastTurn ? $this->lang->detect($lastTurn['content'] ?? '') : null;

        $lang = $this->lang->detect($message, $fallbackLang);
        $msg  = mb_strtolower(trim($message));

        // Reject recognised off-topic requests.
        if ($refusal = $this->guard->block($msg, $lang)) {
            return ['reply' => $refusal, 'products' => []];
        }

        // Compound messages skip RuleResponder's shortcut so every topic gets answered, not just the first.
        if (!IntentClassifier::isCompoundIntent($msg) && ($reply = $this->rules->respond($msg, $lang))) {
            return ['reply' => $reply, 'products' => []];
        }

        // Scenario needs a guided follow-up, not semantic search.
        if ($scenario = $this->scenario->respond($message, $lang)) {
            return ['reply' => $scenario['text'], 'products' => [], 'business_categories' => $scenario['category_hints']];
        }

        if ($carton = $this->cartonQuery->respond($message, $lang)) {
            return ['reply' => $carton['text'], 'products' => []];
        }

        $catalogMaterials = ['cornstarch', 'corn starch', 'bagasse', 'kraft paper', 'paper', 'pla'];
        $mentionedMaterials = array_filter($catalogMaterials, fn ($m) => str_contains($msg, $m));

        $isMaterialComparisonQuestion = count($mentionedMaterials) >= 2
            && (bool) preg_match('/\b(compare|vs\.?|versus|difference between|which is (more|better))\b/i', $msg);

        $isComparisonQuestion = !$isMaterialComparisonQuestion && ((bool) preg_match(
            '/\b(which\s+(one|is|cup|item|product)|better\s+value|worth\s+it|good\s+deal|more\s+worth|compare)\b/iu',
            $message
        ) || (bool) preg_match('/(哪个|哪一个|比较|划算|物有所值)/u', $message));

        // Only compares products already shown, never a fresh search.
        if ($isComparisonQuestion && !empty($contextProducts)) {
            $categories = $this->supabase->getCategories();
            $system = $this->prompt->system($contextProducts, $lang, $categories, null, null, true);
            $messages = $this->prompt->messages($system, $history, $message);

            $reply = $this->buildReply($messages, $contextProducts, $lang, $message);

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

        // Checked before canAnswer() — "bagasse" in "can I microwave a bagasse container?" would otherwise match the generic material definition, ignoring the real question.
        if ($reply = $this->materialSafety->respondMicrowave($message, $msg, $lang, $contextProducts)) {
            return $reply;
        }

        // Grounds "can it hold hot soup" in the actual product's material, not a generic LLM answer.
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

            // No cache, no Tavily result — never let the LLM improvise ungrounded facts (caused a real "borosilicate glass" hallucination before). Say so honestly.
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

        // Detects ownership language directly, including third-person ("our stall does X") and gerund phrasing ("started a business selling X"), not just I/we+verb.
        $isOwnershipLanguage = (bool) preg_match('/\b(i\s+(?:own|run|have|operate|sell|manage|do|offer|provide)|we\s+(?:own|run|have|operate|sell|manage|do|offer|provide)|owner|my\s+(?:business|shop|stall|store)\s+(?:is|does|sells)|our\s+(?:business|shop|stall|store)\s+(?:is|does|sells|serves)|business\s+selling|stall\s+selling|saya\s+(?:ada|jual|memiliki|uruskan)|我(?:开|卖|经营))\b/iu', $message);

        // Fresh, self-sufficient requests (browse, cheapest, ownership language, a named category) skip blending in stale context from the previous turn.
        // Exception: a bare one/two-word category reply to the assistant's own clarifying question IS continuing that topic, not starting fresh.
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
            // The assistant's last question often names the category — included, capped short.
            $lastAssistantMessage = collect($history)->where('role', 'assistant')->last();
            $assistantHint = $lastAssistantMessage ? mb_substr($lastAssistantMessage['content'] ?? '', 0, 150) : '';

            $searchContext = trim($assistantHint . ' ' . ($lastUserMessage['content'] ?? '') . ' ' . $message);

            // A material named several turns back (not just the immediately-preceding one) can get lost — scan recent history and prepend it if missing.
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

        // Same fresh-request rule — otherwise stale needs_clarification/is_business_scenario can carry over from an unrelated earlier turn.
        $intentData = $this->intentExtractor->extract($message, $isFreshBrowseRequest ? [] : $history, $lang);

        // Already fell back to paid for intent extraction — skip free tier for the reply too, avoid paying the same timeout twice.
        // Also set when extraction uses defaults.
        $skipFreeTierForReply = !empty($intentData['_used_paid_fallback']);
        // Excludes is_business_scenario too, so this doesn't swallow the warm business-scenario intro below with a bare duplicate question.
        if (!$isDirectCategoryRequest && !$hasPriceOnlyIntent && !$isMultiCategoryDirectRequest && !$isSizeTierAnswer && !$isBrowseEverythingRequest && $compartmentAskedFor === null && !$hasAskedTooManyClarifications && empty($intentData['is_business_scenario']) && !empty($intentData['needs_clarification']) && !empty($intentData['clarification_question'])) {
            return [
                'reply' => $intentData['clarification_question'],
                'products' => [],
            ];
        }

        // Business types outside ScenarioResponder's fixed list — reuses the IntentExtractor call above, no extra quota cost.
        // Not gated by price-only intent — a budget plus a business description still needs the business follow-up.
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

            // Ask the follow-up only once, on the intro turn — IntentExtractor keeps returning is_business_scenario on every later turn too, which would otherwise re-ask forever.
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

            // Already introduced — IntentExtractor leaves categories null while is_business_scenario is true, so backfill from the intro turn.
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
            // IntentExtractor doesn't always extract a category reliably — falls back to the same deterministic keyword map used elsewhere.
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
        // Trusts the direct regex over intentData here — also locks the category, since compartments only exist on Containers.
        if ($compartmentAskedFor !== null) {
            $extractedFilters['compartment_max'] = $compartmentAskedFor;
            if (empty($extractedFilters['categories'])) {
                $extractedFilters['categories'] = ['Containers'];
            }
        }
        // Guards against IntentExtractor misreading a bare number as a size (e.g. "rm500" mistaken for "500ml") — only trust its size fields when the message actually contains a literal unit.
        $messageStatesUnit = (bool) preg_match('/\d+\s*(?:ml|oz|mm)\b/i', $message);

        // Both set means IntentExtractor converted units itself — states that conversion as fact below, rather than leaving it to the LLM. Only counts when the customer said ml.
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

            // Prefer size_oz when both are set — IntentExtractor's rounded ml equivalent disagrees with filterBySize()'s own oz->ml math, so trusting it would falsely mark an exact match as "downsized".
            if (isset($intentData['size_oz']) && $intentData['size_oz'] !== null) {
                $extractedFilters['size_oz'] = $intentData['size_oz'];
            } elseif (isset($intentData['size_ml']) && $intentData['size_ml'] !== null) {
                $extractedFilters['size_ml'] = $intentData['size_ml'];
            }
            if (isset($intentData['size_mm']) && $intentData['size_mm'] !== null) {
                $extractedFilters['size_mm'] = $intentData['size_mm'];
            }
        }

        // Split across categories when 2+ were named — ProductRecommender only searches one per call. Deduplicated, since the LLM sometimes repeats a category.
        $requestedCategories = array_values(array_unique((array) ($extractedFilters['categories'] ?? [])));

        // Checked against history, not this turn's category list — the cup-size question is often 2+ turns back.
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
                // Drop search_term — extracted for one focal item, would bias every category toward it.
                unset($perCategoryFilters['search_term']);
                $categorySearchContext = $searchContext;
                if ($category !== 'Cups') {
                    // An oz/ml size is almost always about a cup, not other categories.
                    unset($perCategoryFilters['size_oz'], $perCategoryFilters['size_ml'], $perCategoryFilters['size_mm']);
                    // A lingering "10oz cup" mention still biases search even with the filter removed.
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
                // Same as the multi-category loop, when this turn's size was actually set for Cups earlier.
                if ($sizeWasForCups) {
                    unset($singleCategoryFilters['size_oz'], $singleCategoryFilters['size_ml'], $singleCategoryFilters['size_mm']);
                }
                // Always strip — "cups" can leak in from the assistant's own multi-option question, not just a real cup mention, and falsely excludes results.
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

        // Mirror of sizeExceedsNote — catches when the closest match is actually BIGGER than requested.
        $sizeUndersizedNote = (!$sizeExceedsNote && !$sizeConvertedNote)
            ? $this->products->buildSizeUndersizedNote($products, $lang)
            : null;

        // Same idea, for compartment count.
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

        // Sauce cup upsell — best-effort, never blocks the main recommendation. Fires only when products are already being shown.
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

                // Generic fallback when the wet-food check fired instead of IntentExtractor — that path has no custom reason.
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

        // Skip the LLM narrative entirely when a deterministic note already fires — it just restates the same thing.
        if ($sizeExceedsNote || $sizeConvertedNote || $sizeUndersizedNote || $compartmentExceedsNote || $priceExceedsNote) {
            // The note already introduces the product — just ask the next question.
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

        // Appended in code — the LLM is asked to weave the reason in itself, but doesn't always.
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

    // Attaches real products to a material-definition answer so a follow-up has something to resolve against.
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

    // Strips a self-contradicting "I don't have info... However, [answers anyway]" opening — a prompt rule against this had no effect.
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
        // Generate the reply text.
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