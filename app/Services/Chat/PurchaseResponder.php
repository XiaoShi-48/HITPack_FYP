<?php

namespace App\Services\Chat;

use App\Services\CartService;
use App\Services\SupabaseService;

class PurchaseResponder
{
    public function __construct(
        protected SupabaseService $supabase,
        protected CartService $cart,
        protected ProductRecommender $products
    ) {}

    // Parses a free-text purchase request, gates on login, and resolves it against the cart.
    public function respond(string $msg, string $lang, ?int $userId, array $contextProducts = []): ?array
    {
        // Same normalization as CartonQueryResponder — a stray double hyphen breaks extractAllItems()'s code regex.
        $msg = preg_replace('/-{2,}/', '-', $msg);
        $msg = preg_replace('/\s{2,}/', ' ', $msg);

        // "Strong" = explicit confirm/checkout. "Weak" = nak beli/要买, often just a browse opener.
        $hasStrongPurchaseIntent = (bool) preg_match(
            '/\b(add(?:ing)?\s+(?:it\s+|this\s+)?to\s+cart|add\s+.{1,60}?\s+(?:to|into|in)\s+(?:my\s+)?cart|add\s+it|add\s+\d+\s*(?:cartons?|ctns?|ctn|karton|箱)|put\s+.{1,60}?\s+(?:in|into)\s+(?:my\s+)?cart|buy\s+(?:it|this|now)|order\s+now|proceed(?:\s+to\s+(?:buy|checkout))?|checkout|beli\s+sekarang|nak\s+order|yes,?\s*add\s*to\s*cart|yes\s*add|tambah\s*ke\s*troli)\b/iu',
            $msg
        ) || (bool) preg_match('/(加入购物车|下单|结账|是的|加入)/u', $msg);

        $hasWeakPurchaseIntent = (bool) preg_match('/\b(nak\s+beli|beli(?:lah)?\s)\b/iu', $msg)
            || (bool) preg_match('/(要买|购买)/u', $msg);

        $hasPurchaseIntent = $hasStrongPurchaseIntent || $hasWeakPurchaseIntent;

        if (!$hasPurchaseIntent) {
            return null;
        }

        $extractedItems = $this->extractAllItems($msg);

        // "nak beli" also fires on plain browsing — defer to search instead of the login wall.
        if (empty($extractedItems) && empty($contextProducts)) {
            return null;
        }

        // Same idea for a stale context product — a bare category mention isn't a confirmation.
        if (empty($extractedItems) && !$hasStrongPurchaseIntent) {
            return null;
        }

        // Auth Gatekeeper
        if ($userId === null) {
            return [
                'text' => match ($lang) {
                    'ms' => 'Sila log masuk dahulu supaya saya boleh tambah item ke troli anda.',
                    'zh' => '请先登录，我才能将商品加入您的购物车。',
                    default => "You'll need to log in first so I can add items to your cart.",
                },
                // Populated only when the message named an explicit code — a bare "add to cart" has nothing to resume.
                'cart_action' => [
                    'type' => 'login_required',
                    'pending_items' => !empty($extractedItems) ? $extractedItems : null,
                ],
                'target_code' => null,
            ];
        }
        
        // No explicit product code present (e.g. "Add both", "Add all", "Yes, add to cart") — resolve against context instead.
        if (empty($extractedItems)) {
            $defaultCartons = $this->extractCartons($msg);

            // Case A: Customer explicitly wants ALL / BOTH displayed products
            if (count($contextProducts) > 1 && $this->isMultipleTargetIntent($msg)) {
                foreach ($contextProducts as $p) {
                    if (!empty($p['code'])) {
                        $extractedItems[] = [
                            'code' => strtoupper($p['code']),
                            'cartons' => $defaultCartons,
                        ];
                    }
                }
            }
            // Case B: Exactly 1 card on screen -> add that item, unless a different category is named — that's a new request, not a confirmation.
            elseif (count($contextProducts) === 1 && !empty($contextProducts[0]['code'])) {
                if ($this->contextCategoryMismatch($msg, $contextProducts[0])) {
                    return null;
                }

                $extractedItems[] = [
                    'code' => strtoupper($contextProducts[0]['code']),
                    'cartons' => $defaultCartons,
                ];
            }
            // Case C: Confirmation "Yes / Add to cart" after a primary product was targeted
            elseif (count($contextProducts) > 1 && $this->isAffirmative($msg)) {
                if ($this->contextCategoryMismatch($msg, $contextProducts[0])) {
                    return null;
                }

                $extractedItems[] = [
                    'code' => strtoupper($contextProducts[0]['code']),
                    'cartons' => $defaultCartons,
                ];
            }
            // Case D: Multiple cards, ambiguous prompt -> Ask for clarification
            elseif (count($contextProducts) > 1) {
                return [
                    'text' => match ($lang) {
                        'ms' => 'Produk yang mana satu anda ingin tambah ke troli? Sila nyatakan kod produk (contoh: HIT-CTR-008) atau sebut "tambah semua".',
                        'zh' => '您想将哪个产品加入购物车？请提供产品代码（例如 HIT-CTR-008）或输入“全部加入”。',
                        default => 'Which product would you like to add to your cart? Please share the product code (e.g., HIT-CTR-008) or say "add all".',
                    },
                    'cart_action' => null,
                    'target_code' => null,
                ];
            } 
            else {
                return [
                    'text' => match ($lang) {
                        'ms' => 'Boleh! Sila berikan kod produk (contoh: HIT-CTR-008) dan bilangan karton yang anda perlukan.',
                        'zh' => '好的！请提供产品代码（如 HIT-CTR-008）和所需箱数。',
                        default => "Sure — just give me the product code (e.g., HIT-CTR-008) and how many cartons you'd like.",
                    },
                    'cart_action' => null,
                    'target_code' => null,
                ];
            }
        }

        return $this->resolveMultiple($userId, $extractedItems, $lang);
    }

