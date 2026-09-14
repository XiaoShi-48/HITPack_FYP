<?php

namespace App\Services\Chat;

use App\Services\SupabaseService;

class ProductRecommender
{
    public function __construct(protected SupabaseService $supabase) {}

    public function recommend(string $msg, array $filters = []): array
    {
        // Detected up front so the price sort below runs before the top-3 truncation cuts the true cheapest item.
        $isAskingCheapest = IntentClassifier::isCheapestQuery($msg);

        // Same idea for biggest/smallest/medium — the true extreme/middle item could rank low on similarity and get cut early.
        $isAskingBiggest = IntentClassifier::isBiggestQuery($msg);
        $isAskingSmallest = IntentClassifier::isSmallestQuery($msg);
        $isAskingMedium = IntentClassifier::isMediumQuery($msg);

        // Trust IntentExtractor's search_term over the whole message.
        if (!empty($filters['search_term'])) {
            $searchQuery = $filters['search_term'];
        } else {
            $searchQuery = $msg;
        }

        try {
            // Widen the pool for cheapest/biggest/smallest/medium so a less-similar but genuine match still gets considered.
            $products = $this->supabase->semanticSearch($searchQuery, ($isAskingCheapest || $isAskingBiggest || $isAskingSmallest || $isAskingMedium) ? 40 : 15, 1);
        } catch (\Throwable $e) {
            \Log::error('ProductRecommender: semanticSearch failed', [
                'query' => $searchQuery,
                'error' => $e->getMessage(),
            ]);
            return [];
        }

        // Category Locking - runs before price, since category is the harder constraint.
        $categoryHint = null;
        if (!empty($filters['categories']) && is_array($filters['categories'])) {
            $categoryHint = $filters['categories'][0] ?? null; // LLM-extracted category
        } else {
            $categoryHint = $this->detectCategoryHint($msg); // fallback: keyword match
        }

        if ($categoryHint) {
            $locked = array_filter($products, fn($p) => strtolower($p['category']) === strtolower($categoryHint));
            // Use category matches when available.
            if (!empty($locked)) {
                $products = $locked; // keep only the matching category
            }
        }

        // Price Filter - keeps the category-locked pool if nothing fits the budget.
        if (isset($filters['price_max']) && is_numeric($filters['price_max'])) {
            $priceFiltered = array_filter($products, fn($p) => $p['price'] <= $filters['price_max']);
            if (!empty($priceFiltered)) {
                $products = $priceFiltered; // budget met, use the filtered set
            } else {
                // Flag over-budget alternatives.
                foreach ($products as &$p) {
                    $p['_priceExceedsRequested'] = (float) $filters['price_max']; // flag for an honest reply
                }
                unset($p);
            }
        }

        // Material Locking — embedding similarity doesn't guarantee material match (e.g. a paper bowl ranking for "bagasse container").
        $materialHint = $this->detectMaterialHint($msg);
        if ($materialHint) {
            $materialLocked = array_filter($products, fn ($p) => str_contains(strtolower($p['name']), $materialHint));
            if (!empty($materialLocked)) {
                $products = $materialLocked;
            }
        }

        // 4. Name-level exclusion (Lids vs Cups vs Trays)
        $products = $this->excludeByIntent($products, $msg);

        // 5. Compartment Filter
        $wantedCompartment = $filters['compartment_max'] ?? null;
        if ($wantedCompartment !== null) {
            $filtered = array_filter($products, function ($p) use ($wantedCompartment) {

                if (preg_match('/(\d+)\s*compartment/i', $p['name'], $pm)) {

                    $prodCompartments = (int)$pm[1];

                    if ($wantedCompartment >= 4) {
                        return $prodCompartments >= 4;
                    }

                    return $prodCompartments == $wantedCompartment;
                }

                return $wantedCompartment == 1;
            });

            if (!empty($filtered)) {
                $products = $filtered;
            }
        } else {
            // Fallback to regex check if LLM didn't extract compartment constraints
            $products = $this->filterByCompartmentCount($products, $msg);
        }

        // Size Filtering — targets an exact or slightly larger size.
        $products = $this->filterBySize($products, $filters);

        // Hide out-of-stock items, unless that would empty the results entirely.
        $inStock = array_filter($products, fn ($p) => (int) ($p['stock_quantity'] ?? 0) > 0);
        if (!empty($inStock)) {
            $products = $inStock;
        }

        // Prefer products whose names contain the extracted search term.
        if (!empty($filters['search_term'])) {

            $term = strtolower($filters['search_term']);

            usort($products, function ($a, $b) use ($term) {

                $scoreA = $a['similarity'] ?? 0;
                $scoreB = $b['similarity'] ?? 0;

                if (str_contains(strtolower($a['name']), $term)) {
                    $scoreA += 1;
                }

                if (str_contains(strtolower($b['name']), $term)) {
                    $scoreB += 1;
                }

                return $scoreB <=> $scoreA;
            });
        }
        
        // Similarity drop skipped when a budget was given without a category — a price ceiling is already a real constraint on its own.
        if (!$categoryHint && !isset($filters['price_max'])) {
            $products = array_filter($products, fn($p) => ($p['similarity'] ?? 0) >= 0.35);
        }

        // Rank by price for "cheapest", or when the honesty note is about to cite the cheapest price.
        if ($isAskingCheapest || isset($products[0]['_priceExceedsRequested'])) {
            $products = collect($products)->sortBy('price')->values()->all();
        }

        // Rank by parsed size descending for "biggest" — must happen before the top-3 slice. Unparseable sizes sink to the bottom.
        if ($isAskingBiggest) {
            $products = collect($products)
                ->sortByDesc(fn ($p) => $this->extractSizeMlFromName($p['name'] ?? '') ?? -1)
                ->values()
                ->all();
        }

        // Mirror of the biggest sort, ascending — PHP_INT_MAX keeps unparseable sizes at the bottom.
        if ($isAskingSmallest) {
            $products = collect($products)
                ->sortBy(fn ($p) => $this->extractSizeMlFromName($p['name'] ?? '') ?? PHP_INT_MAX)
                ->values()
                ->all();
        }

        // "Medium" ranks by distance from the median size, not an extreme end. Unparseable sizes sink to the bottom.
        if ($isAskingMedium) {
            $sizes = array_values(array_filter(array_map(
                fn ($p) => $this->extractSizeMlFromName($p['name'] ?? ''),
                $products
            ), fn ($s) => $s !== null));

            if (!empty($sizes)) {
                $median = $this->medianOf($sizes);
                $products = collect($products)
                    ->sortBy(function ($p) use ($median) {
                        $size = $this->extractSizeMlFromName($p['name'] ?? '');
                        return $size === null ? PHP_INT_MAX : abs($size - $median);
                    })
                    ->values()
                    ->all();
            }
        }

        // Last-resort fallback for a price-only request still empty — bypasses semantic search, pulls directly by price.
        if (empty($products) && isset($filters['price_max']) && is_numeric($filters['price_max'])) {
            $products = $this->supabase->getProducts(3, [
                'price_max' => $filters['price_max'],
                'sort' => 'price-desc',
            ]);
        }

        return array_values(array_slice($products, 0, 3));
    }

