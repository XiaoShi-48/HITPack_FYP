<?php

namespace App\Services\Chat;

use App\Services\SupabaseService;

class ProductRecommender
{
    public function __construct(protected SupabaseService $supabase) {}

    public function recommend(string $msg, array $filters = []): array
    {
        // Detected up front so it can override the final ranking below — otherwise the top-3-by-similarity truncation happens before any price sort runs, and the true cheapest item can get cut before it's ever considered.
        $isAskingCheapest = IntentClassifier::isCheapestQuery($msg);

        // Same idea for "the biggest/smallest/medium size you have" — otherwise the true
        // largest/smallest/middle item can rank low on similarity and get cut before the size sort below
        // ever sees it, same as cheapest's problem. Medium needs the full size spread in the pool to
        // find an accurate middle, not just whichever 15 happened to rank highest on similarity.
        $isAskingBiggest = IntentClassifier::isBiggestQuery($msg);
        $isAskingSmallest = IntentClassifier::isSmallestQuery($msg);
        $isAskingMedium = IntentClassifier::isMediumQuery($msg);

        // 1. Determine Search Context Query — trust IntentExtractor's search_term over mixing it back with the whole sentence.
        if (!empty($filters['search_term'])) {
            $searchQuery = $filters['search_term'];
        } else {
            $searchQuery = $msg;
        }

        try {
            // Widen the pool for "cheapest"/"biggest"/"smallest"/"medium" so a genuinely cheap, large, small, or middling but less-similar item still gets considered.
            $products = $this->supabase->semanticSearch($searchQuery, ($isAskingCheapest || $isAskingBiggest || $isAskingSmallest || $isAskingMedium) ? 40 : 15, 1);
        } catch (\Throwable $e) {
            \Log::error('ProductRecommender: semanticSearch failed', [
                'query' => $searchQuery,
                'error' => $e->getMessage(),
            ]);
            return [];
        }

        // 2. Category Locking (Prefer LLM Category over old hardcoded keyword map) — runs BEFORE
        // the price filter below, since category is the harder constraint. Found this session that
        // filtering by price FIRST could eliminate every product in the requested category (e.g. no
        // cup exists under RM50, since the cheapest one is RM145), leaving category-locking nothing
        // to lock onto — it then silently fell back to unfiltered results, showing an unrelated but
        // cheap Carry Bag while the reply text still confidently called it a "16oz cup".
        $categoryHint = null;
        if (!empty($filters['categories']) && is_array($filters['categories'])) {
            // First category extracted by LLM IntentExtractor
            $categoryHint = $filters['categories'][0] ?? null;
        } else {
            // Fallback to keyword matching if LLM didn't specify a category
            $categoryHint = $this->detectCategoryHint($msg);
        }

        if ($categoryHint) {
            $locked = array_filter($products, fn($p) => strtolower($p['category']) === strtolower($categoryHint));
            if (!empty($locked)) {
                $products = $locked;
            }
        }

        // 3. Price Filter (Deterministic Rule) — softer than category: if nothing in the
        // (already category-locked) pool fits the stated budget, keep the category-correct
        // results anyway rather than falling through to a cheaper item in the wrong category.
        if (isset($filters['price_max']) && is_numeric($filters['price_max'])) {
            $priceFiltered = array_filter($products, fn($p) => $p['price'] <= $filters['price_max']);
            if (!empty($priceFiltered)) {
                $products = $priceFiltered;
            } else {
                // Nothing in the category-locked pool meets the stated budget — tag the pool so
                // buildPriceExceedsNote() can tell the customer honestly instead of the reply text
                // claiming the shown (over-budget) product "fits your request".
                foreach ($products as &$p) {
                    $p['_priceExceedsRequested'] = (float) $filters['price_max'];
                }
                unset($p);
            }
        }

        // 3b. Material Locking — a different-material product (e.g. paper bowl) can still rank for "bagasse container", since embedding similarity doesn't guarantee material match.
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

        // 6. Size Filtering (size_oz, size_ml, size_mm) — Target exact or slightly larger size
        $products = $this->filterBySize($products, $filters);

        // 6b. Hide out-of-stock items — skipped only if it would empty the result entirely, so a fully out-of-stock category still shows something.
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
        
        // 7. Similarity threshold drop when no category lock — skipped when a budget was given without
        // a category (e.g. "budget rm500 je apa boleh dapat"). A price ceiling is already a real,
        // explicit constraint on its own; found this session that also requiring embedding similarity
        // to a category-less, low-signal message on top of it was throwing away every candidate and
        // returning no products at all for a perfectly answerable "what can I get for RM500" question.
        if (!$categoryHint && !isset($filters['price_max'])) {
            $products = array_filter($products, fn($p) => ($p['similarity'] ?? 0) >= 0.35);
        }

        // Rank by price for "cheapest" — must happen before the top-3 slice below, or the true cheapest item is already gone.
        if ($isAskingCheapest) {
            $products = collect($products)->sortBy('price')->values()->all();
        }

        // Rank by parsed size (oz/ml, normalized to ml) descending for "the biggest size you have" —
        // same reasoning as cheapest: must happen before the top-3 slice, or the true largest item is
        // already gone. Products with no parseable size in their name sink to the bottom rather than
        // accidentally sorting first.
        if ($isAskingBiggest) {
            $products = collect($products)
                ->sortByDesc(fn ($p) => $this->extractSizeMlFromName($p['name'] ?? '') ?? -1)
                ->values()
                ->all();
        }

        // Mirror of the biggest sort above, ascending — unparseable sizes sink to the bottom via
        // PHP_INT_MAX instead of floating to the top the way -1 would in an ascending sort.
        if ($isAskingSmallest) {
            $products = collect($products)
                ->sortBy(fn ($p) => $this->extractSizeMlFromName($p['name'] ?? '') ?? PHP_INT_MAX)
                ->values()
                ->all();
        }

        // "Medium" isn't an extreme like biggest/smallest — it's the middle tier, so rank by distance
        // from the median parseable size instead of sorting to one end. Products with no parseable size
        // are excluded from the median calculation and sink to the bottom (arbitrarily "far" from it).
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

        // Last-resort fallback for a price-only request (e.g. "budget rm500 je apa boleh dapat") that
        // still came up empty after everything above. Found this session that IntentExtractor's own
        // category/search-term guess is unstable for this kind of vague phrasing — it inconsistently
        // invents a category on some runs and not others, and either way can squeeze the semantic-search
        // result down to nothing even though plenty of catalog items are within budget. Deliberately not
        // gated on categoryHint/filters['categories'] — tried that, but the model's occasional spurious
        // category guess on this exact same vague message kept blocking the rescue. Bypasses semantic
        // search entirely and pulls directly by price, so a genuinely answerable "what can I get for
        // RM500" question never comes back empty just because the classifier had an off run.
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

            // Prefer not downsizing, but a close smaller size still beats showing every size unfiltered — e.g. "500ml" should surface the closest 16oz (~480ml) cup, not every cup in stock.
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

        // Keep only the closest size tier (e.g. all exact 16oz matches, or if none exist, all
        // products at the single nearest distance) — sorting alone left every parseable size in
        // the results, so "16oz cups" was also returning 8oz/12oz cups ranked lower but still shown.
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
        // Latin keywords need a word boundary or "air" (water/drink) false-matches inside "hair", "chair", "repair"; allow a trailing s/es for plurals ("cups", "boxes"). CJK has no such boundary concept, so substring match stays fine there.
        return ctype_alpha($keyword)
            ? (bool) preg_match('/\b' . preg_quote($keyword, '/') . '(?:es|s)?\b/', $msg)
            : str_contains($msg, $keyword);
    }

