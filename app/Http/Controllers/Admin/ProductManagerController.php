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
        // 1. Validate submitted product fields.
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'category' => 'required|string',
            'description' => 'nullable|string|max:2000',
            'price' => 'required|numeric|min:0',
            'pcs_per_ctn' => 'required|integer|min:1',
            'stock_quantity' => 'required|integer|min:0',
            'image' => 'nullable|image|max:2048',
        ]);

        // 2. Map category to its code prefix.
        $categoryPrefixes = [
            'Cups' => 'CUP',
            'Containers' => 'CTR',
            'Utensils' => 'UTS',
            'Carry Bags' => 'CB',
            'Trays' => 'TR'
        ];
        $prefix = $categoryPrefixes[$validated['category']] ?? 'PRD';

        // 3. Find the highest existing suffix for this prefix, not a row count,
        // so a deleted product can't cause the next code to collide.
        $lastNumber = Product::where('code', 'like', "HIT-{$prefix}-%")
            ->get()
            ->map(fn ($p) => (int) substr($p->code, strrpos($p->code, '-') + 1))
            ->max() ?? 0;

        // 4. Generate the next sequential code, e.g. HIT-CUP-004.
        $code = 'HIT-' . $prefix . '-' . str_pad($lastNumber + 1, 3, '0', STR_PAD_LEFT);
        $validated['code'] = $code;

        // 5. Upload image to Supabase Storage if provided.
        if ($request->hasFile('image')) {
            $filename = "{$code}." . $request->file('image')->getClientOriginalExtension();
            Storage::disk('supabase')->put($filename, file_get_contents($request->file('image')));
            $validated['image'] = "https://cmhttwvlswgwfzmfsonp.supabase.co/storage/v1/object/public/products/{$filename}";
        }

        // 6. Generate slug and create the product.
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