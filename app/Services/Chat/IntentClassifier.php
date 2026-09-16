<?php

namespace App\Services\Chat;

// Parses a raw message into the IntentSignals a responder cascade branches on.
class IntentClassifier
{
    // Scans the message once for every intent signal and returns them as one bundle.
    public function classify(string $message, ?string $fallbackLang = null): IntentSignals
    {
        $lower = strtolower($message);

        // "orang" is Malay for "person/people" — no space before the unit (e.g. "4000orang").
        $hasQuantity = (bool) preg_match(
            '/(\d+)\s*(pcs|pieces|pax|people|person|orang|kotak|carton|ctn)\b/i',
            $lower
        );

        $hasCalcKeywords = (bool) preg_match(
            '/\b(how many|carton|ctn|calculate|berapa|kotak)\b/i',
            $lower
        );

        $hasPurchaseDesire = (bool) preg_match(
            '/\b(need|want|buy|order)\b/i',
            $lower
        );

        $hasCartonIntent = (bool) preg_match('/\b(cartons?|ctns?|ctn|karton|箱)\b/i', $lower);

        $hasPurchaseIntent = (bool) preg_match(
            '/\b(add(?:ing)?\s+(?:it\s+|this\s+)?to\s+cart|add\s+.{1,40}?\s+(?:to|into|in)\s+(?:my\s+)?cart|add\s+it|add\s+\d+\s*(?:cartons?|ctns?|ctn|karton|箱)|put\s+.{1,40}?\s+(?:in|into)\s+(?:my\s+)?cart|buy\s+(?:it|this|now)|order\s+now|proceed(?:\s+to\s+(?:buy|checkout))?|checkout|nak\s+beli|beli(?:lah)?\s|beli\s+sekarang|nak\s+order)\b/iu',
            $lower
        ) || (bool) preg_match('/(要买|加入购物车|下单|购买|结账)/u', $message);

        // Exact-match whitelist for a bare "yes"/"ok" reply — a prior prefix regex misfired on "yes I like that one".
        $trimmed = trim($lower);
        $affirmationWhitelist = [
            'yes', 'yeah', 'yep', 'yup', 'ok', 'okay', 'sure',
            'yes go ahead', 'go ahead', 'ok then', 'okay then', 'sure thing',
            'boleh', 'ya', 'ye', 'boleh lah',
            '好的', '好', '可以',
        ];

        // Also allows an affirmation word + explicit quantity/code (e.g. "yes add 3 cartons").
        $isAffirmation = in_array($trimmed, $affirmationWhitelist, true)
            // Confirmation chips must retain the pending product and carton quantity.
            || ChatChips::matches('yes_add_to_cart', $message)
            || (bool) preg_match(
                '/^(?:yes|yup|ok(?:ay)?|boleh|ya|sure|好的?|可以)\b[\s,]*(?:add(?:ing)?\s+)?(?:\d+\s*(?:cartons?|ctns?|ctn|karton|箱)|[a-z]{2,}-[a-z0-9]+-\d+)\s*$/iu',
                $trimmed
            );

        $isAskingCheapest = self::isCheapestQuery($lower);

        $isAskingForDetails = (bool) preg_match(
            '/\b(tell me more|more about|info(?:rmation)? about|details? about|what is|detail|details|spec|specs)\b/i',
            $lower
        );

        $lang = app(LanguageService::class)->detect($message, $fallbackLang);

        return new IntentSignals(
            hasQuantity: $hasQuantity,
            hasCalcKeywords: $hasCalcKeywords,
            hasPurchaseDesire: $hasPurchaseDesire,
            hasCartonIntent: $hasCartonIntent,
            hasPurchaseIntent: $hasPurchaseIntent,
            isAffirmation: $isAffirmation,
            isAskingCheapest: $isAskingCheapest,
            isAskingForDetails: $isAskingForDetails,
            lang: $lang,
        );
    }

    // Single source of truth — was previously duplicated separately in ProductRecommender and OpenRouterService.
    public static function isCheapestQuery(string $message): bool
    {
        return (bool) preg_match('/\b(cheapest|cheap|lowest price|harga murah|paling murah)\b/i', $message);
    }

    // Asks about the whole category, not one SKU — self-sufficient like isCheapestQuery().
    public static function isCompareAllQuery(string $message): bool
    {
        return (bool) preg_match('/\b(compare|which (?:one|is)|most cost[- ]effective|best value)\b/i', $message);
    }

    // A complete answer on its own, not a missing detail. Includes "large" — same as "biggest" for an 8/12/16oz catalog.
    public static function isBiggestQuery(string $message): bool
    {
        return (bool) preg_match('/\b(biggest|largest|large|maximum|max size|paling besar|terbesar|大杯|最大)\b/iu', $message);
    }

    // Mirror of isBiggestQuery() — "the smallest size you have" / café-style "small" is equally a complete answer.
    public static function isSmallestQuery(string $message): bool
    {
        return (bool) preg_match('/\b(smallest|minimum|small|min size|paling kecil|terkecil|小杯|最小)\b/iu', $message);
    }

    // Café-style "medium" — unlike biggest/smallest, this means the middle tier (closest to median size), not an extreme.
    public static function isMediumQuery(string $message): bool
    {
        return (bool) preg_match('/\b(medium|regular size|sederhana|中杯|中等)\b/iu', $message);
    }

    // A price ceiling alone (e.g. "under rm500") is directly answerable by filtering the catalog, no clarification needed.
    public static function isPriceOnlyIntent(string $message): bool
    {
        return (bool) preg_match('/\b(?:under|below|less than|bawah|rm)\s*(?:rm)?\s*\d+\b/i', $message);
    }

    // "What do you have/sell?" is a request to browse the whole catalog, not a missing detail.
    public static function isBrowseEverythingQuery(string $message): bool
    {
        // Chinese checked via str_contains() — \b needs a word boundary CJK text never has.
        return (bool) preg_match(
            '/\b(what (?:do you have|do you sell|products? do you (?:have|offer|sell))|show me everything|apa (?:yang )?(?:awak|kamu) (?:ada|jual))\b/i',
            $message
        ) || str_contains($message, '你们卖什么') || str_contains($message, '你们有什么');
    }

    // True when 2+ topics match — RuleResponder's first-match-wins shortcut would drop the rest.
    public static function isCompoundIntent(string $message): bool
    {
        $matches = 0;

        $matches += (int) ((bool) preg_match('/\b(deliver|delivery|shipping|ship\s+to|penghantaran|hantar)\b/i', $message)
            || str_contains($message, '配送') || str_contains($message, '运送') || str_contains($message, '送货'));

        $matches += (int) ((bool) preg_match('/\b(pay|payment|bayar)\b/i', $message)
            || str_contains($message, '付款') || str_contains($message, '支付'));

        $matches += (int) ((bool) preg_match('/\b(discounts?|promo(?:\s*code)?|nego(?:tiate|tiable)?|cheaper\s+(?:price|rate)s?|wholesale\s+prices?|bulk\s+(?:price|discount|deal|rate)s?|better\s+prices?|price\s+breaks?)\b/i', $message)
            || (bool) preg_match('/\b(diskaun|potongan\s*harga|harga\s*runding|harga\s*istimewa)\b/i', $message)
            || str_contains($message, '折扣') || str_contains($message, '优惠') || str_contains($message, '打折'));

        $matches += (int) (bool) preg_match('/\b(show me|browse|looking for|do you (have|sell)|got any)\b/i', $message);

        return $matches >= 2;
    }
}
