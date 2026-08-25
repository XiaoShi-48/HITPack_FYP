<?php

namespace App\Services\Chat;

class KnowledgeResponder
{
    protected array $topics = [
        'pla' => [
            'en' => 'PLA (Polylactic Acid) is a bioplastic made from fermented plant starch, usually corn or sugarcane. It looks and performs like plastic but breaks down under industrial composting conditions.',
            'ms' => 'PLA (Polylactic Acid) ialah bioplastik yang diperbuat daripada kanji tumbuhan yang ditapai, biasanya jagung atau tebu. Ia berfungsi seperti plastik tetapi terurai di bawah keadaan pengkomposan industri.',
            'zh' => 'PLA（聚乳酸）是由发酵植物淀粉（通常是玉米或甘蔗）制成的生物塑料。它的外观和性能类似塑料，但可在工业堆肥条件下分解。',
        ],
        'bagasse' => [
            'en' => 'Bagasse is the fibrous pulp left over after sugarcane is crushed for juice. It\'s pressed into sturdy, compostable packaging like plates, bowls, and clamshells.',
            'ms' => 'Bagasse ialah pulpa berserat yang tertinggal selepas tebu diproses untuk jus. Ia ditekan menjadi pembungkusan yang kukuh dan boleh dikomposkan seperti pinggan, mangkuk, dan kotak makanan.',
            'zh' => '蔗渣是甘蔗榨汁后残留的纤维浆。它被压制成坚固、可堆肥的包装，如餐盘、碗和餐盒。',
        ],
        'compostable' => [
            'en' => 'Compostable means the material fully breaks down into non-toxic, nutrient-rich matter under composting conditions, usually within weeks to months. Not all biodegradable items are compostable — compostable is a stricter standard.',
            'ms' => 'Boleh dikomposkan bermaksud bahan tersebut terurai sepenuhnya menjadi bahan tidak toksik dan kaya nutrien di bawah keadaan pengkomposan, biasanya dalam beberapa minggu hingga bulan. Tidak semua item biodegradasi boleh dikomposkan — ia adalah standard yang lebih ketat.',
            'zh' => '可堆肥意味着材料在堆肥条件下完全分解为无毒、富含养分的物质，通常需要几周到几个月。并非所有可生物降解的物品都可堆肥——可堆肥是更严格的标准。',
        ],
        'general' => [
            'en' => 'Biodegradable packaging is made from natural materials that decompose naturally over time, reducing landfill waste and plastic pollution compared to conventional plastics.',
            'ms' => 'Pembungkusan biodegradasi diperbuat daripada bahan semula jadi dan boleh terurai secara semula jadi dari masa ke masa, mengurangkan sisa pelupusan dan pencemaran plastik berbanding plastik konvensional.',
            'zh' => '环保包装由天然材料制成，会随着时间自然分解，与传统塑料相比可减少垃圾填埋和塑料污染。',
        ],
        // A skeptical "is this real or just marketing" question got the same flat 'general' definition
        // as any other biodegradable question — technically accurate but non-responsive to the actual
        // doubt being raised, which reads as evasive. This answers the skepticism directly instead.
        'skepticism' => [
            'en' => "It's genuine, not just marketing — our packaging is made from real plant-based materials (corn starch, bagasse, kraft paper, PLA) that actually break down under composting conditions, unlike conventional plastic. Happy to go into the specifics for any product you're considering.",
            'ms' => 'Ia sebenar, bukan sekadar pemasaran — pembungkusan kami diperbuat daripada bahan berasaskan tumbuhan (kanji jagung, bagasse, kertas kraf, PLA) yang benar-benar terurai di bawah keadaan pengkomposan, tidak seperti plastik konvensional. Saya boleh terangkan lebih lanjut untuk produk tertentu jika perlu.',
            'zh' => '这是真实的，不只是营销手段——我们的包装采用真正的植物基材料（玉米淀粉、蔗渣、牛皮纸、PLA），在堆肥条件下真正会分解，与传统塑料不同。如需了解具体产品的详情，我可以进一步说明。',
        ],
    ];

