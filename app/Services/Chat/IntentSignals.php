<?php

namespace App\Services\Chat;

// Immutable bundle of parsed signals from a single user message.
final class IntentSignals
{
    public function __construct(
        public readonly bool $hasQuantity,
        public readonly bool $hasCalcKeywords,
        public readonly bool $hasPurchaseDesire,
        public readonly bool $hasCartonIntent,
        public readonly bool $hasPurchaseIntent,
        public readonly bool $isAffirmation,
        public readonly bool $isAskingCheapest,
        public readonly bool $isAskingForDetails,
        public readonly string $lang,
    ) {}
}