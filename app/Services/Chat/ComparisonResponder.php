<?php

namespace App\Services\Chat;

// Compares products already shown in the previous turn — no AI call needed, everything is already in the product cards.
class ComparisonResponder
{
    // Builds the side-by-side comparison text for the given products.
    public function respond(array $contextProducts, string $lang): array
    {
        if (count($contextProducts) < 2) {
            return [
                'text' => match ($lang) {
                    'ms' => 'Saya perlukan sekurang-kurangnya dua produk untuk dibandingkan. Sila cari beberapa produk dahulu.',
                    'zh' => '至少需要两个产品才能进行比较，请先搜索一些产品。',
                    default => "I need at least two products on screen to compare. Try searching for some products first.",
                },
            ];
        }

        $header = match ($lang) {
            'ms' => 'Berikut perbandingan produk:',
            'zh' => '以下是产品比较：',
            default => "Here's a comparison of these products:",
        };

        $lines = array_map(fn ($p) => $this->line($p, $lang), $contextProducts);

        $footer = match ($lang) {
            'ms' => 'Yang mana anda ingin pilih?',
            'zh' => '您想选择哪一个？',
            default => 'Which one would you like to choose?',
        };

        return [
            'text' => $header . "\n\n" . implode("\n", $lines) . "\n\n" . $footer,
        ];
    }

    // Formats one product as a single comparison bullet line.
    protected function line(array $p, string $lang): string
    {
        $name = $p['name'] ?? 'Unknown';
        $code = $p['code'] ?? '-';
        $price = isset($p['price']) ? 'RM ' . number_format((float) $p['price'], 2) : '-';
        $pcs = isset($p['pcs_per_ctn']) ? (int) $p['pcs_per_ctn'] : null;
        $category = $p['category'] ?? '-';
        $inStock = array_key_exists('stock_quantity', $p) ? (int) $p['stock_quantity'] > 0 : null;

        $stockLabel = match (true) {
            $inStock === true => match ($lang) {
                'ms' => 'Ada stok',
                'zh' => '有库存',
                default => 'In stock',
            },
            $inStock === false => match ($lang) {
                'ms' => 'Kehabisan stok',
                'zh' => '缺货',
                default => 'Out of stock',
            },
            default => null,
        };

        $pcsLabel = $pcs !== null ? match ($lang) {
            'ms' => "{$pcs} unit/karton",
            'zh' => "每箱 {$pcs} 件",
            default => "{$pcs} pcs/carton",
        } : null;

        $parts = array_filter([$price, $pcsLabel, $category, $stockLabel]);

        return "• {$name} ({$code}) — " . implode(' — ', $parts);
    }
}