    public function canAnswer(string $msg): bool
    {
        if (preg_match('/\b(available|availability|stock|in stock|have stock|still available)\b/i', $msg)) {
            return false;
        }

        if (preg_match('/\b(tell me more|more about|details? (on|about|for)|info(?:rmation)? (on|about))\b/i', $msg)) {
            return false;
        }

        // Browsing/purchase intent ("bagasse products") wants product cards, not a material definition.
        if (preg_match('/\b(products?|items?|show me|recommend|buy|purchase|order|looking for|do you (?:have|sell)|got any)\b/i', $msg)) {
            return false;
        }

        return (bool) preg_match('/\b(biodegradable|bagasse|pla|compostable|kompos)\b/i', $msg)
            || (bool) preg_match('/\b(what material|apa bahan|material.*(made|used)|bahan.*diperbuat)\b/i', $msg);
    }

    /**
     * Broader trigger than canAnswer() — used to decide whether an
     * unrecognized question should escalate to the knowledge-cache/Tavily
     * fallback instead of falling straight into product search. Only for
     * genuine questions (what/how/why/is/does/vs) that aren't a browsing,
     * purchase, or availability request — same exclusions as canAnswer().
     */
    public function canAnswerGenerically(string $msg): bool
    {
        if (preg_match('/\b(available|availability|stock|in stock|have stock|still available)\b/i', $msg)) {
            return false;
        }

        if (preg_match('/\b(products?|items?|show me|recommend|buy|purchase|order|looking for|do you (?:have|sell)|got any|add to cart|compare|options?|which (?:one|is)|cheapest|most cost[- ]effective)\b/i', $msg)) {
            return false;
        }

        // Same idea, non-English browsing/purchase-intent phrasing — the English-only check above missed
        // Chinese "有...吗" / "有没有" (do you have) and "推荐" (recommend), and Malay "cadang(kan)"
        // (recommend) / "produk" (products). Found this session that a direct request like "有包装盒吗"
        // (do you have packaging boxes) fell through to the generic-question check below (it matches the
        // Chinese question word "吗") and got a false "not found" answer from Tavily instead of an actual
        // product search, even though HITPack does sell that category.
        // Category names (cups, containers, bags, trays, utensils) mirror ProductRecommender's own
        // categoryKeywordMap() — found this session that "你们卖什么产品？" (what products) was already
        // excluded via "产品" below, but "你们卖什么杯子？" (what cups) named a specific category instead
        // of the generic word and slipped past this check entirely, misrouting a real product-browse
        // question into the knowledge/Tavily path.
        if (
            preg_match('/\b(cadang(?:kan)?|produk|nak\s+beli|hendak\s+beli|ada\s+jual)\b/iu', $msg)
            || preg_match('/有没有|有.{0,6}吗|推荐|产品|商品|杯|容器|托盘|餐具|袋|餐盒|餐盘/u', $msg)
        ) {
            return false;
        }

        if (preg_match('/\b([A-Z]{2,}-[A-Z0-9]+-\d+)\b/i', $msg)) {
            return false; // a specific product code belongs to the product-lookup path, not knowledge
        }

        // A business self-description ("thinking of opening...", "I run a...") belongs to the business-scenario path, not a live web search — otherwise a question like "what do I need" gets answered with real but off-topic business-permit/registration advice pulled from the web instead of a packaging recommendation.
        // Also covers a third-person subject ("our stall does economy rice") and a gerund construction
        // ("started a small business selling kuih") — found this session that neither matched the
        // original i/we+verb pattern, so a business question phrased this way fell through to this
        // knowledge/Tavily path instead of the business-scenario recommendation flow.
        if (preg_match('/\b(i\s+(?:own|run|have|operate|sell|manage|do|offer|provide)|we\s+(?:own|run|have|operate|sell|manage|do|offer|provide)|owner|opening\s+a|starting\s+a|my\s+(?:business|shop|stall|store)|our\s+(?:business|shop|stall|store)|business\s+selling|stall\s+selling)\b/i', $msg)) {
            return false;
        }

        // Same idea, non-English ownership/possessive phrasing — the English-only check above missed Malay
        // "kedai kopi saya" (my coffee shop, no explicit ownership verb, just a possessive noun phrase) and
        // Chinese equivalents. Found this session that this exact pattern, combined with a common Malay
        // question word like "apa"/"boleh", fell through to the generic question check below and got
        // answered by a live web search grounded on an unrelated page instead of the business-scenario flow.
        if (
            preg_match('/\b(saya\s+(?:ada|jual|memiliki|uruskan)|kedai\s+(?:\w+\s+)?saya|gerai\s+(?:\w+\s+)?saya|stor\s+(?:\w+\s+)?saya|perniagaan\s+saya|untuk\s+kedai\s+saya)\b/iu', $msg)
            || preg_match('/我(?:开|卖|经营)|我的(?:.{0,6}?)(?:店|摊|生意)/u', $msg)
        ) {
            return false;
        }

        // "I don't know, what do you have?" is answering an open product clarification (size, capacity,
        // etc.) by asking to see the available options — not a genuine educational question — even
        // though it contains "what", which would otherwise match the generic trigger below. Found this
        // session that this exact phrasing hijacked a container-size follow-up into the knowledge/Tavily
        // path entirely, bypassing product search that had already correctly resolved category and
        // compartment from earlier in the conversation.
        if (
            preg_match('/\b(don\'?t know|not sure|no idea)\b/i', $msg)
            && preg_match('/\bwhat\b.*\b(do you have|you have|options|available|sizes?)\b/i', $msg)
        ) {
            return false;
        }

        // Broader version of the same problem — ANY question about available sizes (e.g. "what is the
        // biggest size you have for cup?", "what sizes do you offer?") is a catalog/product question,
        // not an educational one, even without the "don't know" phrasing above. Found this session that
        // this kept hijacking a direct size-availability question into the knowledge/Tavily path,
        // bypassing product search (and the biggest/smallest/medium size-tier handling) entirely.
        if (
            preg_match('/\bsizes?\b/i', $msg)
            && (
                preg_match('/\b(what|which)\b.*\b(size|sizes)\b.*\b(you have|do you have|available|offer|carry)\b/i', $msg)
                || IntentClassifier::isBiggestQuery($msg)
                || IntentClassifier::isSmallestQuery($msg)
                || IntentClassifier::isMediumQuery($msg)
            )
        ) {
            return false;
        }

        // Found this session that this check only recognized English question words, silently
        // excluding genuine Malay/Chinese knowledge questions from ever reaching the Tavily/cache path
        // — they'd still get answered (by the general LLM pipeline), just never cached, so every repeat
        // of the same non-English question paid the full search+LLM cost again.
        $hasQuestionWord = (bool) preg_match(
            '/\b(what|how|why|is|does|can|explain|difference between|vs|apa|kenapa|mengapa|bagaimana|macam\s*mana|boleh|adakah|bolehkah)\b/i',
            $msg
        );

        $hasChineseQuestionWord = str_contains($msg, '什么') || str_contains($msg, '为什么')
            || str_contains($msg, '怎么') || str_contains($msg, '如何')
            || str_contains($msg, '是否') || str_contains($msg, '可以')
            || str_contains($msg, '吗');

        return $hasQuestionWord || $hasChineseQuestionWord;
    }