    /**
     * Filters products based on extracted oz, ml, or mm dimensions.
     * Prefers exact matches, or slightly larger sizes if exact match doesn't exist.
     */
    protected function filterBySize(array $products, array $filters): array
    {
        $targetOz = $filters['size_oz'] ?? null;
        $targetMl = $filters['size_ml'] ?? null;
        $targetMm = $filters['size_mm'] ?? null;

        if ($targetOz === null && $targetMl === null && $targetMm === null) {
            return $products;
        }

        // mm is a physical diameter (lid/cup rim size), not a volume — never convertible to/from oz or ml, so it gets its own pass.
        if ($targetMm !== null) {
            return $this->filterByDiameterMm($products, (int) $targetMm);
        }

        // Normalize to a single ml figure so the target matches a product name in either unit (1 oz ~= 30 ml, same as IntentExtractor).
        $targetVolumeMl = $targetMl !== null ? (int) $targetMl : ((int) $targetOz * 30);

        $matched = [];

        foreach ($products as $p) {
            $name = strtolower($p['name']);
            $productVolumeMl = null;

            if (preg_match('/(\d+)\s*ml\b/i', $name, $m)) {
                $productVolumeMl = (int) $m[1];
            } elseif (preg_match('/(\d+)\s*oz\b/i', $name, $m)) {
                $productVolumeMl = (int) $m[1] * 30;
            }

            if ($productVolumeMl === null) {
                continue;
            }

            // Prefer not downsizing, but a close smaller size beats showing every size unfiltered.
            $p['_downsized'] = $productVolumeMl < $targetVolumeMl;
            $p['_distance'] = abs($productVolumeMl - $targetVolumeMl);
            $matched[] = $p;
        }

        if (empty($matched)) {
            return $products;
        }

        usort($matched, function ($a, $b) {
            if ($a['_downsized'] !== $b['_downsized']) {
                return $a['_downsized'] <=> $b['_downsized'];
            }

            if ($a['_distance'] == $b['_distance']) {
                return ($b['similarity'] ?? 0) <=> ($a['similarity'] ?? 0);
            }

            return $a['_distance'] <=> $b['_distance'];
        });

        // Keep only the closest size tier — sorting alone still left every parseable size in the results.
        return $this->keepClosestSizeTier($matched);
    }

