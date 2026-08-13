<?php

namespace App\Services\Chat;

use App\Services\SupabaseService;

/**
 * Handles the deterministic quick-reply chip intercepts that must bypass
 * the AI/search pipeline entirely — "Custom quantity", "Compare these
 * products", "View Details" (bare or "for {code}"). Returns null when the
 * message doesn't match any of these, so the caller falls through to the
 * normal chat flow.
 */
class QuickReplyResponder
{
    public function __construct(
        protected ComparisonResponder $comparisonResponder,
        protected SupabaseService $supabase
    ) {}

    /**
     * @return array{text: string, products: array, suggestions: array}|null
     */
    public function respond(string $message, string $lang, array $contextProducts): ?array
    {
        $trimmed = trim($message);

        // "Custom quantity" chip (from cartonSuggestions()) — not a real product query. Matched against
        // all localized chip variants, not just the English literal — clicking a chip sends its
        // displayed (possibly Malay/Chinese) text verbatim, which a literal English-only regex here
        // never recognized, silently falling through to the general chat flow instead.
        if (ChatChips::matches('custom_quantity', $trimmed)) {
            if (count($contextProducts) === 1) {
                return [
                    'text' => match ($lang) {
                        'ms' => "Baiklah — berapa keping atau berapa karton {$contextProducts[0]['name']} ({$contextProducts[0]['code']}) yang anda mahu?",
                        'zh' => "好的——您想要多少件或多少箱 {$contextProducts[0]['name']}（{$contextProducts[0]['code']}）？",
                        default => "Sure — how many pieces or how many cartons of {$contextProducts[0]['name']} ({$contextProducts[0]['code']}) would you like?",
                    },
                    'products' => $contextProducts,
                    'suggestions' => [ChatChips::qty(500, $lang), ChatChips::qty(1000, $lang), ChatChips::qty(2000, $lang)],
                ];
            }

            if (count($contextProducts) > 1) {
                return [
                    'text' => match ($lang) {
                        'ms' => 'Baiklah — produk yang mana, dan berapa keping atau karton yang anda mahu?',
                        'zh' => '好的——哪个产品，您想要多少件或多少箱？',
                        default => 'Sure — which product, and how many pieces or cartons would you like?',
                    },
                    'products' => $contextProducts,
                    'suggestions' => [ChatChips::t('show_product_codes', $lang), ChatChips::t('compare_products', $lang)],
                ];
            }

            return [
                'text' => match ($lang) {
                    'ms' => 'Baiklah — sila berikan kod produk (contoh: HIT-CUP-007) dan berapa keping atau karton yang anda perlukan.',
                    'zh' => '好的——请提供产品代码（例如 HIT-CUP-007）以及您需要的件数或箱数。',
                    default => 'Sure — please tell me the product code (e.g. HIT-CUP-007) and how many pieces or cartons you need.',
                },
                'products' => $contextProducts,
                'suggestions' => [ChatChips::t('what_products', $lang), ChatChips::t('show_cups', $lang)],
            ];
        }

        // "Compare these products" chip — intercept instead of running semantic search on the literal phrase.
        if (ChatChips::matches('compare_products', $trimmed)) {
            $comparison = $this->comparisonResponder->respond($contextProducts, $lang);

            return [
                'text' => $comparison['text'],
                'products' => $contextProducts,
                // 2+ products — use each card's own Add to Cart button instead of an ambiguous chip.
                'suggestions' => count($contextProducts) >= 2
                    ? [ChatChips::t('still_available', $lang)]
                    : [ChatChips::t('what_products', $lang)],
            ];
        }

        // "View Details" — bare from the multi-product chip (any language — the per-card "View" link
        // and this chip are different things); "View Details for {code}" from a per-card button, always
        // sent in English regardless of conversation language (see chat-widget.blade.php), targeting
        // that exact product.
        $isBareViewDetails = ChatChips::matches('view_details', $trimmed);
        $hasCodeSuffix = (bool) preg_match('/^view\s+details?\s+for\s+([A-Z0-9-]+)$/i', $trimmed, $detailMatch);

        if ($isBareViewDetails || $hasCodeSuffix) {
            $targetCode = $detailMatch[1] ?? null;

            if ($targetCode) {
                $exact = $this->supabase->getProductByCode(strtoupper($targetCode));

                if ($exact) {
                    return [
                        'text' => $this->productDetailText($exact, $lang),
                        'products' => [$exact],
                        'suggestions' => $this->cartonSuggestions([$exact], $lang),
                    ];
                }
            }

            if (empty($contextProducts)) {
                return [
                    'text' => match ($lang) {
                        'ms' => 'Produk yang mana anda ingin lihat butiran?',
                        'zh' => '您想查看哪个产品的详情？',
                        default => 'Which product would you like to see details for?',
                    },
                    'products' => [],
                    'suggestions' => [ChatChips::t('what_products', $lang)],
                ];
            }

            if (count($contextProducts) === 1) {
                return [
                    'text' => $this->productDetailText($contextProducts[0], $lang),
                    'products' => $contextProducts,
                    'suggestions' => $this->cartonSuggestions($contextProducts, $lang),
                ];
            }

            $blocks = array_map(fn ($p) => $this->productDetailText($p, $lang), $contextProducts);
            $text = implode("\n\n", $blocks) . "\n\n" . match ($lang) {
                'ms' => 'Yang mana anda ingin pilih?',
                'zh' => '您想选择哪一个？',
                default => 'Which one would you like to choose?',
            };

            return [
                'text' => $text,
                'products' => $contextProducts,
                'suggestions' => [ChatChips::t('compare_products', $lang)],
            ];
        }

        return null;
    }

