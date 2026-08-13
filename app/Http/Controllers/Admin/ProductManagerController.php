<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProductManagerController extends Controller
{
    public function index(Request $request)
    {
        $sort = $request->get('sort', 'name');
        $direction = $request->get('direction', 'asc');

        $allowedSorts = ['name', 'category', 'price'];
        if (!in_array($sort, $allowedSorts)) {
            $sort = 'name';
        }

        $products = Product::orderBy($sort, $direction)->get();
        $lowStockThreshold = Setting::get('low_stock_threshold', 3);

        return view('admin.products.index', compact('products', 'lowStockThreshold'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'category' => 'required|string',
            'description' => 'nullable|string|max:2000',
            'price' => 'required|numeric|min:0',
            'pcs_per_ctn' => 'required|integer|min:1',
            'stock_quantity' => 'required|integer|min:0',
            'image' => 'nullable|image|max:2048',
        ]);

        $categoryPrefixes = [
            'Cups' => 'CUP',
            'Containers' => 'CTR',
            'Utensils' => 'UTS',
            'Carry Bags' => 'CB',
            'Trays' => 'TR'
        ];

        $prefix = $categoryPrefixes[$validated['category']] ?? 'PRD';

        // Scoped to this category's own prefix, and based on the highest existing suffix
        // rather than a raw row count — a global count numbered every new product off the
        // total catalog size instead of its own category, and a count also breaks once any
        // product in the category has ever been deleted (the next code could collide with
        // one that still exists).
        $lastNumber = Product::where('code', 'like', "HIT-{$prefix}-%")
            ->get()
            ->map(fn ($p) => (int) substr($p->code, strrpos($p->code, '-') + 1))
            ->max() ?? 0;

        $code = 'HIT-' . $prefix . '-' . str_pad($lastNumber + 1, 3, '0', STR_PAD_LEFT);
        $validated['code'] = $code;

        if ($request->hasFile('image')) {
            $filename = "{$code}." . $request->file('image')->getClientOriginalExtension();
            Storage::disk('supabase')->put($filename, file_get_contents($request->file('image')));
            $validated['image'] = "https://cmhttwvlswgwfzmfsonp.supabase.co/storage/v1/object/public/products/{$filename}";
        }

        $validated['slug'] = Str::slug($validated['name']);
        Product::create($validated);

        return redirect()->route('admin.products.index')->with('success', 'Product added.');
    }

    public function update(Request $request, string $id)
    {
        $product = Product::findOrFail($id);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'price' => 'required|numeric|min:0',
            'pcs_per_ctn' => 'required|integer|min:1',
            'stock_quantity' => 'required|integer|min:0',
            'image' => 'nullable|image|max:2048',
        ]);

        if ($request->hasFile('image')) {
            if ($product->image) {
                Storage::disk('supabase')->delete($product->image);
            }
            $validated['image'] = $request->file('image')->store('', 'supabase');
        }

        $product->update($validated);

        return redirect()->route('admin.products.index')->with('success', 'Product updated.');
    }

    public function destroy(string $id)
    {
        $product = Product::findOrFail($id);

        if ($product->image) {
            Storage::disk('supabase')->delete($product->image);
        }

        $product->delete();

        return redirect()->route('admin.products.index')->with('success', 'Product deleted.');
    }
}