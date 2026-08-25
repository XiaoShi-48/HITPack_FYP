<?php

namespace App\Services\Chat;

use App\Services\SupabaseService;

class CartonQueryResponder
{
    public function __construct(
        protected SupabaseService $supabase,
        protected CartonCalculator $calculator,
        protected ProductRecommender $products
    ) {}

    public function respond(string $msg, string $lang, array $contextProducts = []): ?array
    {
        $msg = preg_replace('/-{2,}/', '-', $msg);
        $msg = preg_replace('/\s{2,}/', ' ', $msg);

        // ── Customer asks a budget question with no single product to calculate against — either no
        // context at all (e.g. "budget RM500, what can I get?") or 2+ unrelated products left over
        // from an earlier, different turn (e.g. containers were shown, then the customer asks a fresh
        // budget question with no stated quantity — logged-in conversations especially can carry stale
        // context across topics like this, since a new session_id doesn't start a new conversation for
        // an authenticated account). The affordability branch below only fires with EXACTLY one
        // existing product, so without this the message fell through to a free-text LLM reply (empty
        // context) or a confusing generic fallback dragging along the stale products (2+ context).
        if (
            count($contextProducts) !== 1 &&
            preg_match('/\bRM\s*(\d+(?:[.,]\d+)?)\b/i', $msg) &&
            $this->products->detectCategoryHint($msg) === null
        ) {
            return [
                'text' => match ($lang) {
                    'ms' => 'Baik! Jenis pembungkusan apa yang anda perlukan? (cawan, bekas, beg, dulang, atau peralatan makan)',
                    'zh' => '好的！您需要哪种类型的包装？（杯子、容器、袋子、托盘或餐具）',
                    default => 'Sure! What type of packaging are you looking for? (cups, containers, bags, trays, or utensils)',
                },
                'resolved' => null,
                // Signals ChatController to drop whatever stale products were left over from an earlier,
                // unrelated turn instead of attaching them to this fresh clarifying question.
                'reset_context' => true,
            ];
        }

        // ── Customer asks "How many pieces are in ONE carton?" ──
        if (
            count($contextProducts) === 1 &&
            // No RM figure present — a budget/affordability question like "how many cartons can I
            // get with RM500?" must never be read as this FAQ, it belongs to the affordability branch
            // below instead. Found this session that the old "how many...carton" pattern matched that
            // phrasing too, since it had no such exclusion and no requirement that "pieces/pcs" (not
            // just "cartons") is what's actually being asked "how many" of.
            !preg_match('/\bRM\s*\d/i', $msg) &&
            preg_match(
                '/(pcs\s*per\s*carton|pieces?\s*per\s*carton|carton\s*size|per\s*carton|each\s*carton|how\s+many\s+(?:pcs|pieces)\b.{0,20}\b(?:carton|box)|pieces?.*carton|pcs.*carton|per\s+box|each\s+box|每箱|一箱|每箱几件|每箱多少件|每盒|setiap\s*karton|satu\s*karton)/i',
                strtolower($msg)
            )
        ) {
            $product = $contextProducts[0];
            $pcsPerCarton = (int) ($product['pcs_per_ctn'] ?? 0);

            return [
                'text' => match ($lang) {
                    'ms' =>
                        "Setiap karton {$product['name']} ({$product['code']}) mengandungi {$pcsPerCarton} unit.\n\nBerapa unit atau berapa karton yang anda perlukan?",
                    'zh' =>
                        "{$product['name']}（{$product['code']}）每箱包含 {$pcsPerCarton} 件。\n\n请问您需要多少件或多少箱？",
                    default =>
                        "Each carton of {$product['name']} ({$product['code']}) contains {$pcsPerCarton} pcs.\n\nHow many pieces or cartons would you like?",
                },
                'resolved' => null,
                'product' => $product,
            ];
        }

        // ── Customer asks "how many cartons can I get with RM500?" (budget affordability) ── must
        // run before the bare-number fallbacks below, which would otherwise misread the "500" in
        // "RM500" as a piece quantity and answer a completely different question — found this session
        // that "berapa karton boleh dapat dengan RM500?" got read as "500 pieces needed", producing a
        // nonsense "you need 1 carton" answer instead of an actual affordability calculation.
        if (
            count($contextProducts) === 1 &&
            !empty($contextProducts[0]['code']) &&
            preg_match('/\bRM\s*(\d+(?:[.,]\d+)?)\b/i', $msg, $budgetMatch)
        ) {
            $product = $contextProducts[0];
            $budget = (float) str_replace(',', '', $budgetMatch[1]);
            $pricePerCarton = (float) ($product['price'] ?? 0);

            if ($pricePerCarton > 0) {
                $budgetFmt = number_format($budget, 2);
                $priceFmt = number_format($pricePerCarton, 2);
                $affordableCartons = (int) floor($budget / $pricePerCarton);

                if ($affordableCartons < 1) {
                    return [
                        'text' => match ($lang) {
                            'ms' => "Maaf, bajet RM{$budgetFmt} tidak mencukupi untuk 1 karton {$product['name']} ({$product['code']}), yang berharga RM{$priceFmt} setiap karton.",
                            'zh' => "抱歉，RM{$budgetFmt} 的预算不足以购买 1 箱 {$product['name']}（{$product['code']}），每箱价格为 RM{$priceFmt}。",
                            default => "Sorry, a budget of RM{$budgetFmt} isn't enough for even 1 carton of {$product['name']} ({$product['code']}), which costs RM{$priceFmt} per carton.",
                        },
                        'resolved' => null,
                        'product' => $product,
                    ];
                }

                $pcsPerCarton = (int) ($product['pcs_per_ctn'] ?? 0);
                $spentFmt = number_format($affordableCartons * $pricePerCarton, 2);
                $remainingFmt = number_format($budget - ($affordableCartons * $pricePerCarton), 2);
                $stock = (int) ($product['stock_quantity'] ?? 0);
                $enoughStock = $stock >= $affordableCartons;

                return [
                    'text' => match ($lang) {
                        'ms' => "Dengan bajet RM{$budgetFmt}, anda boleh mendapatkan {$affordableCartons} karton {$product['name']} ({$product['code']}) — berjumlah RM{$spentFmt}, baki RM{$remainingFmt}.\n\n"
                            . ($enoughStock
                                ? "Kami mempunyai stok yang mencukupi.\n\nAdakah anda mahu saya menambahkannya ke troli anda?"
                                : "Maaf, stok tidak mencukupi untuk kuantiti ini.\n\nAdakah anda mahu saya cadangkan produk alternatif?"),
                        'zh' => "预算 RM{$budgetFmt} 可购买 {$affordableCartons} 箱 {$product['name']}（{$product['code']}）— 共 RM{$spentFmt}，剩余 RM{$remainingFmt}。\n\n"
                            . ($enoughStock
                                ? "目前库存充足。\n\n要我帮您加入购物车吗？"
                                : "抱歉，库存不足以满足此数量。\n\n需要我推荐其他产品吗？"),
                        default => "With a budget of RM{$budgetFmt}, you can get {$affordableCartons} carton(s) of {$product['name']} ({$product['code']}) — totaling RM{$spentFmt}, with RM{$remainingFmt} remaining.\n\n"
                            . ($enoughStock
                                ? "We currently have sufficient stock.\n\nWould you like me to add them to your cart?"
                                : "Unfortunately we don't have enough stock for that quantity.\n\nWould you like me to suggest an alternative product instead?"),
                    },
                    'resolved' => [
                        'code' => $product['code'],
                        'qty' => $affordableCartons * $pcsPerCarton,
                        'cartons' => $affordableCartons,
                    ],
                    'out_of_stock' => !$enoughStock,
                    'product' => $product,
                ];
            }
        }

        // ── Customer says "2 cartons" with 2+ products in context and no code named — can't tell
        // which one this applies to, so ask instead of silently dropping the quantity or guessing.
        if (
            count($contextProducts) > 1 &&
            preg_match('/(\d+)\s*(cartons?|ctns?|ctn|karton|箱)/i', $msg, $m) &&
            !preg_match('/\b([A-Z]{2,}-[A-Z0-9]+-\d+)\b/i', $msg)
        ) {
            $cartons = (int) $m[1];
            $names = collect($contextProducts)->map(fn ($p) => "{$p['name']} ({$p['code']})")->implode(', ');

            return [
                'text' => match ($lang) {
                    'ms' => "{$cartons} karton untuk produk yang mana? {$names}",
                    'zh' => "{$cartons} 箱是指哪个产品？{$names}",
                    default => "Which product would you like {$cartons} carton(s) of? {$names}",
                },
                'resolved' => null,
            ];
        }

        // ── Customer says "2 cartons" ──
        if (
            count($contextProducts) === 1 &&
            preg_match('/(\d+)\s*(cartons?|ctns?|ctn|karton|箱)/i', $msg, $m)
        ) {
            $product = $contextProducts[0];

            // A different code than the lone context product means trust the typed code, not the stale context.
            if (preg_match('/\b([A-Z]{2,}-[A-Z0-9]+-\d+)\b/i', $msg, $codeMatch)) {
                $typedCode = strtoupper($codeMatch[1]);
                if ($typedCode !== strtoupper($product['code'] ?? '')) {
                    $looked = $this->supabase->getProductByCode($typedCode);
                    if ($looked) {
                        $product = $looked;
                    }
                }
            }

            $cartons = (int) $m[1];
            $pcsPerCarton = (int) ($product['pcs_per_ctn'] ?? 0);
            $stock = (int) ($product['stock_quantity'] ?? 0);

            // stock_quantity is stored in cartons (see CartService), so compare against cartons requested, not total pieces.
            $totalPieces = $cartons * $pcsPerCarton;
            $enoughStock = $stock >= $cartons;

            return [
                'text' => match ($lang) {
                    'ms' => $enoughStock
                        ? "{$cartons} karton {$product['name']} bersamaan {$totalPieces} unit.\n\nKami mempunyai stok yang mencukupi.\n\nAdakah anda mahu saya menambahkannya ke troli anda?"
                        : "{$cartons} karton {$product['name']} bersamaan {$totalPieces} unit.\n\nMaaf, stok tidak mencukupi untuk pesanan ini.\n\nAdakah anda mahu saya cadangkan produk alternatif?",
                    'zh' => $enoughStock
                        ? "{$cartons} 箱 {$product['name']} 共 {$totalPieces} 件。\n\n目前库存充足。\n\n要我帮您加入购物车吗？"
                        : "{$cartons} 箱 {$product['name']} 共 {$totalPieces} 件。\n\n抱歉，库存不足以满足此订单。\n\n需要我推荐其他产品吗？",
                    default => $enoughStock
                        ? "{$cartons} carton(s) of {$product['name']} ({$product['code']}) contain {$totalPieces} pcs.\n\nWe currently have sufficient stock.\n\nWould you like me to add them to your cart?"
                        : "{$cartons} carton(s) of {$product['name']} ({$product['code']}) contain {$totalPieces} pcs.\n\nUnfortunately we don't have enough stock for this order right now.\n\nWould you like me to suggest an alternative product instead?",
                },
                'resolved' => [
                    'code' => $product['code'],
                    'qty' => $totalPieces,
                    'cartons' => $cartons,
                ],
                'out_of_stock' => !$enoughStock,
                'product' => $product,
            ];
        }

        // ── Detect carton intent ──
        $hasCartonIntent = (bool) preg_match('/\b(cartons?|ctns?|ctn|karton|箱)\b/i', $msg);

        if (!$hasCartonIntent) {
            // No "carton" word, but a bare pcs/pax/units quantity with exactly one product in context is still a carton-calculation request —
            // unless the message names a different category (e.g. "need bowls" while a cup is in context), which means it's a new search, not a quantity for the old product.
            if (
                count($contextProducts) === 1 &&
                !empty($contextProducts[0]['code']) &&
                // "orang" is Malay for "person/people" (e.g. "4000orang") — without it, a natural Malay
                // pax phrasing fell through to the general chat flow instead of resolving against the
                // single product already in context, unlike its English equivalent "4000 pax/people".
                preg_match('/(\d+)\s*(pcs|pieces|units|pax|orang)\b/i', $msg, $qm)
            ) {
                $categoryHint = $this->products->detectCategoryHint($msg);
                $contextCategory = $contextProducts[0]['category'] ?? null;

                if ($categoryHint && $contextCategory && strtolower($categoryHint) !== strtolower($contextCategory)) {
                    return null;
                }

                return $this->calculateForCode(
                    strtoupper($contextProducts[0]['code']),
                    (int) $qm[1],
                    $lang
                );
            }

            // No "carton" word, but the message itself names an explicit product code AND a bare piece
            // quantity (e.g. "HIT-CUP-009 10000 pieces") — found this session that this fell all the way
            // through to a free-text LLM reply instead of a deterministic carton calculation, because
            // this branch previously only recognized a bare quantity via an EXISTING context product,
            // never a fresh explicit code named in the current message. The LLM's own improvised
            // response then told the customer to type an exact command syntax that didn't even parse
            // correctly when tried — this closes that gap at the source.
            if (preg_match('/\b([A-Z]{2,}-[A-Z0-9]+-\d+)\b/i', $msg, $codeMatch)) {
                $withoutCode = str_replace($codeMatch[1], '', $msg);

                if (preg_match('/(\d+)\s*(pcs|pieces|units|pax|orang)\b/i', $withoutCode, $qm)) {
                    return $this->calculateForCode(strtoupper($codeMatch[1]), (int) $qm[1], $lang);
                }
            }

            return null;
        }

        // ── Explicit product code + quantity or cartons ──
        if (preg_match('/\b([A-Z]{2,}-[A-Z0-9]+-\d+)\b/i', $msg, $codeMatch)) {

            $code = strtoupper($codeMatch[1]);
            $withoutCode = str_replace($codeMatch[1], '', $msg);

            if (preg_match('/(\d+)\s*(cartons?|ctns?|ctn|karton|箱)/i', $withoutCode, $cartonMatch)) {
                $product = $this->supabase->getProductByCode($code);
                if ($product) {
                    $cartons = (int) $cartonMatch[1];
                    $pcsPerCarton = (int) ($product['pcs_per_ctn'] ?? 0);
                    $stock = (int) ($product['stock_quantity'] ?? 0);
                    $totalPieces = $cartons * $pcsPerCarton;
                    // stock_quantity is stored in cartons (see CartService), so compare against cartons requested, not total pieces.
                    $enoughStock = $stock >= $cartons;

                    return [
                        'text' => match ($lang) {
                            'ms' => "{$cartons} karton {$product['name']} ({$code}) bersamaan {$totalPieces} unit.\n\n"
                                . ($enoughStock
                                    ? "Adakah anda mahu saya menambahkannya ke troli anda?"
                                    : "Maaf, stok tidak mencukupi untuk pesanan ini.\n\nAdakah anda mahu saya cadangkan produk alternatif?"),
                            'zh' => "{$cartons} 箱 {$product['name']}（{$code}）共 {$totalPieces} 件。\n\n"
                                . ($enoughStock
                                    ? "要我帮您加入购物车吗？"
                                    : "抱歉，库存不足以满足此订单。\n\n需要我推荐其他产品吗？"),
                            default =>
                                "{$cartons} carton(s) of {$product['name']} ({$code}) contain {$totalPieces} pcs.\n\n"
                                . ($enoughStock
                                    ? "We currently have sufficient stock.\n\nWould you like me to add them to your cart?"
                                    : "Unfortunately we don't have enough stock for this order right now.\n\nWould you like me to suggest an alternative product instead?"),
                        },
                        'resolved' => [
                            'code' => $code,
                            'qty' => $totalPieces,
                            'cartons' => $cartons,
                        ],
                        'out_of_stock' => !$enoughStock,
                        'product' => $product,
                    ];
                }
            }

            // Strip currency mentions first — a bare number after "RM" (e.g. "RM500") is a price, not a
            // piece count, but this regex's trailing unit-word group is optional so it would otherwise
            // match on the currency figure itself and misread it as a quantity.
            $withoutCodeNoCurrency = preg_replace('/\bRM\s*\d+(?:[.,]\d+)?\b/i', '', $withoutCode);
            if (preg_match('/(\d+)\s*(pcs|pieces|units|pax)?/i', $withoutCodeNoCurrency, $qtyMatch)) {
                return $this->calculateForCode($code, (int) $qtyMatch[1], $lang);
            }
        }

        // ── Previous product context ──
        $msgNoCurrency = preg_replace('/\bRM\s*\d+(?:[.,]\d+)?\b/i', '', $msg);
        if (
            preg_match('/(\d+)\s*(pcs|pieces|units|pax)?/i', $msgNoCurrency, $qm)
            && count($contextProducts) === 1
            && !empty($contextProducts[0]['code'])
        ) {
            return $this->calculateForCode(
                strtoupper($contextProducts[0]['code']),
                (int) $qm[1],
                $lang
            );
        }

        // ── Need clarification ──
        return [
            'text' => match ($lang) {
                'ms' =>
                    'Untuk kira jumlah karton, sila nyatakan kod produk (contoh: HIT-CUP-007) dan kuantiti (pcs) yang diperlukan.',
                'zh' =>
                    '要计算箱数，请提供产品代码（如 HIT-CUP-007）和所需数量（件）。',
                default =>
                    'To calculate cartons, please tell me the product (e.g. HIT-CUP-007) and how many pieces you need.',
            },
            'resolved' => null,
        ];
    }

