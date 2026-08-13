<?php

namespace App\Services;

use App\Models\CartItem;
use App\Models\Product;

/**
 * Single place that actually mutates the cart. Both CartController (web/UI)
 * and the chat purchase flow (PurchaseResponder) go through this, so stock
 * checks and increment logic can't drift between the two entry points.
 */
class CartService
{
    /**
     * @return array{
     *     status: 'success'|'not_found'|'out_of_stock',
     *     product: ?Product,
     *     cartons: int,
     *     available_stock: int
     * }
     */
    public function addByCode(int $userId, string $code, int $cartons = 1): array
    {
        $cartons = max(1, $cartons);

        // Look up locally via Eloquent (matching addById()) rather than SupabaseService, which returns a plain array that doesn't satisfy addToCart()'s Product type hint.
        $product = Product::where('code', $code)->first();

        if (!$product) {
            return [
                'status' => 'not_found',
                'product' => null,
                'cartons' => $cartons,
                'available_stock' => 0,
            ];
        }

        return $this->addToCart($userId, $product, $cartons);
    }

    /**
     * @return array{
     *     status: 'success'|'not_found'|'out_of_stock',
     *     product: ?Product,
     *     cartons: int,
     *     available_stock: int
     * }
     */
    public function addById(int $userId, int $productId, int $cartons): array
    {
        $cartons = max(1, $cartons);

        $product = Product::find($productId);

        if (!$product) {
            return [
                'status' => 'not_found',
                'product' => null,
                'cartons' => $cartons,
                'available_stock' => 0,
            ];
        }

        return $this->addToCart($userId, $product, $cartons);
    }

    protected function addToCart(int $userId, Product $product, int $cartons): array
    {
        $pcsPerCarton = max(1, (int) ($product->pcs_per_ctn ?? $product->pcs_per_carton ?? 1));

        $existing = CartItem::where('user_id', $userId)
            ->where('product_id', $product->id)
            ->first();

        $currentCartons = $existing->quantity ?? 0;

        // stock_quantity already stores cartons
        $totalStockCartons = (int) $product->stock_quantity;

        $availableCartons = max(
            0,
            $totalStockCartons - $currentCartons
        );

        if (($currentCartons + $cartons) > $totalStockCartons) {

            return [
                'status' => 'out_of_stock',
                'product' => $product,
                'cartons' => $cartons,
                'available_stock' => $availableCartons,
                'available_pcs' => $availableCartons * $pcsPerCarton,
            ];
        }

        if ($existing) {
            $existing->increment('quantity', $cartons);
        } else {
            CartItem::create([
                'user_id'    => $userId,
                'product_id' => $product->id,
                'quantity'   => $cartons,
            ]);
        }

        return [
            'status' => 'success',
            'product' => $product,
            'cartons' => $cartons,
            'available_stock' => $availableCartons - $cartons,
        ];
    }
}