    // Formats one product card's data into a detail block for the "View Details" chip — no extra DB/API lookup needed.
    protected function productDetailText(array $p, string $lang): string
    {
        $name = $p['name'] ?? 'Product';
        $code = $p['code'] ?? '-';
        $price = isset($p['price']) ? 'RM ' . number_format((float) $p['price'], 2) : '-';
        $pcs = isset($p['pcs_per_ctn']) ? (int) $p['pcs_per_ctn'] : null;
        $category = $p['category'] ?? '-';
        $url = !empty($p['slug']) ? url('/product/' . $p['slug']) : null;

        $priceLine = $pcs
            ? $price . match ($lang) {
                'ms' => " ({$pcs} unit setiap karton)",
                'zh' => "（每箱 {$pcs} 件）",
                default => " ({$pcs} pcs per carton)",
            }
            : $price;

        $lines = match ($lang) {
            'ms' => [
                "**{$name}** ({$code})",
                "Kategori: {$category}",
                "Harga: {$priceLine}",
            ],
            'zh' => [
                "**{$name}**（{$code}）",
                "类别：{$category}",
                "价格：{$priceLine}",
            ],
            default => [
                "**{$name}** ({$code})",
                "Category: {$category}",
                "Price: {$priceLine}",
            ],
        };

        $text = implode("\n", $lines);

        if ($url) {
            $text .= "\n" . match ($lang) {
                'ms' => "Lihat penuh: {$url}",
                'zh' => "查看详情：{$url}",
                default => "Full details: {$url}",
            };
        }

        return $text;
    }

    public function cartonSuggestions(array $products, string $lang): array
    {
        if (count($products) !== 1) {
            // 0 or 2+ products — nothing unambiguous to resolve "Add to cart" against; per-card buttons cover the multi case.
            return [
                ChatChips::t('view_details', $lang),
                ChatChips::t('still_available', $lang),
            ];
        }

        $product = $products[0];
        $pcs = (int) ($product['pcs_per_ctn'] ?? 0);

        if ($pcs <= 0) {
            return [
                ChatChips::t('view_details', $lang),
                ChatChips::t('add_to_cart', $lang),
                ChatChips::t('still_available', $lang),
            ];
        }

        return [
            ChatChips::cartonLabel(1, $pcs, $lang),
            ChatChips::cartonLabel(2, $pcs * 2, $lang),
            ChatChips::cartonLabel(3, $pcs * 3, $lang),
            ChatChips::t('custom_quantity', $lang),
        ];
    }
}