    protected function keepClosestSizeTier(array $matched): array
    {
        $best = $matched[0];

        return array_values(array_filter(
            $matched,
            fn ($p) => $p['_downsized'] === $best['_downsized'] && $p['_distance'] === $best['_distance']
        ));
    }

    protected function filterByDiameterMm(array $products, int $targetMm): array
    {
        $matched = [];

        foreach ($products as $p) {
            $name = strtolower($p['name']);

            if (!preg_match('/(\d+)\s*mm\b/i', $name, $m)) {
                continue;
            }

            $size = (int) $m[1];

            // Prefer not downsizing, but a close smaller diameter still beats no filtering at all.
            $p['_downsized'] = $size < $targetMm;
            $p['_distance'] = abs($size - $targetMm);
            $matched[] = $p;
        }

        if (empty($matched)) {
            return $products;
        }

        usort($matched, function ($a, $b) {
            if ($a['_downsized'] !== $b['_downsized']) {
                return $a['_downsized'] <=> $b['_downsized'];
            }

            if ($a['_distance'] == $b['_distance']) {
                return ($b['similarity'] ?? 0) <=> ($a['similarity'] ?? 0);
            }
            return $a['_distance'] <=> $b['_distance'];
        });

        return $this->keepClosestSizeTier($matched);
    }

    protected function categoryKeywordMap(): array
    {
        return [
            'cup' => 'Cups', 'cawan' => 'Cups', 'mug' => 'Cups', 'drink' => 'Cups',
            'minuman' => 'Cups', 'air' => 'Cups', '杯' => 'Cups', '饮料' => 'Cups',
            'box' => 'Containers', 'kotak' => 'Containers', 'lunch' => 'Containers',
            'bekas' => 'Containers', 'bungkusan' => 'Containers', 'bowl' => 'Containers',
            'mangkuk' => 'Containers', 'container' => 'Containers', '盒' => 'Containers', '餐盒' => 'Containers', '碗' => 'Containers', '容器' => 'Containers',
            'tray' => 'Trays', 'dulang' => 'Trays', '托盘' => 'Trays', '餐盘' => 'Trays',
            'bag' => 'Carry Bags', 'beg' => 'Carry Bags', '袋' => 'Carry Bags',
            'fork' => 'Utensils', 'spoon' => 'Utensils', 'sudu' => 'Utensils', 'garpu' => 'Utensils',
            'cutlery' => 'Utensils', 'utensil' => 'Utensils', 'peralatan' => 'Utensils', '叉' => 'Utensils', '勺' => 'Utensils', '餐具' => 'Utensils',
        ];
    }

