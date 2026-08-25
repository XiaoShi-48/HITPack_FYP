<?php

namespace App\Services\Chat;

class IntentClassifier
{
    public function classify(string $message, ?string $fallbackLang = null): IntentSignals
    {
        $lower = strtolower($message);

        // "orang" is Malay for "person/people" (e.g. "4000 orang") — found this session that its absence
        // here broke carton-math continuation for a natural Malay pax phrasing that has no space before
        // the unit ("4000orang"), unlike its recognized English equivalent "4000 people/pax".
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

        // Starts with a clear affirmation word AND stays short — catches "yes go ahead"/"ok then"/"sure thing" that an exact-match list misses, without misfiring on a longer reply that merely opens with "yes" before adding new substance (e.g. "yes but I also need containers").
        $trimmed = trim($lower);
        $isAffirmation = (bool) preg_match('/^(yes|yup|ok(?:ay)?|boleh|ya|sure|好的?|可以)\b/u', $trimmed)
            && mb_strlen($trimmed) <= 20;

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

    // Same idea as isCheapestQuery() — "compare all your cup options" / "which is most cost-effective"
    // is already asking about the whole category, not one specific SKU, so it's self-sufficient too.
    // Found this session that needsCupSizeClarification() had no exception for this case either (only
    // cheapest/biggest/smallest/medium), so it kept asking "what size do you need?" after a request
    // that was never about picking one size in the first place.
    public static function isCompareAllQuery(string $message): bool
    {
        return (bool) preg_match('/\b(compare|which (?:one|is)|most cost[- ]effective|best value)\b/i', $message);
    }

    // Same idea as isCheapestQuery() — "the biggest size you have" is itself a complete, specific answer
    // (their largest available size), not a missing detail. Found this session that
    // needsCupSizeClarification() had an exception for "cheapest" but not this equally self-sufficient
    // case, so it kept re-asking "what size do you need?" after the customer had already answered.
    // Includes "large" — the café-style S/M/L size tier is the same request as "biggest" for a catalog
    // that only carries 3 cup sizes (8/12/16oz): the top tier and "the largest we have" are the same item.
    public static function isBiggestQuery(string $message): bool
    {
        return (bool) preg_match('/\b(biggest|largest|large|maximum|max size|paling besar|terbesar|大杯|最大)\b/iu', $message);
    }

    // Mirror of isBiggestQuery() — "the smallest size you have" / café-style "small" is equally a
    // complete, specific answer.
    public static function isSmallestQuery(string $message): bool
    {
        return (bool) preg_match('/\b(smallest|minimum|small|min size|paling kecil|terkecil|小杯|最小)\b/iu', $message);
    }

    // Café-style "medium" — unlike biggest/smallest (sort to an extreme), this means the middle tier:
    // for a 3-size catalog (8/12/16oz) that's the one closest to the median size, not top or bottom.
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
        // Chinese checked separately via str_contains() rather than inside the \b-wrapped regex above —
        // \b relies on a word/non-word character transition, and CJK text has no such boundary between
        // "什么" and whatever follows it immediately with no space (e.g. "你们卖什么产品？"), so embedding
        // "你们卖什么" inside \b...\b silently never matched. Found this session that this caused a
        // browse-everything question to be treated as NOT a fresh request, letting a stale, unrelated
        // product card from an earlier turn leak into the reply instead of a clean category listing.
        return (bool) preg_match(
            '/\b(what (?:do you have|do you sell|products? do you (?:have|offer|sell))|show me everything|apa (?:yang )?(?:awak|kamu) (?:ada|jual))\b/i',
            $message
        ) || str_contains($message, '你们卖什么') || str_contains($message, '你们有什么');
    }

    // RuleResponder answers deterministic single-topic messages (delivery, payment, discount) by
    // returning immediately on the first match — correct for a single-topic message, but found this
    // session that a compound message ("show me cups AND do you deliver to Sabah AND how do I pay")
    // silently dropped every part after whichever topic matched first. Detecting 2+ of these distinct
    // topics matching the SAME message is a narrow, low-false-positive signal that it's genuinely
    // compound (a normal single-topic message essentially never matches two of these at once) — in
    // that case the caller should skip the early-return shortcut and let the full LLM pipeline answer
    // it instead, since the same delivery/payment facts are already instructed there as a fallback.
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