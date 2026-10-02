<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderManagerController extends Controller
{
    protected array $statuses = ['pending', 'processing', 'completed', 'cancelled'];

    // Completed and cancelled are terminal — once an order lands there, fulfillment is done and
    // nothing should silently reopen it. Only forward progress (and cancelling before completion)
    // is allowed.
    protected array $allowedTransitions = [
        'pending' => ['processing', 'cancelled'],
        'processing' => ['completed', 'cancelled'],
        'completed' => [],
        'cancelled' => [],
    ];

    public function index(Request $request)
    {
        $month = $request->input('month');
        $year = $request->input('year');

        $orders = Order::with('user', 'items.product')
            ->when($month, fn ($q) => $q->whereMonth('created_at', $month))
            ->when($year, fn ($q) => $q->whereYear('created_at', $year))
            ->latest()
            ->get();

        // Only years that actually have at least one order — keeps the filter grounded in real
        // data instead of an arbitrary range that mostly points at empty results.
        $availableYears = Order::selectRaw('DISTINCT EXTRACT(YEAR FROM created_at)::int as year')
            ->orderByDesc('year')
            ->pluck('year');

        return view('admin.orders.index', [
            'orders'             => $orders,
            'statuses'           => $this->statuses,
            'allowedTransitions' => $this->allowedTransitions,
            'availableYears'     => $availableYears,
            'selectedMonth'      => $month,
            'selectedYear'       => $year,
        ]);
    }

    public function updateStatus(Request $request, Order $order)
    {
        $validated = $request->validate([
            'status' => 'required|string|in:' . implode(',', $this->statuses),
        ]);

        $newStatus = $validated['status'];
        $message = DB::transaction(function () use ($order, $newStatus) {
            // Re-read under lock so duplicate cancellations cannot restore stock twice.
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($newStatus === $locked->status) {
                return null;
            }
            if (!in_array($newStatus, $this->allowedTransitions[$locked->status] ?? [], true)) {
                return "Cannot change order #HITPACK-{$locked->id} from " . ucfirst($locked->status) . " to " . ucfirst($newStatus) . ".";
            }

            if ($newStatus === 'cancelled') {
                $items = $locked->items()->orderBy('product_id')->get();
                $sales = DB::table('sales')->where('order_id', $locked->id)->lockForUpdate()->get();
                // Legacy orders lack reliable sales links; never guess which sales to reverse.
                $expected = $items->groupBy('product_id')->map(fn ($rows) => (int) $rows->sum('quantity'))->sortKeys()->all();
                $recorded = $sales->groupBy('product_id')->map(fn ($rows) => (int) $rows->sum('quantity'))->sortKeys()->all();
                if (empty($expected) || $expected !== $recorded) {
                    return 'This order needs manual reconciliation before cancellation: its sales records are not fully linked. No stock or sales were changed.';
                }
                foreach ($expected as $productId => $quantity) {
                    DB::table('products')->where('id', $productId)->increment('stock_quantity', $quantity);
                }
                DB::table('sales')->where('order_id', $locked->id)->delete();
            }

            $locked->update(['status' => $newStatus]);
            return null;
        });

        if ($message !== null) {

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 409);
            }

            return back()->with('error', $message);
        }

        return back()->with('success', "Order #HITPACK-{$order->id} updated to {$newStatus}.");
    }
}