    // "Sauce cup" is catalogued under Containers, not Cups (see the sauce-cup upsell block in
    // OpenRouterService, which already hardcodes 'categories' => ['Containers'] for exactly this
    // reason) — but the generic keyword map below matches "cup" on its own and would otherwise
    // misroute "compare 2oz and 4oz sauce cup" into the drink-cup category, where those sizes don't
    // exist at all, producing a nonsense "our smallest is 8oz" reply about the wrong product line
    // entirely. Checked before the generic map so "sauce" in front of "cup" always wins.
    protected function isSauceCupMessage(string $msg): bool
    {
        return (bool) preg_match('/\bsauce\s*cups?\b/i', $msg)
            || (bool) preg_match('/\b(cawan\s*sos|sos\s*cawan)\b/iu', $msg)
            || str_contains($msg, '酱料杯') || str_contains($msg, '蘸酱杯') || str_contains($msg, '酱杯');
    }

    // A category + explicit quantity (e.g. "need bowls for 300 pax") is a direct product request, not a business description. "orang" = Malay for "people".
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
    protected function detectMaterialHint(string $msg): ?string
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

    // skip a keyword match preceded by a negation word so the loop falls through to the requested category.
    // e.g.: "never mind, containers not cups"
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

    // Unlike detectCategoryHint() (first match only), returns every distinct category named in the
    // message — needed to recognize a compound request like "containers... and cup..." as naming TWO
    // categories, not just the first one found.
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

