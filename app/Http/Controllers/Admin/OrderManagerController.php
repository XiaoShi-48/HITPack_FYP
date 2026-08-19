<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\Request;

class OrderManagerController extends Controller
{
    protected array $statuses = ['pending', 'processing', 'completed', 'cancelled'];

    public function index()
    {
        $orders = Order::with('user', 'items.product')
            ->latest()
            ->get();

        return view('admin.orders.index', [
            'orders'   => $orders,
            'statuses' => $this->statuses,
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
