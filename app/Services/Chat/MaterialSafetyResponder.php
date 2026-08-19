<?php

namespace App\Services\Chat;

use App\Services\SupabaseService;
use Illuminate\Support\Facades\Cache;

// Answers deterministic material-safety questions (composting, microwave) without an LLM call,
// using hardcoded per-material facts instead of routing through Tavily/LLM synthesis.
class MaterialSafetyResponder
{
    public function __construct(
        protected ProductRecommender $products,
        protected SupabaseService $supabase
    ) {}

    // Checked before canAnswer() below, so a home-vs-industrial composting question isn't answered with the generic material definition instead.
    // No \b around "kompos" — Malay affixes attach directly to the root with no space (e.g. "dikomposkan").
    public function respondComposting(string $message, string $msg, string $lang, array $contextProducts): ?array
    {
        $hasCompostWord = (bool) preg_match('/\bcompost\w*\b/i', $message)
            || (bool) preg_match('/kompos/iu', $message)
            || str_contains($message, '堆肥');
        $hasHomeOrIndustrialWord = (bool) preg_match('/\b(home|backyard|industrial|commercial)\b/i', $message)
            || (bool) preg_match('/\b(rumah|industri|komersial)\b/iu', $message)
            || str_contains($message, '家庭') || str_contains($message, '工业') || str_contains($message, '商业');

        if (!$hasCompostWord || !$hasHomeOrIndustrialWord) {
            return null;
        }

        $materials = $this->resolveMaterials($message, $msg, $contextProducts);

        $facts = array_values(array_filter(array_map(
            fn ($m) => $this->materialCompostingFact($m, $lang),
            $materials
        )));

        if (empty($facts)) {
            return null;
        }

        return [
            'reply' => $this->formatFacts($facts, $lang),
            'products' => $contextProducts,
        ];
    }

    // Bypasses Tavily/LLM entirely — the web-search + LLM-judgment steps downstream were found unreliable even when properly grounded, so a hardcoded answer is more consistent.
    public function respondMicrowave(string $message, string $msg, string $lang, array $contextProducts): ?array
    {
        // Malaysian Malay speech commonly borrows the English word "microwave" as-is, so no separate
        // Malay keyword is needed — but Chinese has its own term ("微波"/"微波炉"), and without it this
        // check silently missed every Chinese microwave question, letting it fall through to the general
        // LLM reply, which hallucinated a claim contradicting the actual (correct) hardcoded fact below.
        if (!preg_match('/\bmicrowave\b/i', $message) && !str_contains($message, '微波')) {
            return null;
        }

        $materials = $this->resolveMaterials($message, $msg, $contextProducts);

        $facts = array_values(array_filter(array_map(
            fn ($m) => $this->materialMicrowaveFact($m, $lang),
            $materials
        )));

        if (empty($facts)) {
            return null;
        }

        return [
            'reply' => $this->formatFacts($facts, $lang),
            'products' => $contextProducts,
        ];
    }

    // Shared material-resolution order: keyword scan (an explicit material named in THIS message) -> context product's material -> category default.
    // Keyword scan goes first — if the customer names a material directly ("a bagasse container"), that's a stronger
    // signal than whatever product happens to still be in context from an earlier, unrelated turn.
    protected function resolveMaterials(string $message, string $msg, array $contextProducts, bool $includeKeywordScan = true): array
    {
        $materials = [];

        if ($includeKeywordScan) {
            // Chinese/Malay names for the same materials — the terms match what's already used in the
            // hardcoded fact translations below. A compound term like 牛皮纸/"kraft paper" also contains
            // 纸/"paper" as a substring, so both can match — same pre-existing behavior as the English-only
            // version had for "kraft paper", just carried over rather than newly introduced here.
            $materialKeywords = [
                'bagasse' => ['bagasse', '蔗渣'],
                'corn starch' => ['corn starch', 'cornstarch', 'kanji jagung', '玉米淀粉'],
                'kraft paper' => ['kraft paper', 'kertas kraf', '牛皮纸'],
                'wood' => ['wood', 'wooden', 'kayu', '木'],
                'molded pulp' => ['molded pulp', 'moulded pulp', 'pulpa acuan', '模压纸浆'],
                'paper' => ['paper', 'kertas', '纸'],
            ];

            foreach ($materialKeywords as $material => $keywords) {
                foreach ($keywords as $keyword) {
                    if (str_contains($msg, $keyword)) {
                        $materials[] = $material;
                        break;
                    }
                }
            }

            if (preg_match('/\bpla\b/i', $msg)) {
                $materials[] = 'PLA';
            }
        }

        if (empty($materials) && !empty($contextProducts[0]['name'])) {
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

        return $materials;
    }

    // Formats one or more material facts into a reply — a single fact stands alone, multiple get a "depends on material" intro with bullets.
    protected function formatFacts(array $facts, string $lang): string
    {
        if (count($facts) === 1) {
            return mb_strtoupper(mb_substr($facts[0], 0, 1)) . mb_substr($facts[0], 1);
        }

        $intro = match ($lang) {
            'ms' => 'Bergantung pada bahan:',
            'zh' => '取决于材质：',
            default => 'Depends on the material:',
        };

        return $intro . "\n" . implode("\n", array_map(
            fn ($f) => '- ' . mb_strtoupper(mb_substr($f, 0, 1)) . mb_substr($f, 1),
            $facts
        ));
    }

    // Hardcoded, zero-LLM microwave-safety fact per material — DRAFT WORDING, based on general industry knowledge, not HITPack-specific lab testing.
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

    // Hardcoded, zero-LLM home-vs-industrial composting fact per material — DRAFT WORDING, same reasoning as materialMicrowaveFact() above.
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

    // Pulls the real material out of a product name (e.g. "Bio Bagasse Box" -> "bagasse"), so a material search can be grounded in what a specific shown product is actually made from.
    public function extractMaterialFromName(string $name): ?string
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

    // Scans the real catalog for a category and returns the distinct materials its products are actually made from, instead of guessing a single default. Cached, since material composition changes rarely unlike stock/price.
    public function getCategoryMaterials(string $category): array
    {
        return Cache::remember(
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
}