    protected function calculateForCode(string $code, int $qty, string $lang): array
    {
        if ($qty <= 0) {
            return [
                'text' => match ($lang) {
                    'ms' => 'Sila nyatakan kuantiti yang sah (lebih daripada 0).',
                    'zh' => '请提供有效数量（大于 0）。',
                    default => 'Please provide a valid quantity (greater than 0).',
                },
                'resolved' => null,
            ];
        }

        $product = $this->supabase->getProductByCode($code);

        if (!$product) {
            return [
                'text' => match ($lang) {
                    'ms' => "Maaf, saya tidak jumpa produk dengan kod {$code}.",
                    'zh' => "抱歉，找不到产品代码 {$code}。",
                    default => "Sorry, I couldn't find a product with code {$code}.",
                },
                'resolved' => null,
            ];
        }

        $pcsPerCarton = (int) ($product['pcs_per_ctn'] ?? 0);

        if ($pcsPerCarton <= 0) {
            return [
                'text' => match ($lang) {
                    'ms' => "Maaf, maklumat kuantiti setiap karton untuk {$code} tiada dalam sistem.",
                    'zh' => "抱歉，系统中没有 {$code} 每箱数量的信息。",
                    default => "Sorry, carton quantity info isn't available for {$code} right now.",
                },
                'resolved' => null,
            ];
        }

        $cartons = $this->calculator->calculate($qty, $pcsPerCarton);
        $stock = (int) ($product['stock_quantity'] ?? 0);
        // stock_quantity is stored in cartons (see CartService), so compare against cartons needed, not pieces requested.
        $enoughStock = $stock >= $cartons;

        return [
            'text' => match ($lang) {
                'ms' => $enoughStock
                    ? "Untuk {$qty} unit {$product['name']} ({$code}), anda memerlukan {$cartons} karton.\n\nKami mempunyai stok yang mencukupi untuk pesanan ini.\n\nAdakah anda mahu saya menambahkannya ke troli anda?"
                    : "Untuk {$qty} unit {$product['name']} ({$code}), anda memerlukan {$cartons} karton.\n\nMaaf, stok tidak mencukupi untuk pesanan ini.\n\nAdakah anda mahu saya cadangkan produk alternatif?",
                'zh' => $enoughStock
                    ? "您需要 {$cartons} 箱 {$product['name']}（{$code}）。\n\n目前库存充足，可以满足您的订单。\n\n要我帮您加入购物车吗？"
                    : "您需要 {$cartons} 箱 {$product['name']}（{$code}）。\n\n抱歉，库存不足以满足此订单。\n\n需要我推荐其他产品吗？",
                default => $enoughStock
                    ? "For {$qty} pcs of {$product['name']} ({$code}), you'll need {$cartons} carton(s).\n\nWe currently have sufficient stock for this order.\n\nWould you like me to add it to your cart?"
                    : "For {$qty} pcs of {$product['name']} ({$code}), you'll need {$cartons} carton(s).\n\nUnfortunately we don't have enough stock for this order right now.\n\nWould you like me to suggest an alternative product instead?",
            },
            'resolved' => [
                'code' => $code,
                'qty' => $qty,
                'cartons' => $cartons,
            ],
            'out_of_stock' => !$enoughStock,
            'product' => $product,
        ];
    }
}