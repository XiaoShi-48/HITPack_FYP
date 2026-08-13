<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use App\Models\Order;

class AccountController extends Controller
{
    // Display the consumer's profile page.
    public function edit()
    {
        // Fetch the currently logged-in user profile attributes
        $user = Auth::user();
        
        return view('profile.index', compact('user'));
    }

    // Display the consumer's order history page.
    public function orderHistory()
    {
        $orders = Order::where('user_id', Auth::id())
            ->with('items.product')
            ->latest()
            ->get();

        return view('orders.index', compact('orders'));
    }

    public function update(Request $request)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'name'          => ['required', 'string', 'max:255'],
            'email'         => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'home_address'  => ['nullable', 'string', 'max:500'],
            'phone'         => ['nullable', 'string', 'max:20'],
        ]);

        $user->update($validated);

        // If the user landed here after checkout blocked them for an incomplete profile,
        // send them back to checkout instead of leaving them stranded on the profile page.
        if ($redirect = session()->pull('post_profile_redirect')) {
            return redirect($redirect)->with('success', 'Profile updated successfully.');
        }

        return back()->with('success', 'Profile updated successfully.');
    }
}