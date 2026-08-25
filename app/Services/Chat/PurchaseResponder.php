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

    /**
     * @param ?int $userId Authenticated user id, or null for a guest visitor.
     * @param array $contextProducts Products shown in the most recent assistant turn.
     * @return array{text: string, cart_action: ?array, target_code: ?string}|null
     */
    public function respond(string $msg, string $lang, ?int $userId, array $contextProducts = []): ?array
    {
        // Same normalization as CartonQueryResponder — a stray double hyphen would otherwise break the code regex in extractAllItems().
        $msg = preg_replace('/-{2,}/', '-', $msg);
        $msg = preg_replace('/\s{2,}/', ' ', $msg);

        // 1. Strict Intent Check: Prevent false positives on general queries containing "cart"
        // Split into "strong" (an explicit confirm/checkout action — safe to resolve against whatever's
        // already on screen) vs "weak" (nak beli/要买/购买, literally just "want to buy" — just as often
        // a fresh browse opener, e.g. "nak beli cawan" ("I want to buy cups"), as an actual confirmation).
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

        // 2. Extract explicit product codes and quantities from message
        $extractedItems = $this->extractAllItems($msg);

        // "nak beli"/"要买" ("want to buy") is a much broader match than English's narrower "buy it/this/now" —
        // it also fires on a plain "I want to buy cups, any suggestions?" style browse request. With no product
        // code AND no context product to resolve against, there's nothing concrete to act on yet, so defer to the
        // normal search/scenario flow instead of hitting the guest login wall (or asking for a code) prematurely.
        if (empty($extractedItems) && empty($contextProducts)) {
            return null;
        }

        // Same reasoning, but for the case a stale context product IS sitting around (e.g. an
        // out-of-stock item shown several turns ago that the customer never actually acted on) — a bare
        // "nak beli cawan" naming only a broad category, with no strong confirmation cue (no explicit
        // code, no "add to cart"/"buy it"/"checkout"), isn't a confirmation of that specific leftover
        // product just because its category happens to match. Found this session that "saya nak beli
        // cawan" ("I want to buy cups") with a stale out-of-stock cup card still in context got treated
        // as "yes, buy that exact stale cup" and returned an out-of-stock error for a product the
        // customer never named, instead of a fresh category search. Deferred to the normal AI/search
        // flow instead, same as the no-context case above.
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
                // Only populated when the message itself named an explicit code (e.g. the per-card Add to Cart button) — a bare "add to cart" has nothing safe to resume, so pending_items stays null and they're just asked again after logging in.
                'cart_action' => [
                    'type' => 'login_required',
                    'pending_items' => !empty($extractedItems) ? $extractedItems : null,
                ],
                'target_code' => null,
            ];
        }
        
        // 3. Fallback logic when NO explicit product code is present (e.g. "Add both", "Add all", "Yes, add to cart")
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
            // Case B: Exactly 1 card on screen -> Add that item, unless the message names a different category (e.g. "nak beli cawan" while a stirrer is still in context) — that's a new request, not a confirmation.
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

        // 4. Resolve all extracted items
        return $this->resolveMultiple($userId, $extractedItems, $lang);
    }

    /**
     * Enhanced regex pattern parser for multi-item queries.
     * Handles inputs like:
     * - "Add 2 cartons of HIT-CTR-008 and 1 carton of HIT-CTR-003 to cart"
     * - "HIT-CTR-008 x2, HIT-CTR-003 x1"
     */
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
                // A quantity-only fragment split off by a comma that wasn't separating products at all — e.g. "put X in my cart, 3 cartons" splits into "put X in my cart" + "3 cartons". Apply it to the item just parsed instead of silently dropping it.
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

        // "add 10 cartons for each/every/both/all product" is a single shared quantity meant to apply
        // uniformly to every item already extracted above — not just whichever one happened to land in
        // the same comma/"and"-split segment as the number. Found this session that "code1 and code2 ...
        // add 10 cartons for each product" only applied the 10 to code2 (whose segment contained the
        // number), silently leaving code1 at the segment-loop's default of 1 carton.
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

    /**
     * Detects if customer wants to add ALL / BOTH displayed cards in a single command.
     * E.g., "add both", "tambah semua", "add 2 cartons of each", "全部加入"
     */
    protected function isMultipleTargetIntent(string $msg): bool
    {
        return (bool) preg_match(
            '/\b(both|all|semua|dua-dua|setiap|each|every|tiap|全部|两者|一起)\b/iu',
            $msg
        );
    }

    // True when the message names a product category that conflicts with the lone context product — a sign this is a new request, not a confirmation of what's already on screen.
    protected function contextCategoryMismatch(string $msg, array $contextProduct): bool
    {
        $categoryHint = $this->products->detectCategoryHint($msg);
        $contextCategory = $contextProduct['category'] ?? null;

        return $categoryHint && $contextCategory && strtolower($categoryHint) !== strtolower($contextCategory);
    }

    protected function isAffirmative(string $msg): bool
    {
        $trimmed = trim($msg);

        // Anchored to the start and capped in length — an unanchored \b match let "nak" (part of "nak
        // beli", i.e. "want to buy") or "add" appearing anywhere in a longer descriptive sentence get
        // treated as a confirmation of whatever product happened to already be on screen, silently
        // adding it to the cart instead of processing the sentence as a fresh request.
        return (bool) preg_match('/^(yes|yeah|sure|ok|okay|add(\s*to\s*cart)?|ya|boleh|好|是的|加|加入)\b/iu', $trimmed)
            && mb_strlen($trimmed) <= 20;
    }

    protected function extractCartons(string $msg): int
    {
        if (preg_match('/(\d+)\s*(carton|ctns?|ctn|karton|kotak|箱)/i', $msg, $m)) {
            return max(1, (int) $m[1]);
        }

        return 1;
    }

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
                // Looked up fresh (plain-array shape, matching the failure path below) rather than
                // reused from $result['product'] (an Eloquent model) — the caller renders this
                // straight into a product card, and mixing shapes there is asking for trouble.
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
            // Single out-of-stock failure — expose the same shape CartonQueryResponder uses, so the
            // "yes" / "Show alternative products" flows in ChatController can act on it instead of
            // falling back to whatever stale product happened to be shown in the previous turn.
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
            // The products actually touched by this turn (added, or the single out-of-stock failure) —
            // callers should show these instead of whatever was left over from an earlier turn. Found
            // this session that a successful add-by-explicit-code (e.g. looking at product A, then
            // "add HIT-UTS-001 to cart" for unrelated product B) still displayed A's card afterward,
            // since the reply text was right but nothing corrected the attached product for the
            // success case — only the single out-of-stock failure ever did.
            'products' => !empty($addedProducts) ? $addedProducts : ($failedProduct ? [$failedProduct] : []),
            'target_code' => $targetCodes[0] ?? null,
            'any_out_of_stock' => (bool) array_filter($failed, fn ($f) => $f['reason'] === 'out_of_stock'),
        ];
    }
}