    // Parses multi-item queries like "Add 2 cartons of HIT-CTR-008 and 1 carton of HIT-CTR-003" or "HIT-CTR-008 x2, HIT-CTR-003 x1".
    protected function extractAllItems(string $msg): array
    {
        $items = [];

        $cleanMsg = preg_replace('/\b(and|with|\+)\b/i', ',', $msg);

        // Split by comma so each product can be parsed independently
        $segments = preg_split(
            '/\s*(?:,|;|\/|\band\b|\&)\s*/i',
            $cleanMsg
        );

        foreach ($segments as $segment) {

            $code = null;
            $qty = 1;

            // Product code
            if (preg_match('/\b([A-Z]{2,}-[A-Z0-9]+-\d+)\b/i', $segment, $m)) {
                $code = strtoupper($m[1]);
            }

            if (!$code) {
                // A quantity-only fragment from a comma split — apply it to the last item instead of dropping it.
                if (!empty($items) && preg_match('/(\d+)\s*(?:cartons?|ctns?|ctn|karton|kotak|箱)/i', $segment, $m)) {
                    $lastIndex = array_key_last($items);
                    if ($items[$lastIndex]['cartons'] === 1) {
                        $items[$lastIndex]['cartons'] = max(1, (int) $m[1]);
                    }
                }
                continue;
            }

            // Pattern 1: "2 cartons HIT-CTR-008"
            if (preg_match('/(\d+)\s*(?:cartons?|ctns?|ctn|karton|kotak|箱)/i', $segment, $m)) {
                $qty = (int)$m[1];
            }

            // Pattern 2: "HIT-CTR-008 x2"
            elseif (preg_match('/\bx\s*(\d+)/i', $segment, $m)) {
                $qty = (int)$m[1];
            }

            // Pattern 3: "2x HIT-CTR-008"
            elseif (preg_match('/(\d+)\s*x/i', $segment, $m)) {
                $qty = (int)$m[1];
            }

            // Pattern 4: "HIT-CTR-008 2 cartons"
            elseif (preg_match('/' . preg_quote($code, '/') . '\s+(\d+)\s*(?:cartons?|ctns?|ctn|karton|kotak|箱)/i', $segment, $m)) {
                $qty = (int)$m[1];
            }

            // Pattern 5: "HIT-CTR-008 qty 2"
            elseif (preg_match('/qty\s*:?\s*(\d+)/i', $segment, $m)) {
                $qty = (int)$m[1];
            }

            $items[] = [
                'code' => $code,
                'cartons' => max(1, $qty),
            ];
        }

        // A shared quantity ("10 cartons for each") applies to every extracted item, not just one segment.
        if (preg_match(
            '/(\d+)\s*(?:cartons?|ctns?|ctn|karton|kotak|箱)\s*(?:for\s+)?(?:each|every|both|all|setiap|masing[- ]?masing|每个|每件|每样)\b/iu',
            $msg,
            $sharedMatch
        )) {
            $sharedQty = max(1, (int) $sharedMatch[1]);
            foreach ($items as &$item) {
                $item['cartons'] = $sharedQty;
            }
            unset($item);
        }

        return $items;
    }

    // Detects if the customer wants ALL/BOTH displayed cards added in one command (e.g. "add both", "tambah semua", "全部加入").
    protected function isMultipleTargetIntent(string $msg): bool
    {
        return (bool) preg_match(
            '/\b(both|all|semua|dua-dua|setiap|each|every|tiap|全部|两者|一起)\b/iu',
            $msg
        );
    }

    // True when the message names a category that conflicts with the context product — a new request, not a confirmation.
    protected function contextCategoryMismatch(string $msg, array $contextProduct): bool
    {
        $categoryHint = $this->products->detectCategoryHint($msg);
        $contextCategory = $contextProduct['category'] ?? null;

        return $categoryHint && $contextCategory && strtolower($categoryHint) !== strtolower($contextCategory);
    }