    protected function categoryKeywordMatches(string $keyword, string $msg): bool
    {
        // Latin keywords need a word boundary, or "air" false-matches inside "hair"/"chair". CJK has no such boundary, substring match is fine there.
        return ctype_alpha($keyword)
            ? (bool) preg_match('/\b' . preg_quote($keyword, '/') . '(?:es|s)?\b/', $msg)
            : str_contains($msg, $keyword);
    }

    // "Sauce cup" is under Containers, not Cups — the generic map would misroute it into drink-cups. Checked first.
    protected function isSauceCupMessage(string $msg): bool
    {
        return (bool) preg_match('/\bsauce\s*cups?\b/i', $msg)
            || (bool) preg_match('/\b(cawan\s*sos|sos\s*cawan)\b/iu', $msg)
            || str_contains($msg, '酱料杯') || str_contains($msg, '蘸酱杯') || str_contains($msg, '酱杯');
    }

    // A category + explicit quantity (e.g. "bowls for 300 pax") is a direct request, not a business description.
    public function isDirectCategoryRequest(string $message): bool
    {
        return $this->detectCategoryHint($message) !== null
            && (bool) preg_match('/\d+\s*(pcs|pieces|units|pax|people|person|orang)\b/i', $message);
    }

    // A message naming 2+ real catalog categories directly is a compound direct product request, not a business description.
    public function isMultiCategoryDirectRequest(string $message): bool
    {
        return count($this->detectAllCategoryHints($message)) >= 2;
    }

    public function detectCategoryHint(string $msg): ?string
    {
        $msg = strtolower($msg);

        if ($this->isSauceCupMessage($msg)) {
            return 'Containers';
        }

        foreach ($this->categoryKeywordMap() as $keyword => $category) {
            if ($this->categoryKeywordMatches($keyword, $msg) && !$this->isNegatedKeyword($keyword, $msg)) {
                return $category;
            }
        }

        return null;
    }

    // Detects a named catalog material so results can be locked to it — checks "kraft paper" before plain "paper" so the more specific one wins.
    public function detectMaterialHint(string $msg): ?string
    {
        $msg = strtolower($msg);

        if (str_contains($msg, 'bagasse')) {
            return 'bagasse';
        }
        if (str_contains($msg, 'corn starch') || str_contains($msg, 'cornstarch')) {
            return 'corn starch';
        }
        if (str_contains($msg, 'kraft paper')) {
            return 'kraft paper';
        }
        if (preg_match('/\bpla\b/i', $msg)) {
            return 'pla';
        }
        if (str_contains($msg, 'molded pulp') || str_contains($msg, 'moulded pulp')) {
            return 'molded pulp';
        }
        if (str_contains($msg, 'wood')) {
            return 'wood';
        }
        if (str_contains($msg, 'paper')) {
            return 'paper';
        }

        return null;
    }

    // Skips a keyword match preceded by negation (e.g. "containers not cups") so the loop falls through.
    protected function isNegatedKeyword(string $keyword, string $msg): bool
    {
        if (!ctype_alpha($keyword)) {
            return false; // CJK negation handling would need its own pattern; not attempted here.
        }

        return (bool) preg_match(
            '/\b(not|no|don\'?t\s+(?:want|need)|bukan|tak\s*(?:mahu|nak)?)\b[^.!?]{0,15}\b' . preg_quote($keyword, '/') . '(?:es|s)?\b/i',
            $msg
        );
    }

    // Unlike detectCategoryHint() (first match only), returns every distinct category named, for compound requests like "containers and cups".
    public function detectAllCategoryHints(string $msg): array
    {
        $msg = strtolower($msg);
        $found = [];

        if ($this->isSauceCupMessage($msg)) {
            $found[] = 'Containers';
        }

        foreach ($this->categoryKeywordMap() as $keyword => $category) {
            if (in_array($category, $found, true)) {
                continue;
            }

            if ($this->categoryKeywordMatches($keyword, $msg)) {
                $found[] = $category;
            }
        }

        return $found;
    }

