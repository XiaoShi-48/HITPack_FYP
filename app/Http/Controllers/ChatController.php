<?php

namespace App\Http\Controllers;

use App\Models\ChatConversation;
use App\Services\OpenRouterService;
use App\Services\Chat\CartonQueryResponder;
use App\Services\Chat\PurchaseResponder;
use App\Services\Chat\AvailabilityResponder;
use App\Services\Chat\IntentClassifier;
use App\Services\Chat\AlternativeProductFinder;
use App\Services\Chat\QuickReplyResponder;
use App\Services\Chat\ChatChips;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ChatController extends Controller
{
    // Loads and returns this session's (or logged-in user's) saved chat messages.
    public function history(Request $request): JsonResponse
    {
        $request->validate([
            'session_id' => 'nullable|string|max:64',
        ]);

        $sessionId = $request->query('session_id');

        //check if user is logged in
        $conversation = Auth::check()
            // user is logged in, get the conversation for the user
            ? ChatConversation::where('user_id', Auth::id())->first()
            // user is not logged in, get the conversation for the session_id
            // if session_id is null, return null
            : ($sessionId ? ChatConversation::where('session_id', $sessionId)->first() : null);

        // Conversation found but not the logged-in user's
        if ($conversation && !Auth::check() && $conversation->user_id !== null) {
            return response()->json(['messages' => []]);
        }

        // If no conversation exists yet
        if (!$conversation) {
            return response()->json(['messages' => []]);
        }

        // Return the messages
        $messages = $conversation->messages()
        //sort by id ascending so that the oldest message is first
            ->orderBy('id')
            ->get()
            ->map(fn ($m) => [
                // assistant or user
                'role' => $m->role,
                'content' => $m->content,
                'products' => $m->products ?? [],
                'suggestions' => $m->suggestions ?? [],
            ]);

        return response()->json(['messages' => $messages]);
    }

    // Deletes all messages in this conversation
    public function clear(Request $request): JsonResponse
    {
        $request->validate([
            'session_id' => 'nullable|string|max:64',
        ]);

        $sessionId = $request->input('session_id');

        $conversation = Auth::check()
            ? ChatConversation::where('user_id', Auth::id())->first()
            : ($sessionId ? ChatConversation::where('session_id', $sessionId)->first() : null);

        // Conversation found but not the logged-in user's -> delete
        if ($conversation && (Auth::check() || $conversation->user_id === null)) {
            $conversation->messages()->delete();
        }

        return response()->json(['status' => 'cleared']);
    }

    // Main chat endpoint
    public function handle(
        Request $request,
        OpenRouterService $ai,
        CartonQueryResponder $cartonResponder,
        PurchaseResponder $purchaseResponder,
        AvailabilityResponder $availabilityResponder,
        IntentClassifier $intent,
        AlternativeProductFinder $alternativeFinder,
        QuickReplyResponder $quickReply,
        \App\Services\SupabaseService $supabase
    ): JsonResponse {
        Log::info('Chat auth check', ['user_id' => Auth::id(), 'session' => session()->getId()]);

        $request->validate([
            'message' => 'required|string|max:500',
            'session_id' => 'nullable|string|max:64',
        ]);

        // ensure message clean before any intent classification or AI calls
        $message = trim($request->input('message'));

        // Normalize repeated hyphens/whitespace (e.g. "hit-cup--009") before any code regex runs downstream.
        $message = preg_replace('/-{2,}/', '-', $message);
        $message = preg_replace('/\s{2,}/', ' ', $message);

        // Converts "10k"/"2.5k" shorthand into a plain number
        // e.g. "10000".
        $message = preg_replace_callback(
            '/\b(\d+(?:\.\d+)?)k\b/i',
            fn ($m) => (string) (int) round(((float) $m[1]) * 1000),
            $message
        );

        $lowerMessage = strtolower($message);
        //get session id from request or generate a new one if not provided
        //uuid is used to generate a unique session id
        $sessionId = $request->input('session_id') ?: (string) Str::uuid();

        $conversation = $this->resolveConversation($sessionId);

        // resolveConversation() may have swapped in a new session_id — use that from here on.
        $sessionId = $conversation->session_id;

        $lastAssistantMessage = $conversation->messages()
            ->where('role', 'assistant')
            ->orderBy('id', 'desc')
            ->first();

        // A bare reply with no language signal of its own 
        // (e.g. "16oz" mid-Chinese-conversation) 
        // should stay in chinese
        // not silently default to English.
        $fallbackLang = $lastAssistantMessage
            ? app(\App\Services\Chat\LanguageService::class)->detect($lastAssistantMessage->content)
            : null;

        // Single source of truth for intent flags, instead of scattered preg_match calls.
        $signals = $intent->classify($message, $fallbackLang);

        // ── STEP 1: EARLY CONTEXT INTERCEPTIONS (bypass AI for structural intents) ──

        // A0-A2: "Custom quantity", "Compare these products", "View Details" (bare or "for {code}") — see QuickReplyResponder.
        if ($qr = $quickReply->respond($message, $signals->lang, $lastAssistantMessage->products ?? [])) {
            $result = $this->buildResult($qr['text'], $qr['products'], $qr['suggestions'], $sessionId);
            $this->persistChatTurn($conversation, $message, $result);
            return response()->json($result);
        }

        // A2b. "Show alternative products" chip click.
        if (ChatChips::matches('show_alternatives', trim($message))) {
            // 1. Get what was just out of stock.
            $pending = $lastAssistantMessage->cart_action ?? null;

            if ($pending && !empty($pending['product_code']) && !empty($pending['category'])) {
                // 2. Show real in-stock alternatives for it.
                $result = $this->buildAlternativesResult($pending, $signals->lang, $sessionId, $alternativeFinder);
                $this->persistChatTurn($conversation, $message, $result);
                return response()->json($result);
            }
        }

        // A2c. Typed version of the "Show alternative products" chip, e.g. "alternative for HIT-CUP-001".
        if (
            // 1. Message mentions "alternative" and names a product code.
            preg_match('/\balternative(s)?\b|produk alternatif|pilihan lain|替代产品|其他选择|其他选项/i', $message)
            && preg_match('/\b([A-Z]{2,}-[A-Z0-9]+-\d+)\b/i', $message, $altCodeMatch)
        ) {
            // 2. Look up that product.
            $altProduct = $supabase->getProductByCode(strtoupper($altCodeMatch[1]));

            if ($altProduct) {
                // 3. Show real in-stock alternatives for it.
                $result = $this->buildAlternativesResult(
                    ['product_code' => $altProduct['code'], 'category' => $altProduct['category']],
                    $signals->lang,
                    $sessionId,
                    $alternativeFinder
                );
                $this->persistChatTurn($conversation, $message, $result);
                return response()->json($result);
            }
        }

        // A. Bare "yes/ok/boleh" — resolve against whatever the previous bot turn actually offered, instead of re-asking for a product code.
        if ($signals->isAffirmation) {
            $pending = $lastAssistantMessage->cart_action ?? null;
            $contextProducts = $lastAssistantMessage->products ?? [];

            // An affirmation can carry its own quantity or code too (e.g. "yes add 3 cartons"), not
            // just a bare "yes" — without this, any quantity actually stated here was silently
            // dropped in favor of whatever default (usually 1 carton, or the pending amount) the
            // confirm message below would otherwise fall back to.
            $explicitCartons = null;
            if (preg_match('/(\d+)\s*(cartons?|ctns?|ctn|karton|箱)/i', $message, $cartonMatch)) {
                $explicitCartons = (int) $cartonMatch[1];
            }
            $explicitCode = null;
            if (preg_match('/\b([A-Z]{2,}-[A-Z0-9]+-\d+)\b/i', $message, $codeMatch)) {
                $explicitCode = strtoupper($codeMatch[1]);
            }

            // Case 1: pending add-to-cart — if it was out of stock, "yes" means "find alternatives", not "retry the same failed add".
            if ($pending && ($pending['type'] ?? null) === 'add_to_cart') {
                if (!empty($pending['out_of_stock']) && !empty($pending['category'])) {
                    $result = $this->buildAlternativesResult($pending, $signals->lang, $sessionId, $alternativeFinder);
                    $this->persistChatTurn($conversation, $message, $result);
                    return response()->json($result);
                }

                $cartons = $explicitCartons ?? ($pending['cartons'] ?? null);
                $confirmMsg = 'add to cart ' . ($explicitCode ?? $pending['product_code'])
                    . ($cartons ? " {$cartons} cartons" : '');

                $purchase = $purchaseResponder->respond($confirmMsg, $signals->lang, Auth::id(), []);

                if ($purchase !== null) {
                    // Shows the product actually touched by this turn instead of whatever the pending action's stale card was.
                    $purchaseProducts = !empty($purchase['products']) ? $purchase['products'] : $contextProducts;
                    $result = $this->buildResult($purchase['text'], $purchaseProducts, $this->suggestionsForPurchase($purchase, $signals->lang), $sessionId, $purchase['cart_action'] ?? null);
                    $this->persistChatTurn($conversation, $message, $result);
                    return response()->json($result);
                }
            }

            // Case 2: no pending action — synthesize "add to cart", embedding the code when exactly one product is shown (or explicitly named in this message) so a login-wall hit still has something specific to resume.
            if (!empty($contextProducts)) {
                $targetCode = $explicitCode
                    ?? (count($contextProducts) === 1 && !empty($contextProducts[0]['code']) ? $contextProducts[0]['code'] : null);

                // A stated quantity must survive even without a specific target code (e.g. "yes add 3
                // cartons" after the assistant already singled out one product from 2+ shown) — it was
                // previously dropped entirely whenever $targetCode stayed null, silently defaulting to 1.
                $confirmMsg = ($targetCode ? "add to cart {$targetCode}" : 'add to cart')
                    . ($explicitCartons ? " {$explicitCartons} cartons" : '');

                $purchase = $purchaseResponder->respond($confirmMsg, $signals->lang, Auth::id(), $contextProducts);

                if ($purchase !== null) {
                    // Shows the product actually touched by this turn instead of whatever was left over from the previous turn.
                    $purchaseProducts = !empty($purchase['products']) ? $purchase['products'] : $contextProducts;
                    $result = $this->buildResult($purchase['text'], $purchaseProducts, $this->suggestionsForPurchase($purchase, $signals->lang), $sessionId, $purchase['cart_action'] ?? null);
                    $this->persistChatTurn($conversation, $message, $result);
                    return response()->json($result);
                }
            }

            // Case 3: genuinely nothing to confirm against — ask for a product code.
            $result = $this->buildResult(
                match ($signals->lang) {
                    'ms' => "Baiklah! Sila taip **Kod Produk** dan **bilangan karton** yang anda mahu supaya saya boleh selesaikan pesanan anda!",
                    'zh' => "好的！请输入您想要的**产品代码**和**箱数**，我将为您完成订单！",
                    default => "Awesome! Let's get that sorted out for you. Please type your desired **Product Code** and the **number of cartons** you'd like so I can finalize the order for you!",
                },
                [],
                [ChatChips::t('what_products', $signals->lang), ChatChips::t('show_bestsellers', $signals->lang)],
                $sessionId
            );
            $this->persistChatTurn($conversation, $message, $result);
            return response()->json($result);
        }

        // B. Purchase intent — checked before carton intent so "add 5 cartons of X to cart" isn't misrouted into a carton calculation.
        if ($signals->hasPurchaseIntent) {
            $contextProducts = $lastAssistantMessage->products ?? [];

            $purchase = $purchaseResponder->respond($message, $signals->lang, Auth::id(), $contextProducts);

            if ($purchase !== null) {
                // Shows the product(s) actually touched by this turn — added, or the single
                // out-of-stock failure — instead of whatever stale card was left over from the
                // previous turn.
                $purchaseProducts = !empty($purchase['products']) ? $purchase['products'] : $contextProducts;

                $result = $this->buildResult($purchase['text'], $purchaseProducts, $this->suggestionsForPurchase($purchase, $signals->lang), $sessionId, $purchase['cart_action'] ?? null);
                $this->persistChatTurn($conversation, $message, $result);
                return response()->json($result);
            }
        }

        // C. Availability check ("still available?", "in stock?")
        $contextProducts = $lastAssistantMessage->products ?? [];

        if ($availability = $availabilityResponder->respond($message, $contextProducts, $signals->lang)) {

            // An explicit code resolved directly (possibly outside the stale context, e.g. the very
            // first message of a conversation) takes over as the product shown, instead of whatever
            // was left over from an earlier, unrelated turn.
            $availabilityProducts = !empty($availability['product']) ? [$availability['product']] : $contextProducts;

            $isOutOfStock = str_contains($availability['text'], 'out of stock') || str_contains($availability['text'], 'kehabisan stok') || str_contains($availability['text'], '缺货');

            // "Add to cart" only shown for exactly one product — ambiguous with 2+, each card has its own button.
            // Uses "how many cartons do I need" (not "...do you need"), since chips are sent as the customer's own message.
            $suggestions = match (true) {
                $isOutOfStock => [ChatChips::t('show_alternatives', $signals->lang), ChatChips::t('delivery_timeline', $signals->lang), ChatChips::t('what_products', $signals->lang)],
                count($availabilityProducts) === 1 => [ChatChips::t('add_to_cart', $signals->lang), ChatChips::t('how_many_cartons_i', $signals->lang), ChatChips::t('show_similar', $signals->lang)],
                default => [ChatChips::t('how_many_cartons_i', $signals->lang), ChatChips::t('show_similar', $signals->lang)],
            };

            // So a follow-up "Show alternative products" click has something to resolve against.
            $availabilityCartAction = ($isOutOfStock && count($availabilityProducts) === 1) ? [
                'type' => 'add_to_cart',
                'product_code' => $availabilityProducts[0]['code'],
                'category' => $availabilityProducts[0]['category'] ?? null,
                'out_of_stock' => true,
            ] : null;

            $result = $this->buildResult(
                $availability['text'],
                $availabilityProducts,
                $suggestions,
                $sessionId,
                $availabilityCartAction
            );

            $this->persistChatTurn($conversation, $message, $result);

            return response()->json($result);
        }

        // C1. Bare product code (e.g. just "HIT-CUP-001") — check real stock before asking for a quantity.
        if (
            // 1. No quantity/purchase words in the message at all.
            !$signals->hasCartonIntent && !$signals->hasQuantity && !$signals->hasPurchaseIntent
            // 2. The whole message is just a product code.
            && preg_match('/^([A-Z]{2,}-[A-Z0-9]+-\d+)[.!?]?$/i', $message, $bareCodeMatch)
            // 3. Look up its real stock.
            && ($bareCode = $availabilityResponder->respondForCode($bareCodeMatch[1], $signals->lang)) !== null
        ) {
            $isOutOfStock = str_contains($bareCode['text'], 'out of stock') || str_contains($bareCode['text'], 'kehabisan stok') || str_contains($bareCode['text'], '缺货');

            $suggestions = $isOutOfStock
                ? [ChatChips::t('show_alternatives', $signals->lang), ChatChips::t('delivery_timeline', $signals->lang), ChatChips::t('what_products', $signals->lang)]
                : [ChatChips::t('add_to_cart', $signals->lang), ChatChips::t('how_many_cartons_i', $signals->lang), ChatChips::t('show_similar', $signals->lang)];

            // So a follow-up "Show alternative products" click has something to resolve against.
            $bareCodeCartAction = $isOutOfStock ? [
                'type' => 'add_to_cart',
                'product_code' => $bareCode['product']['code'],
                'category' => $bareCode['product']['category'] ?? null,
                'out_of_stock' => true,
            ] : null;

            $result = $this->buildResult($bareCode['text'], [$bareCode['product']], $suggestions, $sessionId, $bareCodeCartAction);
            $this->persistChatTurn($conversation, $message, $result);
            return response()->json($result);
        }

        // C. Carton / quantity questions — delegate ENTIRELY to CartonQueryResponder.
        if ($signals->hasCartonIntent || $signals->hasQuantity) {
            $contextProducts = $lastAssistantMessage->products ?? [];
            $carton = $cartonResponder->respond($message, $signals->lang, $contextProducts);

            if ($carton !== null) {
                $cartAction = $carton['resolved'] ? [
                    'type' => 'add_to_cart',
                    'product_code' => $carton['resolved']['code'],
                    'qty' => $carton['resolved']['qty'],
                    'cartons' => $carton['resolved']['cartons'],
                    'out_of_stock' => !empty($carton['out_of_stock']),
                    'category' => $carton['product']['category'] ?? null,
                ] : null;

                $suggestions = match (true) {
                    !empty($carton['out_of_stock']) => [ChatChips::t('show_alternatives', $signals->lang), ChatChips::t('delivery_timeline', $signals->lang), ChatChips::t('what_products', $signals->lang)],
                    (bool) $carton['resolved'] => [ChatChips::t('yes_add_to_cart', $signals->lang), ChatChips::t('show_alternatives', $signals->lang), ChatChips::t('delivery_timeline', $signals->lang)],
                    default => [ChatChips::t('show_product_codes', $signals->lang), ChatChips::t('what_products', $signals->lang)],
                };

                // Show the product this calc actually resolved against, not leftover products still sitting in context from the previous turn.
                $cartonProducts = match (true) {
                    !empty($carton['product']) => [$carton['product']],
                    !empty($carton['reset_context']) => [],
                    default => $contextProducts,
                };

                $result = $this->buildResult($carton['text'], $cartonProducts, $suggestions, $sessionId, $cartAction);
                $this->persistChatTurn($conversation, $message, $result);
                return response()->json($result);
            }
            // If CartonQueryResponder returns null, fall through to the normal AI path below.
        }

        // ── STEP 2: CONVERSATIONAL AI CORE ──
        $history = $conversation->messages()
            ->orderBy('id', 'desc')
            ->limit(20)
            ->get()
            ->reverse()
            ->map(fn ($m) => ['role' => $m->role, 'content' => $m->content])
            ->values()
            ->all();

        try {
            $result = $ai->chat($message, $history, $contextProducts);
        } catch (Throwable $e) {
            Log::error('ChatController: OpenRouterService threw', [
                'session_id' => $sessionId,
                'message' => $message,
                'error' => $e->getMessage(),
            ]);
            $result = ['reply' => null, 'products' => []];
        }

        if (empty($result['reply'])) {
            Log::warning('ChatController: empty reply from AI layer, using fallback', [
                'session_id' => $sessionId,
                'message' => $message,
            ]);
            $result['reply'] = $this->fallbackReply($message);
        }

        // ── STEP 3: DYNAMIC SUGGESTIONS & PRODUCT ATTACHMENT ──

        if (!empty($result['business_categories'])) {
            // Show chips for the categories this business reply actually named, not the generic default.
            $result['suggestions'] = array_slice(array_merge(
                array_map(fn ($category) => $this->chipForCategory($category, $signals->lang), (array) $result['business_categories']),
                [ChatChips::t('what_products', $signals->lang)]
            ), 0, 4);
        } elseif ($signals->hasCalcKeywords && !$signals->hasQuantity && empty($result['products'])) {
            // Genuine calc intent, no quantity given, nothing else to show — the only case "Calculate for 500 pcs" makes sense.
            $result['products'] = [];
            $result['suggestions'] = [
                ChatChips::t('calc_500', $signals->lang),
                ChatChips::t('calc_1000', $signals->lang),
                ChatChips::t('what_products', $signals->lang),
            ];
        } elseif ($signals->hasPurchaseDesire && empty($result['products'])) {
            // "I want/need/buy" something but nothing matched — ask them to narrow down instead of jumping to carton math.
            $result['suggestions'] = [
                ChatChips::t('what_products', $signals->lang),
                ChatChips::t('show_cups', $signals->lang),
                ChatChips::t('show_containers', $signals->lang),
            ];
        } elseif ($signals->isAskingCheapest) {
            // ProductRecommender only ranks by similarity, so "cheapest" needs an explicit price-ascending sort here.
            $products = $result['products'] ?? [];
            usort($products, fn ($a, $b) => ($a['price'] ?? PHP_FLOAT_MAX) <=> ($b['price'] ?? PHP_FLOAT_MAX));
            $result['products'] = $this->attachCartActions($products);
            $result['suggestions'] = [
                ChatChips::t('how_many_cartons_i', $signals->lang),
                ChatChips::t('compare_products', $signals->lang),
                ChatChips::t('ask_delivery', $signals->lang),
            ];
        } elseif ($signals->isAskingForDetails && !empty($result['products'])) {
            $result['products'] = $this->attachCartActions(
                $result['products'] ?? []
            );

            $result['suggestions'] = $quickReply->cartonSuggestions(
                $result['products'],
                $signals->lang
            );
        } else {
            // Default case — includes knowledge-only answers like "what is bagasse" with no product.
            $result['products'] = $this->attachCartActions(
                $result['products'] ?? []
            );
            $result['suggestions'] = $this->getDynamicSuggestions($result, $lowerMessage, $quickReply, $signals->lang);
        }

        // Deliberately NOT carrying old product cards forward here — every path that reaches this point (scenario guidance, knowledge answers, size clarification, a fresh search that found nothing) is intentionally not about a specific product yet, so showing leftover cards from a previous, unrelated turn is misleading rather than helpful. Paths that genuinely continue discussing "the same item" (availability, purchase, carton) already pass their own context products explicitly above and never reach here.
        $result['session_id'] = $sessionId;

        // ── STEP 4: DATABASE PERSISTENCE ──
        $this->persistChatTurn($conversation, $message, $result);

        return response()->json($result);
    }

    // Finds or creates this session's conversation, linking it to the logged-in account if any.
    protected function resolveConversation(string $sessionId): ChatConversation
    {
        if (!Auth::check()) {
            $existing = ChatConversation::where('session_id', $sessionId)->first();

            // A stale session_id could still belong to another account after logout — never reuse it.
            if ($existing && $existing->user_id !== null) {
                // Generate a brand-new session_id instead.
                return ChatConversation::create(['session_id' => (string) Str::uuid()]);
            }

            return ChatConversation::firstOrCreate(['session_id' => $sessionId]);
        }

        $conversation = ChatConversation::where('user_id', Auth::id())->first();

        if ($conversation) {
            return $conversation;
        }

        $existing = ChatConversation::where('session_id', $sessionId)->first();

        if ($existing && $existing->user_id === null) {
            $existing->update(['user_id' => Auth::id()]);
            return $existing;
        }

        // session_id already taken by someone else's account (e.g. a shared browser) — generate a fresh one rather than collide.
        return ChatConversation::create([
            'session_id' => $existing ? (string) Str::uuid() : $sessionId,
            'user_id' => Auth::id(),
        ]);
    }

    // Finds a real in-stock alternative product and builds a reply showing it.
    protected function buildAlternativesResult(array $pending, string $lang, string $sessionId, \App\Services\Chat\AlternativeProductFinder $alternativeFinder): array
    {
        $found = $alternativeFinder->find(
            $pending['product_code'],
            $pending['category']
        );

        if ($found === null) {
            $text = match ($lang) {
                'ms' => 'Maaf, kami tiada produk alternatif dalam kategori ini yang mempunyai stok mencukupi buat masa ini.',
                'zh' => '抱歉，该类别目前没有库存充足的替代产品。',
                default => "Unfortunately we don't have any other in-stock options in this category right now.",
            };

            return $this->buildResult($text, [], [ChatChips::t('what_products', $lang)], $sessionId);
        }

        $text = $found['same_size']
            ? match ($lang) {
                'ms' => 'Berikut adalah pilihan lain dalam saiz yang sama yang mempunyai stok:',
                'zh' => '以下是同尺寸的其他有库存的选择：',
                default => "Here's a similar option in the same size that's in stock:",
            }
            : match ($lang) {
                'ms' => 'Kami tiada pilihan lain dalam saiz yang sama buat masa ini, tetapi berikut adalah alternatif dalam saiz berbeza yang mempunyai stok:',
                'zh' => '该尺寸暂无其他库存，但以下是有库存的不同尺寸选择：',
                default => "We don't have another option in the same size in stock right now, but here's an alternative in a different size that's available:",
            };

        return $this->buildResult(
            $text,
            $this->attachCartActions($found['products']),
            [ChatChips::t('compare_products', $lang), ChatChips::t('still_available', $lang)],
            $sessionId
        );
    }

    // Standard JSON-shaped result array used by every early-return branch, so cart_action handling isn't duplicated.
    protected function buildResult(string $reply, array $products, array $suggestions, string $sessionId, ?array $cartAction = null): array
    {
        $result = [
            'reply' => $reply,
            'products' => $products,
            'suggestions' => $suggestions,
            'session_id' => $sessionId,
        ];

        if ($cartAction) {
            $result['cart_action'] = $cartAction;
        }

        return $result;
    }

    // Picks the quick-reply buttons to show after a purchase attempt.
    protected function suggestionsForPurchase(array $purchase, string $lang): array
    {
        if (($purchase['cart_action']['type'] ?? null) === 'login_required') {
            return [ChatChips::t('log_in', $lang), ChatChips::t('continue_browsing', $lang)];
        }

        if (($purchase['cart_action']['type'] ?? null) === 'added_to_cart') {
            return [ChatChips::t('view_cart', $lang), ChatChips::t('continue_shopping', $lang), ChatChips::t('checkout', $lang)];
        }

        if (!empty($purchase['any_out_of_stock'])) {
            return [ChatChips::t('show_alternatives', $lang), ChatChips::t('delivery_timeline', $lang), ChatChips::t('what_products', $lang)];
        }

        return [ChatChips::t('show_product_codes', $lang), ChatChips::t('what_products', $lang)];
    }

    // Maps a business_categories entry (e.g. "Carry Bags") to its matching "Show me X" chip.
    protected function chipForCategory(string $category, string $lang): string
    {
        $key = match (strtolower(trim($category))) {
            'cups' => 'show_cups',
            'containers' => 'show_containers',
            'utensils' => 'show_utensils',
            'carry bags' => 'show_carry_bags',
            'trays' => 'show_trays',
            default => 'what_products',
        };

        return ChatChips::t($key, $lang);
    }

    // Attach a cart_action to every product card so the frontend can render an "Add to Cart" button without a second lookup.
    protected function attachCartActions(array $products): array
    {
        return collect($products)->map(function ($p) {
            $p['cart_action'] = [
                'type' => 'add_to_cart',
                'product_code' => $p['code'],
                'cartons' => 1,
            ];
            return $p;
        })->all();
    }

    // Saves this turn's user message and the AI's reply into the conversation history.
    protected function persistChatTurn(ChatConversation $conversation, string $userMessage, array $result): void
    {
        try {
            $conversation->messages()->create([
                'role' => 'user',
                'content' => $userMessage,
            ]);

            $conversation->messages()->create([
                'role' => 'assistant',
                'content' => $result['reply'],
                'products' => $result['products'] ?? [],
                'suggestions' => $result['suggestions'] ?? [],
                'cart_action' => $result['cart_action'] ?? null,
            ]);
        } catch (Throwable $e) {
            Log::error('ChatController: failed to persist chat turn', [
                'session_id' => $conversation->session_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    // Generic error message shown when the AI fails to reply at all.
    protected function fallbackReply(string $message): string
    {
        return "Sorry, I'm having trouble looking that up right now. Could you try again in a moment, or ask in a different way?";
    }

    // Picks quick-reply buttons based on what kind of AI reply this was.
    protected function getDynamicSuggestions(array $result, string $lowerMessage, QuickReplyResponder $quickReply, string $lang): array
    {
        if (!empty($result['products'])) {
            if (count($result['products']) === 1) {
                return $quickReply->cartonSuggestions($result['products'], $lang);
            }

            // 2+ products — each card has its own Add to Cart button now, so skip the ambiguous chip.
            return [
                ChatChips::t('compare_products', $lang),
                ChatChips::t('still_available', $lang),
            ];
        }

        if (preg_match('/\b(what|how|why|apa|bagaimana|mana|explain)\b/i', $lowerMessage)) {
            $pool = [
                'pla' => 'what_is_pla',
                'bagasse' => 'what_is_bagasse',
                'compostable' => 'is_compostable',
                'biodegradable' => 'why_biodegradable',
            ];

            foreach ($pool as $keyword => $chipKey) {
                if (str_contains($lowerMessage, $keyword)) {
                    unset($pool[$keyword]);
                }
            }

            return array_slice(array_merge(
                [ChatChips::t('show_related', $lang)],
                array_map(fn ($chipKey) => ChatChips::t($chipKey, $lang), array_values($pool))
            ), 0, 4);
        }

        // No products in context — "Add to cart" would have nothing to resolve against here.
        return [
            ChatChips::t('what_products', $lang),
            ChatChips::t('show_similar', $lang),
        ];
    }

}