    // True for a short, anchored affirmation only — an unanchored match misfired on "nak"/"add" mid-sentence.
    protected function isAffirmative(string $msg): bool
    {
        $trimmed = trim($msg);

        return (bool) preg_match('/^(yes|yeah|sure|ok|okay|add(\s*to\s*cart)?|ya|boleh|好|是的|加|加入)\b/iu', $trimmed)
            && mb_strlen($trimmed) <= 20;
    }

    // Extracts an explicit carton count from the message, defaulting to 1.
    protected function extractCartons(string $msg): int
    {
        if (preg_match('/(\d+)\s*(carton|ctns?|ctn|karton|kotak|箱)/i', $msg, $m)) {
            return max(1, (int) $m[1]);
        }

        return 1;
    }

    // Adds every extracted item to the cart and builds the combined success/failure reply.
    protected function resolveMultiple(int $userId, array $items, string $lang): array
    {
        $added = [];
        $failed = [];
        $cartActionItems = [];
        $targetCodes = [];
        $addedProducts = [];

        foreach ($items as $item) {
            $code = $item['code'];
            $cartons = $item['cartons'];
            $targetCodes[] = $code;

            $result = $this->cart->addByCode($userId, $code, $cartons);

            if ($result['status'] === 'success') {
                $name = $result['product']->name ?? $code;
                $added[] = "{$cartons} carton(s) of {$name} ({$code})";
                $cartActionItems[] = [
                    'product_code' => $code,
                    'cartons' => $cartons,
                ];
                // Looked up fresh as a plain array — the caller renders this straight into a product card.
                if ($addedProduct = $this->supabase->getProductByCode($code)) {
                    $addedProducts[] = $addedProduct;
                }
            } else {
                $failed[] = [
                    'code' => $code,
                    'cartons' => $cartons,
                    'reason' => $result['status'],
                    'available' => $result['available_stock'] ?? 0,
                    'available_pcs' => $result['available_pcs'] ?? 0,
                    'category' => $result['product']->category ?? null,
                ];
            }
        }

        $responseText = '';

        // 1. Format successful additions
        if (!empty($added)) {
            $addedList = implode(', ', $added);
            $responseText .= match ($lang) {
                'ms' => "Sedia! {$addedList} telah ditambah ke troli anda.",
                'zh' => "好的！{$addedList} 已加入您的购物车。",
                default => "Done — {$addedList} has been added to your cart.",
            };
        }

        // 2. Format failed additions (Out of stock or invalid code)
        if (!empty($failed)) {
            $failNotes = [];
            foreach ($failed as $f) {
                if ($f['reason'] === 'out_of_stock') {
                    $failNotes[] = match ($lang) {
                        'ms' => "Stok tidak mencukupi untuk {$f['cartons']} karton {$f['code']}.",
                        'zh' => "{$f['code']} 库存不足，无法满足 {$f['cartons']} 箱的订单。",
                        default => "There isn't enough stock for {$f['cartons']} carton(s) of {$f['code']}.",
                    };
                } else {
                    $failNotes[] = match ($lang) {
                        'ms' => "Kod produk {$f['code']} tidak ditemui.",
                        'zh' => "未找到产品代码 {$f['code']}。",
                        default => "Could not find product code {$f['code']}.",
                    };
                }
            }

            $failMessage = implode(' ', $failNotes);
            $responseText .= ($responseText !== '' ? ' ' : '') . $failMessage;
        }

        // 3. Append checkout prompt if at least one item was added
        if (!empty($added)) {
            $responseText .= match ($lang) {
                'ms' => " Teruskan ke checkout apabila anda bersedia.",
                'zh' => " 准备好后可前往结账。",
                default => " Head to checkout whenever you're ready.",
            };
        }

        $cartAction = null;
        $failedProduct = null;

        if (!empty($cartActionItems)) {
            $cartAction = [
                'type' => 'added_to_cart',
                'items' => $cartActionItems,
            ];
        } elseif (count($failed) === 1 && $failed[0]['reason'] === 'out_of_stock') {
            // Single out-of-stock failure — same shape CartonQueryResponder uses, so ChatController's "yes"/"alternatives" flows can act on it.
            $failedProduct = $this->supabase->getProductByCode($failed[0]['code']);

            $cartAction = [
                'type' => 'add_to_cart',
                'product_code' => $failed[0]['code'],
                'cartons' => $failed[0]['cartons'],
                'out_of_stock' => true,
                'category' => $failedProduct['category'] ?? $failed[0]['category'] ?? null,
            ];
        }

        return [
            'text' => trim($responseText),
            'cart_action' => $cartAction,
            'product' => $failedProduct,
            // Products touched this turn — show these, not whatever was left from an earlier turn.
            'products' => !empty($addedProducts) ? $addedProducts : ($failedProduct ? [$failedProduct] : []),
            'target_code' => $targetCodes[0] ?? null,
            'any_out_of_stock' => (bool) array_filter($failed, fn ($f) => $f['reason'] === 'out_of_stock'),
        ];
    }
}