        // A lid/cover mention preceded by a negation word within a few words means the customer wants
        // to EXCLUDE lidded items ("nothing with a lid", "no lid", "without a cover") — found this
        // session that this was previously indistinguishable from $lidIntent above, which inverted the
        // filter to show ONLY lidded products, the exact opposite of what was asked.
        $lidExcluded = (bool) preg_match(
            '/\b(no|not|without|nothing\s+with(?:\s+a)?|don\'?t\s+(?:want|need)(?:\s+a)?|excluding|tiada|tanpa)\b[^.!?]{0,20}\b(lids?|covers?|penutup|tutup)\b/i',
            $msg
        );

        // Plain "cups" with no lid/cover mentioned — exclude lid/cover accessory items. Split out from
        // the tray/carrier exclusion below (previously bundled under one "!$lidIntent && !$trayIntent"
        // condition) — a lid is never a valid substitute for "cup" regardless of whether trays are ALSO
        // being discussed elsewhere (e.g. a combined "cups and trays" café conversation), but found this
        // session that requiring !$trayIntent here let a "Cold Cup Lid" rank ahead of the actual cup in
        // exactly that combined scenario.
        if ($cupIntent && !$lidIntent) {
            $products = array_filter($products, fn ($p) => !$this->isGenuineLidOrCoverProduct($p['name']));
        }

        // Separately, exclude tray/carrier-named items from a cup search only when trays aren't ALSO
        // wanted — unlike lids, a joint "cups and trays" request is a real, valid combined intent, so
        // tray products shouldn't be stripped out of contention entirely in that case.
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

    // A product is a genuine lid/cover SKU only if "lid"/"cover" appears WITHOUT an immediately
    // preceding negation — "Cornstarch Cold Cup Lid" is a real lid product, but "Bio Bagasse Cup
    // Without Lid" is a cup describing what it does NOT include. Plain substring matching on product
    // names can't tell these apart, which excluded a genuine exact-size cup match from its own search
    // results this session; shared by every lid/cover check in excludeByIntent() above.
    protected function isGenuineLidOrCoverProduct(string $name): bool
    {
        $name = strtolower($name);

        $isLid = (bool) preg_match('/\blid\b/', $name) && !preg_match('/\b(without|no)\s+lid\b/', $name);
        $isCover = (bool) preg_match('/\bcover\b/', $name) && !preg_match('/\b(without|no)\s+cover\b/', $name);

        return $isLid || $isCover;
    }

    // Normalizes a product name's oz/ml size to ml, for the "biggest size" sort above — same
    // conversion (1oz = 30ml) used everywhere else in this class so results stay consistent.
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

    // Plain median, computed directly rather than relying on a Collection helper that may not exist
    // across Laravel versions — used to find the "medium" size tier.
    protected function medianOf(array $numbers): float
    {
        sort($numbers);
        $count = count($numbers);
        $mid = intdiv($count, 2);

        return $count % 2 === 0
            ? ($numbers[$mid - 1] + $numbers[$mid]) / 2
            : $numbers[$mid];
    }

    // Strips oz/ml/mm numbers AND the word "cup" from search text, since the word alone still biases a non-Cups category search toward cup-shaped items even with the numeric filter removed.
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

        // A message naming 2+ distinct sizes of the same unit (e.g. "compare 2oz and 4oz") wants both shown, not collapsed down to whichever this regex matches first.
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

    // Fires when a downsize was needed because nothing met the requested size — tells the customer our largest instead of silently substituting. Skipped within a 30ml tolerance, since that's the same real-world size once rounding is accounted for.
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

    // Mirror image of buildSizeExceedsNote() — fires when the closest match had to be sized UP instead of down (e.g. "5oz" -> our smallest is 8oz), a gap neither of the other two notes catches. Same 30ml tolerance.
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

    // Fires when the stated size was converted to our catalog's unit (e.g. "500ml" -> our 16oz cup) — states the conversion as fact instead of leaving it to the LLM's inconsistent narrative.
    public function buildSizeConvertedNote(int|float $fromMl, int|float $toOz, string $lang): string
    {
        return match ($lang) {
            'ms' => "Saiz {$fromMl}ml paling hampir dengan saiz {$toOz}oz kami:",
            'zh' => "{$fromMl}ml 最接近我们的 {$toOz}oz 尺寸：",
            default => "{$fromMl}ml is closest to our {$toOz}oz size:",
        };
    }

    // Fires when nothing in the category-locked pool met the stated price ceiling, so the price
    // filter (see recommend() step 3) fell back to showing over-budget results instead of an empty
    // set — tells the customer honestly instead of the reply text claiming the shown price "fits
    // your request". Mirrors buildSizeExceedsNote()'s pattern of reading metadata tagged during filtering.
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