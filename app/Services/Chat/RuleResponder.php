<?php

namespace App\Services\Chat;

class RuleResponder
{
    // True only when the message contains nothing except greeting/thanks words.
    private function isOnlyPleasantry(string $msg): bool
    {
        $filler = '/\b(hi|hello|hai|salam|assalamualaikum|thanks|thank|you|very|much|so|there|all|everyone|terima|kasih|banyak|tq|ok|okay|good|morning|afternoon|evening|pagi|petang)\b|谢谢|你好/iu';
        $rest = preg_replace($filler, ' ', $msg);
        $rest = preg_replace('/[^\p{L}\p{N}]+/u', '', $rest);

        return $rest === '';
    }

    // Checks fixed FAQ rules and returns a localized reply, or null if none match.
    public function respond(string $msg, string $lang): ?string
    {
        if ($this->isOnlyPleasantry($msg) && preg_match('/\b(hi|hello|hai|salam|assalamualaikum)\b/i', $msg)) {
            return match ($lang) {
                'ms' => 'Waalaikumsalam. Saya boleh bantu pembungkusan biodegradasi.',
                'zh' => '你好。我可以协助环保包装。',
                default => 'Hello. I can help with biodegradable packaging.'
            };
        }

       if ($this->isOnlyPleasantry($msg) && preg_match('/(thank|terima kasih|tq|谢谢)/i', $msg)) {
            return match ($lang) {
                'ms' => 'Sama-sama. Beritahu saya jika perlukan bantuan.',
                'zh' => '不客气。如需协助请告诉我。',
                default => 'You’re welcome. Let me know if you need help.'
            };
        }

        // A product code means this is a lookup, not a FAQ — fall through instead.
        $hasProductCode = (bool) preg_match('/\b([A-Z]{2,}-[A-Z0-9]+-\d+)\b/i', $msg);

        // Deterministic — shipping coverage must never be misstated. CJK checked separately since \b doesn't bound it.
        $isDeliveryQuestion = (bool) preg_match('/\b(deliver|delivery|shipping|ship\s+to|penghantaran|hantar)\b/i', $msg)
            || str_contains($msg, '配送') || str_contains($msg, '运送') || str_contains($msg, '送货');

        if (!$hasProductCode && $isDeliveryQuestion) {
            // States both regions unconditionally, so no unlisted city gets missed.
            return match ($lang) {
                'ms' => 'Kami mengenakan bayaran tetap RM10 setiap pesanan dalam Semenanjung Malaysia, dan RM20 setiap pesanan untuk Malaysia Timur (Sabah, Sarawak, Labuan).',
                'zh' => '我们对马来西亚半岛的每笔订单收取固定费用 RM10，东马（沙巴、砂拉越、纳闽）的每笔订单收取 RM20。',
                default => 'We charge a flat fee of RM10 per order within Peninsular Malaysia, and RM20 per order for East Malaysia (Sabah, Sarawak, Labuan).',
            };
        }

        // Deterministic — inventing a payment method here is a real trust risk.
        $isPaymentQuestion = (bool) preg_match('/\b(pay|payment|bayar)\b/i', $msg)
            || str_contains($msg, '付款') || str_contains($msg, '支付');

        if (!$hasProductCode && $isPaymentQuestion) {
            return match ($lang) {
                'ms' => 'Pesanan anda akan disahkan terus melalui checkout sebaik sahaja butiran penghantaran diisi, dan ia akan muncul dalam sejarah pesanan anda.',
                'zh' => '填写好您的送货信息后，订单会在结账时直接确认，并会出现在您的订单历史记录中。',
                default => 'Your order gets confirmed directly through checkout once your delivery details are filled in, and it will appear in your order history.',
            };
        }

        // Deterministic — a discount question was previously misrouted before reaching this rule.
        $isDiscountQuestion = (bool) preg_match('/\b(discounts?|promo(?:\s*code)?|nego(?:tiate|tiable)?|cheaper\s+(?:price|rate)s?|wholesale\s+prices?|bulk\s+(?:price|discount|deal|rate)s?|better\s+prices?|price\s+breaks?)\b/i', $msg)
            || (bool) preg_match('/\b(diskaun|potongan\s*harga|harga\s*runding|harga\s*istimewa)\b/i', $msg)
            || str_contains($msg, '折扣') || str_contains($msg, '优惠') || str_contains($msg, '打折');

        if (!$hasProductCode && $isDiscountQuestion) {
            return match ($lang) {
                'ms' => 'Harga kami tetap seperti dalam katalog — tiada diskaun pukal, kod promosi, atau harga yang boleh dirunding, tidak kira kuantiti pesanan.',
                'zh' => '我们的价格按照目录固定——没有批量折扣、促销代码或可议价的价格，无论订购数量多少。',
                default => "Our prices are fixed as listed in the catalog — there's no bulk discount, promo code, or negotiable pricing, regardless of order quantity.",
            };
        }

        // Deterministic — an absent item (straws, napkins) was previously substituted with an unrelated product.
        $isUncarriedItemQuestion = (bool) preg_match('/\b(straws?|penyedut\s*minuman|napkins?|tissues?|serviettes?|tisu)\b/iu', $msg)
            || str_contains($msg, '吸管') || str_contains($msg, '纸巾') || str_contains($msg, '餐巾纸');

        if (!$hasProductCode && $isUncarriedItemQuestion) {
            return match ($lang) {
                'ms' => 'Maaf, kami tidak menjual item ini. Kami menawarkan cawan, bekas, beg, dulang, dan peralatan makan yang mesra alam.',
                'zh' => '抱歉，我们目前不销售此产品。我们提供环保杯子、容器、袋子、托盘和餐具。',
                default => "Sorry, we don't carry that item. We offer eco-friendly cups, containers, carry bags, trays, and utensils.",
            };
        }

        return null;
    }
}