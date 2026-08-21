<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\Request;

class OrderManagerController extends Controller
{
    protected array $statuses = ['pending', 'processing', 'completed', 'cancelled'];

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
            'orders'         => $orders,
            'statuses'       => $this->statuses,
            'availableYears' => $availableYears,
            'selectedMonth'  => $month,
            'selectedYear'   => $year,
        ]);
    }

    public function updateStatus(Request $request, Order $order)
    {
        $validated = $request->validate([
            'status' => 'required|string|in:' . implode(',', $this->statuses),
        ]);

        $order->update($validated);

        return back()->with('success', "Order #HITPACK-{$order->id} updated to {$validated['status']}.");
    }
}