    public function answer(string $lang, string $msg = ''): string
    {
        $topic = $this->detectTopic($msg);

        return $this->topics[$topic][$lang] ?? $this->topics[$topic]['en'];
    }

    // Exposes which topic answer() will use, so the caller can decide whether to attach real matching
    // products alongside the definition (only makes sense for topics with a literal, exact material name
    // to search by — see OpenRouterService).
    public function topicFor(string $msg): string
    {
        return $this->detectTopic($msg);
    }

    protected function detectTopic(string $msg): string
    {
        $msg = strtolower($msg);

        // Checked first — a skeptical "is this real or just marketing" question needs a direct answer
        // to that doubt, not the flat material definition 'general' gives further down.
        if ($this->isSkepticalQuestion($msg)) {
            return 'skepticism';
        }

        if (preg_match('/\bpla\b/', $msg)) {
            return 'pla';
        }

        if (preg_match('/\bbagasse\b/', $msg)) {
            return 'bagasse';
        }

        if (preg_match('/\b(compostable|kompos)\b/', $msg)) {
            return 'compostable';
        }

        return 'general';
    }

    protected function isSkepticalQuestion(string $msg): bool
    {
        return (bool) preg_match('/\b(just marketing|marketing gimmick|marketing trick|greenwashing|gimmick|scam|fake|just (a\s+)?label|just for show|just hype|buzzword)\b/i', $msg)
            || (bool) preg_match('/\b(hanya pemasaran|muslihat|hanya label|penipuan)\b/i', $msg)
            || str_contains($msg, '只是营销') || str_contains($msg, '噱头') || str_contains($msg, '忽悠') || str_contains($msg, '骗人');
    }
}