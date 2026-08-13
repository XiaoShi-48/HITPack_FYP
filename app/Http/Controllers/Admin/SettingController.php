<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Setting;

class SettingController extends Controller
{
    public function edit()
    {
        $lowStockThreshold = Setting::get('low_stock_threshold', 3);
        return view('admin.settings', compact('lowStockThreshold'));
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'low_stock_threshold' => 'required|integer|min:0',
        ]);

        Setting::set('low_stock_threshold', $validated['low_stock_threshold']);

        return redirect()->back()->with('success', 'Settings updated.');
    }
}