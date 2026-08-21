<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\Request;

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
        $allowedNext = $this->allowedTransitions[$order->status] ?? [];

        if ($newStatus !== $order->status && !in_array($newStatus, $allowedNext, true)) {
            $message = "Cannot change order #HITPACK-{$order->id} from " . ucfirst($order->status) . " to " . ucfirst($newStatus) . ".";

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 409);
            }

            return back()->with('error', $message);
        }

        $order->update($validated);

        return back()->with('success', "Order #HITPACK-{$order->id} updated to {$newStatus}.");
    }
}
