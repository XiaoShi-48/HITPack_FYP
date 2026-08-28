<?php

namespace App\Services\Chat;

// Maps a business description (e.g. "I own a café") to product categories with a follow-up question.
class ScenarioResponder
{
    protected array $scenarios = [
        'cafe' => [
            'match' => '/\b(caf[eé]|coffee\s*shop|kedai\s*kopi)\b/iu',
            'categories' => ['Cups', 'Trays'],
            'label' => ['en' => 'café', 'ms' => 'kafe', 'zh' => '咖啡馆'],
        ],
        'drinks_stall' => [
            // Widened to also match the plural "drink stalls".
            'match' => '/\b(bubble\s*tea|milk\s*tea|juice\s*stalls?|drink\s*stalls?|gerai\s*minuman)\b/iu',
            'categories' => ['Cups'],
            'label' => ['en' => 'drinks stall', 'ms' => 'gerai minuman', 'zh' => '饮品摊'],
        ],
        'nasi_lemak' => [
            'match' => '/\bnasi\s*lemak\b/iu',
            'categories' => ['Containers', 'Carry Bags'],
            'label' => ['en' => 'nasi lemak stall', 'ms' => 'gerai nasi lemak', 'zh' => '椰浆饭摊'],
        ],
        'bakery' => [
            'match' => '/\b(bakery|kedai\s*roti|pastri|pastry)\b/iu',
            'categories' => ['Trays', 'Carry Bags'],
            'label' => ['en' => 'bakery', 'ms' => 'kedai roti', 'zh' => '面包店'],
        ],
        'restaurant_catering' => [
            'match' => '/\b(restaurant|restoran|catering|katering|food\s*stall|gerai\s*makanan)\b/iu',
            'categories' => ['Containers', 'Cups', 'Utensils'],
            'label' => ['en' => 'restaurant/catering business', 'ms' => 'perniagaan restoran/katering', 'zh' => '餐厅/餐饮业务'],
        ],
    ];

    // Only fires for "I own/run/sell a..." — a food item mentioned in passing stays with normal search.
    protected string $ownershipPattern = '/\b(i\s+(?:own|run|have|operate|sell|manage)|saya\s+(?:ada|jual|memiliki|uruskan)|我(?:开|卖|经营))\b/iu';

    public function __construct(protected ProductRecommender $products) {}

    // Matches an ownership statement against the scenario table and builds the guided reply, or null if no match.
    public function respond(string $msg, string $lang): ?array
    {
        if (!preg_match($this->ownershipPattern, $msg)) {
            return null;
        }

        foreach ($this->scenarios as $scenario) {
            if (preg_match($scenario['match'], $msg)) {
                // Trust categories the customer already named directly (e.g. "cups and
                // containers") over the generic scenario default.
                $namedCategories = $this->products->detectAllCategoryHints($msg);
                if (!empty($namedCategories)) {
                    $scenario = array_merge($scenario, ['categories' => $namedCategories]);
                }

                return $this->buildResponse($scenario, $lang);
            }
        }

        return null;
    }

    // Formats the recommended categories and follow-up questions for one matched scenario.
    protected function buildResponse(array $scenario, string $lang): array
    {
        $label = $scenario['label'][$lang] ?? $scenario['label']['en'];
        $categories = implode(', ', $scenario['categories']);

        $text = match ($lang) {
            'ms' => "Bagus! Untuk {$label}, kami biasanya cadangkan: {$categories}.\n\n"
                . "Untuk cadangkan produk yang tepat, boleh kongsi:\n"
                . "- Jenis makanan/minuman utama (contoh: berkuah, kering, panas, sejuk)\n"
                . "- Anggaran bilangan pax atau unit sebulan",

            'zh' => "很好！对于{$label}，我们通常建议：{$categories}。\n\n"
                . "为了推荐合适的产品，请告诉我：\n"
                . "- 主要食物/饮料类型（例如：有汤汁、干、热、冷）\n"
                . "- 每月大约所需数量",

            default => "Great! For a {$label}, we'd typically recommend: {$categories}.\n\n"
                . "To narrow down the right products, could you share:\n"
                . "- The main type of food/drink (e.g. wet/saucy, dry, hot, cold)\n"
                . "- Roughly how many pax or units per month",
        };

        // Not returned as products/cards — just steers the next turn's category detection via the reply text itself.
        return [
            'text' => $text,
            'category_hints' => $scenario['categories'],
        ];
    }
}