    protected function filterByCompartmentCount(array $products, string $msg): array
    {
        if (!preg_match('/(\d+|single|no|1)\s*[- ]?compartment/i', $msg, $m)) {
            return $products;
        }

        $wanted = is_numeric($m[1]) ? (int) $m[1] : 1;

        $filtered = array_filter($products, function ($p) use ($wanted) {
            if (preg_match('/(\d+)\s*compartment/i', $p['name'], $pm)) {
                return (int) $pm[1] === $wanted;
            }
            return $wanted === 1;
        });

        return !empty($filtered) ? array_values($filtered) : $products;
    }

    /**
     * Distinguishes "cups" (the cup itself) from "cup lids" / "lids" / "trays"
     * the exact singular word — "cups", "lids", "trays" (the plural forms
     * customers actually type)
     */
    protected function excludeByIntent(array $products, string $msg): array
    {
        $msg = strtolower($msg);

        $cupIntent  = (bool) preg_match('/\b(cups?|cawan|mugs?|drinks?|minuman|air)\b/', $msg) || str_contains($msg, '杯');
        $lidIntent  = (bool) preg_match('/\b(lids?|penutup|covers?|tutup)\b/', $msg) || str_contains($msg, '盖');
        $trayIntent = (bool) preg_match('/\b(trays?|dulang|carriers?)\b/', $msg) || str_contains($msg, '托盘') || str_contains($msg, '餐盘');

        // A negated lid mention (e.g. "no lid") excludes lidded items — previously indistinguishable from $lidIntent, which inverted the filter.
        $lidExcluded = (bool) preg_match(
            '/\b(no|not|without|nothing\s+with(?:\s+a)?|don\'?t\s+(?:want|need)(?:\s+a)?|excluding|tiada|tanpa)\b[^.!?]{0,20}\b(lids?|covers?|penutup|tutup)\b/i',
            $msg
        );

        // Plain "cups" with no lid mentioned — exclude lid/cover items. A lid is never a valid cup substitute.
        if ($cupIntent && !$lidIntent) {
            $products = array_filter($products, fn ($p) => !$this->isGenuineLidOrCoverProduct($p['name']));
        }

        // Excludes tray items from a cup search only when trays aren't also wanted — unlike lids, a combined request is valid.
        if ($cupIntent && !$trayIntent) {
            $products = array_filter($products, function ($p) {
                $name = strtolower($p['name']);
                return !str_contains($name, 'tray')
                    && !str_contains($name, 'carrier');
            });
        }

        // Customer explicitly does NOT want a lid/cover — exclude lidded items regardless of $cupIntent.
        if ($lidExcluded) {
            $products = array_filter($products, fn ($p) => !$this->isGenuineLidOrCoverProduct($p['name']));
        }
        // Customer only wants lids
        elseif ($lidIntent && !$cupIntent) {

            $lidsOnly = array_filter($products, fn ($p) => $this->isGenuineLidOrCoverProduct($p['name']));

            if (!empty($lidsOnly)) {
                $products = $lidsOnly;
            }
        }

        // Customer want trays and lids
        if ($trayIntent && !$lidIntent) {
            $traysOnly = array_filter($products, fn($p) => str_contains(strtolower($p['name']), 'tray'));
            if (!empty($traysOnly)) {
                $products = $traysOnly;
            }
        }

        return $products;
    }

    // A genuine lid/cover SKU has "lid"/"cover" without a preceding negation (e.g. "Cup Without Lid" is a cup, not a lid).
    protected function isGenuineLidOrCoverProduct(string $name): bool
    {
        $name = strtolower($name);

        $isLid = (bool) preg_match('/\blid\b/', $name) && !preg_match('/\b(without|no)\s+lid\b/', $name);
        $isCover = (bool) preg_match('/\bcover\b/', $name) && !preg_match('/\b(without|no)\s+cover\b/', $name);

        return $isLid || $isCover;
    }

    // Normalizes a product name's oz/ml size to ml (1oz = 30ml), same conversion used everywhere in this class.
    protected function extractSizeMlFromName(string $name): ?int
    {
        $name = strtolower($name);

        if (preg_match('/(\d+)\s*ml\b/i', $name, $m)) {
            return (int) $m[1];
        }

        if (preg_match('/(\d+)\s*oz\b/i', $name, $m)) {
            return (int) $m[1] * 30;
        }

        return null;
    }

