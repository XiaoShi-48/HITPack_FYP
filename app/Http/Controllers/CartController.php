<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\Order;
use App\Services\CartService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CartController extends Controller
{
    public function __construct(protected CartService $cartService) {}

    // Extracts a 5-digit Malaysian postcode from the address, if present.
    protected function extractPostcode(?string $address): ?string
    {
        if ($address === null) {
            return null;
        }

        return preg_match('/\b(\d{5})\b/', $address, $m) ? $m[1] : null;
    }

    // East Malaysia postcode prefixes: Labuan 87xxx, Sabah 88xxx-91xxx, Sarawak 93xxx-98xxx.
    protected function isEastMalaysiaPostcode(string $postcode): bool
    {
        $prefix = (int) substr($postcode, 0, 2);

        return ($prefix >= 87 && $prefix <= 91) || ($prefix >= 93 && $prefix <= 98);
    }

    // Prefers the postcode (structured, reliable) over the state-name keyword match (free text, easy
    // to omit) — falls back to the keyword match only when no postcode could be found at all. Keeps
    // the same East Malaysia definition the chat AI states to customers (RuleResponder), so checkout
    // actually charges what the AI promises instead of a flat rate regardless of region.
    protected function deliveryChargeFor(?string $address): float
    {
        $postcode = $this->extractPostcode($address);

        $isEastMalaysia = $postcode !== null
            ? $this->isEastMalaysiaPostcode($postcode)
            : ($address !== null && (bool) preg_match('/\b(sabah|sarawak|labuan)\b/i', $address));

        return $isEastMalaysia ? 20.00 : 10.00;
    }

    // True if the address contains enough information (a postcode, or a named state/territory) to
    // reliably determine the delivery region — gates checkout the same way hasCompleteProfile() does,
    // so a vague address (e.g. no postcode, no state name) doesn't silently default to the wrong,
    // cheaper delivery fee instead of asking the customer to be more specific.
    protected function hasDeterminableRegion(?string $address): bool
    {
        return $this->extractPostcode($address) !== null
            || ($address !== null && (bool) preg_match('/\b(sabah|sarawak|labuan)\b/i', $address));
    }

    // Display the authenticated user's cart data.
    public function index()
    {
        // Fetch all cart items belonging to the user, eager loading the related product data
        $cartItems = CartItem::where('user_id', Auth::id())
            ->with('product')
            ->get();

        return view('cart', compact('cartItems'));
    }

    // Accepts either `id` (legacy product-page posts) or `code` (chat widget posts, since that's what the AI resolves against); `quantity` is cartons.
    public function add(Request $request)
    {
        $userId = Auth::id();
        $cartons = max(1, (int) $request->input('cartons', $request->input('quantity', 1)));

        $result = $request->filled('code')
            ? $this->cartService->addByCode($userId, (string) $request->input('code'), $cartons)
            : $this->cartService->addById($userId, (int) $request->input('id'), $cartons);

        return $this->respondToCartResult($request, $result);
    }

    protected function respondToCartResult(Request $request, array $result)
    {
        $name = $result['product']->name ?? ($request->input('name') ?: 'Item');

        $message = match ($result['status']) {
            'success' => $name . ' added to cart.',
            'out_of_stock' => 'Not enough stock for ' . $name . '.',
            default => 'Product not found.',
        };

        if ($request->wantsJson()) {
            return response()->json([
                'success' => $result['status'] === 'success',
                'status'  => $result['status'],
                'message' => $message,
            ], $result['status'] === 'success' ? 200 : 422);
        }

        return $result['status'] === 'success'
            ? back()->with('success', $message)
            : back()->with('error', $message);
    }

    // Update item quantity from the shopping cart page inputs.
    public function update(Request $request)
    {
        $id  = $request->input('id'); // The primary ID of the cart_items row
        $qty = max(1, (int) $request->input('quantity'));

        // Ensure the item belongs to the logged-in user before letting them update it
        $cartItem = CartItem::where('id', $id)
            ->where('user_id', Auth::id())
            ->first();

        if ($cartItem) {
            $cartItem->update(['quantity' => $qty]);
        }

        return back();
    }

    // Remove a specific product row out of the user's cart.
    public function remove(Request $request)
    {
        $id = $request->input('id'); // The primary ID of the cart_items row

        $cartItem = CartItem::where('id', $id)
            ->where('user_id', Auth::id())
            ->first();

        if ($cartItem) {
            $cartItem->delete();
        }

        return back()->with('success', 'Item removed from cart.');
    }

    // Empty the entire cart for the authenticated user.
    public function clear()
    {
        CartItem::where('user_id', Auth::id())->delete();

        return back()->with('success', 'Cart cleared.');
    }

    // convert the cart items into an order and clear the cart after successful checkout
    public function checkout()
    {
        $user = Auth::user();

        if (!$user->hasCompleteProfile()) {
            session(['post_profile_redirect' => route('checkout.review')]);

            return redirect()->route('profile.edit')
                ->with('error', 'Please complete your delivery address and phone number before checking out.');
        }

        if (!$this->hasDeterminableRegion($user->home_address)) {
            session(['post_profile_redirect' => route('checkout.review')]);

            return redirect()->route('profile.edit')
                ->with('error', 'Please include your postcode in your delivery address so we can calculate the correct delivery fee.');
        }

        $cartItems = CartItem::where('user_id', $user->id)
            ->with('product')
            ->get();

        if ($cartItems->isEmpty()) {
            return back()->with('error', 'Your cart is empty.');
        }

        foreach ($cartItems as $item){
            if (!$item->product){
                return back()->with('error', 'A product no longer exists.');
            }

            if ($item->quantity > $item->product->stock_quantity){
                return back()->with('error', 'Not enough stock for ' . $item->product->name);
            }
        }

        DB::transaction(function () use ($cartItems, $user) {
            foreach ($cartItems as $item) {
                $product = Product::lockForUpdate()->find($item->product_id);
                if ($item->quantity > $product->stock_quantity) {
                    throw new \Exception('Not enough stock for ' . $product->name);
                }
            }

            $subtotal = $cartItems->sum(fn($item) => $item->product->price * $item->quantity);
            $tax = $subtotal * 0.08;
            $deliveryCharge = $this->deliveryChargeFor($user->home_address);
            $total = $subtotal + $tax + $deliveryCharge;

            $order = Order::create([
                'user_id'  => Auth::id(),
                'status'   => 'pending',
                'subtotal' => $subtotal,
                'tax'      => $tax,
                'total'    => $total,
            ]);

            $orderItems = $cartItems->map(fn($item) => [
                'order_id'   => $order->id,
                'product_id' => $item->product_id,
                'quantity'   => $item->quantity,
                'price'      => $item->product->price,
                'created_at' => now(),
                'updated_at' => now(),
            ])->toArray();

            // Create order items in bulk and decrement stock quantities for each product
            DB::table('order_items')->insert($orderItems);
            foreach ($cartItems as $item) {
                $item->product->decrement('stock_quantity', $item->quantity);
            }

            // Record each line item as a sale, one row per product, so admin dashboard analytics
            // (DashboardController) reflect real checkouts instead of only the seeded demo rows.
            $salesRecords = $cartItems->map(fn($item) => [
                'order_id'    => $order->id,
                'user_id'     => Auth::id(),
                'product_id'  => $item->product_id,
                'quantity'    => $item->quantity,
                'total_price' => $item->product->price * $item->quantity,
                'created_at'  => now(),
                'updated_at'  => now(),
            ])->toArray();

            DB::table('sales')->insert($salesRecords);

            // Clear the cart after successful order creation
            CartItem::where('user_id', Auth::id())->delete();
        });

        return redirect()->route('orders.index')->with('payment_success', true);
    }

    // gateway for checkout process, creating an order and clearing the cart.
    public function checkoutReview()
    {
        $user = Auth::user();

        // System checks consumer profile
        if (!$user->hasCompleteProfile()) {
            session(['post_profile_redirect' => route('checkout.review')]);

            return redirect()->route('profile.edit')
                ->with('error', 'Please complete your delivery address and phone number before checking out.');
        }

        if (!$this->hasDeterminableRegion($user->home_address)) {
            session(['post_profile_redirect' => route('checkout.review')]);

            return redirect()->route('profile.edit')
                ->with('error', 'Please include your postcode in your delivery address so we can calculate the correct delivery fee.');
        }

        $cartItems = CartItem::where('user_id', $user->id)->with('product')->get();

        if ($cartItems->isEmpty()) {
            return redirect()->route('cart.index')->with('error', 'Your cart is empty.');
        }

        // Calculate total order amount and delivery charges
        $subtotal = $cartItems->sum(fn($item) => $item->product->price * $item->quantity);
        $tax      = $subtotal * 0.08;
        $deliveryCharge = $this->deliveryChargeFor($user->home_address);
        $total    = $subtotal + $tax + $deliveryCharge;

        return view('checkout-review', compact('cartItems', 'subtotal', 'tax', 'deliveryCharge', 'total'));
    }
}
