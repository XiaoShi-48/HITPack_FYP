<?php

namespace App\Services\Chat;

class AvailabilityResponder
{
    public function __construct(protected \App\Services\SupabaseService $supabase) {}

    // Bare product-code lookup (e.g. customer just types "HIT-CUP-001" with no "cartons"/"available"/
    // purchase wording at all) — always fetches fresh from the DB rather than trusting a context
    // product's possibly-stale stock_quantity. Exists because a bare code previously matched none of
    // the other deterministic responders (they all require an explicit quantity, purchase-intent
    // word, or "available" keyword) and fell through to the free-text LLM path, which has no stock
    // data and cheerfully asked "how many cartons would you like?" for a product already confirmed
    // out-of-stock earlier in the same conversation.
    public function respondForCode(string $code, string $lang): ?array
    {
        $product = $this->supabase->getProductByCode(strtoupper($code));

        if (!$product) {
            return null;
        }

        return $this->availabilityForOne($product, $lang) + ['product' => $product];
    }

    public function respond(string $message, array $contextProducts, string $lang): ?array
    {
        // Bare "stock" alone used to match the verb too ("want to STOCK disposable stuff"), wrongly triggering an availability check — require it to appear in an actual stock/availability phrase.
        if (!preg_match('/\b(still available|available|in stock|have stock|out of stock|any stock|got stock|masih ada|ada stok)\b/i', $message)) {
            return null;
        }

        // An explicit code in the message always answers for that one product — checked against
        // context first (to reuse already-loaded data), then the database directly, so this works
        // even at the very start of a conversation with no context products yet.
        if (preg_match('/\b([A-Z]{2,}-[A-Z0-9]+-\d+)\b/i', $message, $codeMatch)) {
            $code = strtoupper($codeMatch[1]);
            $targeted = collect($contextProducts)->first(fn ($p) => strtoupper($p['code'] ?? '') === $code);

            if ($targeted) {
                return $this->availabilityForOne($targeted, $lang) + ['product' => $targeted];
            }

            $fromDb = $this->supabase->getProductByCode($code);

            if ($fromDb) {
                return $this->availabilityForOne($fromDb, $lang) + ['product' => $fromDb];
            }
        }

        if (empty($contextProducts)) {
            return [
                'text' => match ($lang) {
                    'ms' => 'Produk yang mana anda maksudkan?',
                    'zh' => '您指的是哪个产品？',
                    default => 'Which product are you referring to?',
                },
            ];
        }

        if (count($contextProducts) === 1) {
            return $this->availabilityForOne($contextProducts[0], $lang);
        }

        $availableLines  = [];
        $outOfStockLines = [];

        foreach ($contextProducts as $p) {
            $line = "• {$p['name']} ({$p['code']})";
            if ($this->hasStock($p)) {
                $availableLines[] = $line;
            } else {
                $outOfStockLines[] = $line;
            }
        }

        $text = '';

        if (!empty($availableLines)) {
            $text .= match ($lang) {
                'ms' => "Produk berikut kini tersedia:\n\n",
                'zh' => "以下产品目前有货：\n\n",
                default => "The products below are currently available:\n\n",
            } . implode("\n", $availableLines);
        }

        if (!empty($outOfStockLines)) {
            $text .= ($text ? "\n\n" : '') . match ($lang) {
                'ms' => "Kini kehabisan stok:\n\n",
                'zh' => "目前缺货：\n\n",
                default => "Currently out of stock:\n\n",
            } . implode("\n", $outOfStockLines);
        }

        $text .= "\n\n" . match ($lang) {
            'ms' => 'Produk yang mana anda maksudkan?',
            'zh' => '您指的是哪个产品？',
            default => 'Which product are you referring to?',
        };

        return ['text' => $text];
    }

    protected function availabilityForOne(array $p, string $lang): array
    {
        if (!$this->hasStock($p)) {
            return [
                'text' => match ($lang) {
                    'ms' => "Maaf, {$p['name']} ({$p['code']}) kini kehabisan stok.\n\nAdakah anda mahu saya cadangkan produk alternatif?",
                    'zh' => "抱歉，{$p['name']}（{$p['code']}）目前缺货。\n\n需要我推荐其他产品吗？",
                    default => "Sorry, {$p['name']} ({$p['code']}) is currently out of stock.\n\nWould you like me to suggest an alternative product?",
                },
            ];
        }

        return [
            'text' => match ($lang) {
                'ms' => "Ya, {$p['name']} ({$p['code']}) kini tersedia.\n\nBerapa banyak karton yang anda mahu pesan?",
                'zh' => "是的，{$p['name']}（{$p['code']}）目前有货。\n\n您想订购多少箱？",
                default => "Yes, {$p['name']} ({$p['code']}) is currently available.\n\nHow many cartons would you like to order?",
            },
        ];
    }

    protected function hasStock(array $p): bool
    {
        if (!array_key_exists('stock_quantity', $p)) {
            return false;
        }

        return (int) $p['stock_quantity'] > 0;
    }
}