    // Plain median, computed directly since a Collection helper may not exist across Laravel versions.
    protected function medianOf(array $numbers): float
    {
        sort($numbers);
        $count = count($numbers);
        $mid = intdiv($count, 2);

        return $count % 2 === 0
            ? ($numbers[$mid - 1] + $numbers[$mid]) / 2
            : $numbers[$mid];
    }

    // Strips oz/ml/mm numbers and the word "cup" from search text — "cup" alone still biases non-Cups searches.
    public function stripCupLanguage(string $text): string
    {
        $text = preg_replace('/\b\d+\s*(oz|ml|mm)\b/i', '', $text);
        $text = preg_replace('/\b(cups?|cawan)\b/i', '', $text);
        $text = str_replace('杯', '', $text);

        return $text;
    }

    // True if a cup was requested with no size given anywhere recent, so the customer should be asked.
    public function needsCupSizeClarification(string $message, array $history): bool
    {
        if (preg_match('/\b[A-Z]{2,}-[A-Z0-9]+-\d+\b/i', $message)) {
            return false;
        }

        // "Cheapest" is itself a complete, size-agnostic request — asking for a size first defeats the point.
        if (IntentClassifier::isCheapestQuery($message)) {
            return false;
        }

        // Same idea — "the biggest/smallest/medium size you have" already answers the size question.
        if (
            IntentClassifier::isBiggestQuery($message)
            || IntentClassifier::isSmallestQuery($message)
            || IntentClassifier::isMediumQuery($message)
        ) {
            return false;
        }

        // "Compare all your cup options" is asking about the whole category, not picking one SKU.
        if (IntentClassifier::isCompareAllQuery($message)) {
            return false;
        }

        if ($this->detectCategoryHint($message) !== 'Cups') {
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

    // Regex-based fallback extraction of price/size filters from the message and recent history.
    public function parseSearchFilters(string $message, array $history): array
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

        // 2+ distinct sizes of the same unit (e.g. "compare 2oz and 4oz") want both shown, not just the first match.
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

    // Fires when nothing met the requested size — tells the customer honestly instead of silently substituting. Skips within 30ml tolerance.
    public function buildSizeExceedsNote(array $products, string $lang): ?string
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

    // Mirror of buildSizeExceedsNote() — fires when the closest match had to size UP instead of down. Same 30ml tolerance.
    public function buildSizeUndersizedNote(array $products, string $lang): ?string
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

    // States a size conversion as fact (e.g. "500ml" -> our 16oz), instead of leaving it to the LLM's narrative.
    public function buildSizeConvertedNote(int|float $fromMl, int|float $toOz, string $lang): string
    {
        return match ($lang) {
            'ms' => "Saiz {$fromMl}ml paling hampir dengan saiz {$toOz}oz kami:",
            'zh' => "{$fromMl}ml 最接近我们的 {$toOz}oz 尺寸：",
            default => "{$fromMl}ml is closest to our {$toOz}oz size:",
        };
    }

    // Fires when nothing met the stated budget and the price filter fell back to over-budget results — states that honestly.
    public function buildPriceExceedsNote(array $products, string $lang): ?string
    {
        if (empty($products) || !isset($products[0]['_priceExceedsRequested'])) {
            return null;
        }

        $requested = $products[0]['_priceExceedsRequested'];
        $cheapest = number_format(min(array_column($products, 'price')), 2);
        $requestedFormatted = rtrim(rtrim(number_format($requested, 2), '0'), '.');

        return match ($lang) {
            'ms' => "Maaf, tiada pilihan pada harga bawah RM{$requestedFormatted} untuk ini. Pilihan termurah kami ialah RM{$cheapest}:",
            'zh' => "抱歉，没有低于 RM{$requestedFormatted} 的选项。我们最便宜的选择是 RM{$cheapest}：",
            default => "Sorry, there's nothing under RM{$requestedFormatted} for this — our cheapest option is RM{$cheapest}:",
        };
    }
}