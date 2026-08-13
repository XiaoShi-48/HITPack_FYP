<?php

namespace App\Services\Chat;

/**
 * Localized text for suggestion chips — kept in one place instead of
 * scattered English-only literals across ChatController/QuickReplyResponder,
 * so a chip always matches the language of the reply it's attached to.
 */
class ChatChips
{
    protected static array $chips = [
        'what_products'        => ['en' => 'What products do you have?', 'ms' => 'Apakah produk yang anda ada?', 'zh' => '你们有什么产品？'],
        'show_bestsellers'     => ['en' => 'Show me best sellers', 'ms' => 'Tunjukkan produk terlaris', 'zh' => '显示畅销产品'],
        'how_many_cartons_i'   => ['en' => 'How many cartons do I need?', 'ms' => 'Berapa banyak karton yang saya perlukan?', 'zh' => '我需要多少箱？'],
        'show_similar'         => ['en' => 'Show similar products', 'ms' => 'Tunjukkan produk yang serupa', 'zh' => '显示类似产品'],
        'show_alternatives'    => ['en' => 'Show alternative products', 'ms' => 'Tunjukkan produk alternatif', 'zh' => '显示替代产品'],
        'delivery_timeline'    => ['en' => 'What is the delivery timeline?', 'ms' => 'Berapa lama masa penghantaran?', 'zh' => '送货需要多长时间？'],
        'yes_add_to_cart'      => ['en' => 'Yes, add to cart', 'ms' => 'Ya, tambah ke troli', 'zh' => '好的，加入购物车'],
        'show_product_codes'   => ['en' => 'Show me product codes', 'ms' => 'Tunjukkan kod produk', 'zh' => '显示产品代码'],
        'log_in'               => ['en' => 'Log in', 'ms' => 'Log masuk', 'zh' => '登录'],
        'continue_browsing'    => ['en' => 'Continue browsing', 'ms' => 'Teruskan melayari', 'zh' => '继续浏览'],
        'view_cart'            => ['en' => 'View cart', 'ms' => 'Lihat troli', 'zh' => '查看购物车'],
        'continue_shopping'    => ['en' => 'Continue shopping', 'ms' => 'Teruskan membeli-belah', 'zh' => '继续购物'],
        'checkout'             => ['en' => 'Checkout', 'ms' => 'Checkout', 'zh' => '结账'],
        'compare_products'     => ['en' => 'Compare these products', 'ms' => 'Bandingkan produk ini', 'zh' => '比较这些产品'],
        'still_available'      => ['en' => 'Are they still available?', 'ms' => 'Adakah ia masih ada stok?', 'zh' => '还有货吗？'],
        'calc_500'             => ['en' => 'Calculate for 500 pcs', 'ms' => 'Kira untuk 500 keping', 'zh' => '计算500件的数量'],
        'calc_1000'            => ['en' => 'Calculate for 1000 pcs', 'ms' => 'Kira untuk 1000 keping', 'zh' => '计算1000件的数量'],
        'show_cups'            => ['en' => 'Show me cups', 'ms' => 'Tunjukkan cawan', 'zh' => '显示杯子'],
        'show_containers'      => ['en' => 'Show me containers', 'ms' => 'Tunjukkan bekas', 'zh' => '显示容器'],
        'show_utensils'        => ['en' => 'Show me utensils', 'ms' => 'Tunjukkan alatan', 'zh' => '显示餐具'],
        'show_carry_bags'      => ['en' => 'Show me carry bags', 'ms' => 'Tunjukkan beg bawaan', 'zh' => '显示手提袋'],
        'show_trays'           => ['en' => 'Show me trays', 'ms' => 'Tunjukkan dulang', 'zh' => '显示托盘'],
        // Replaces the old "Request wholesale bulk pricing" chip, which advertised a discount program that doesn't exist.
        'ask_delivery'         => ['en' => 'What is the delivery timeline?', 'ms' => 'Berapa lama masa penghantaran?', 'zh' => '送货需要多长时间？'],
        'show_related'         => ['en' => 'Show me related products', 'ms' => 'Tunjukkan produk berkaitan', 'zh' => '显示相关产品'],
        'what_is_pla'          => ['en' => 'What is PLA material?', 'ms' => 'Apakah bahan PLA?', 'zh' => '什么是PLA材料？'],
        'what_is_bagasse'      => ['en' => 'What is bagasse?', 'ms' => 'Apakah bagasse?', 'zh' => '什么是蔗渣？'],
        'is_compostable'       => ['en' => 'Is it compostable?', 'ms' => 'Adakah ia boleh dikomposkan?', 'zh' => '它可以堆肥吗？'],
        'why_biodegradable'    => ['en' => 'Why is biodegradable important?', 'ms' => 'Mengapa biodegradasi penting?', 'zh' => '为什么生物降解很重要？'],
        'add_to_cart'          => ['en' => 'Add to cart', 'ms' => 'Tambah ke troli', 'zh' => '加入购物车'],
        'view_details'         => ['en' => 'View Details', 'ms' => 'Lihat Butiran', 'zh' => '查看详情'],
        'custom_quantity'      => ['en' => 'Custom quantity', 'ms' => 'Kuantiti tersuai', 'zh' => '自定义数量'],
    ];

    public static function t(string $key, string $lang): string
    {
        return self::$chips[$key][$lang] ?? self::$chips[$key]['en'] ?? $key;
    }

    // All localized variants for one chip key — used to hand navigation chips (view_cart, checkout)
    // to the frontend so its click handler can recognize them regardless of conversation language,
    // instead of hardcoding the English literal only.
    public static function variants(string $key): array
    {
        return array_values(self::$chips[$key] ?? []);
    }

    // Checks whether $message is exactly one of this chip's localized variants (any language) —
    // clicking a suggestion chip sends its displayed text verbatim as the outgoing message (see
    // chat-widget.blade.php), so a Malay/Chinese chip click was never recognized by the English-only
    // literal regexes previously used in QuickReplyResponder/ChatController for this exact purpose.
    public static function matches(string $key, string $message): bool
    {
        $variants = self::$chips[$key] ?? null;

        if (!$variants) {
            return false;
        }

        $trimmed = mb_strtolower(trim($message));

        foreach ($variants as $text) {
            if ($trimmed === mb_strtolower($text)) {
                return true;
            }
        }

        return false;
    }

    // "500 pcs" / "500 keping" / "500件"
    public static function qty(int $n, string $lang): string
    {
        return match ($lang) {
            'ms' => "{$n} keping",
            'zh' => "{$n}件",
            default => "{$n} pcs",
        };
    }

    // "2 Cartons (1000 pcs)" / "2 Karton (1000 keping)" / "2箱（1000件）"
    public static function cartonLabel(int $cartons, int $pcs, string $lang): string
    {
        return match ($lang) {
            'ms' => "{$cartons} Karton (" . self::qty($pcs, $lang) . ')',
            'zh' => "{$cartons}箱（" . self::qty($pcs, $lang) . '）',
            default => "{$cartons} Carton" . ($cartons > 1 ? 's' : '') . " ({$pcs} pcs)",
        };
    }
}
