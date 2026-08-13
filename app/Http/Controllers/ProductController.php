<?php

namespace App\Http\Controllers;

use App\Services\SupabaseService;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Illuminate\Support\Facades\Cache;
use App\Models\Setting;

class ProductController extends Controller
{
    public function __construct(protected SupabaseService $supabase) {}

    public function index(Request $request): View
    {
        $filters = $request->only(['q', 'category', 'price_min', 'price_max', 'sort']);
        $page    = (int) $request->input('page', 1);
        $limit   = (int) $request->input('limit', 15);
        $query   = $request->input('q');

        if (!empty($query)) {
            // semantic search — no caching since query varies constantly
            $products   = collect($this->supabase->semanticSearch($query, $limit, $page))->values();
            $totalPages = 1; // optionally compute count separately
        } else {
            $cacheKey   = 'products_' . md5(serialize($filters) . $page . $limit);
            $countKey   = 'products_count_' . md5(serialize($filters));

            $products   = collect(Cache::remember($cacheKey, 300, fn() =>
                $this->supabase->getProducts($limit, $filters, $page)
            ))->values();

            $totalCount = Cache::remember($countKey, 300, fn() =>
                $this->supabase->getProductsCount($filters)
            );

            $totalPages = (int) ceil($totalCount / $limit);
        }

        $countFilters   = collect($filters)->except('category')->toArray();
        $categoryCounts = $this->supabase->getCategoryCounts($countFilters);
        $lowStockThreshold = Setting::get('low_stock_threshold', 3);
        
        return view('products.index', [
            'products'       => $products,
            'page'           => $page,
            'totalPages'     => $totalPages,
            'categoryCounts' => $categoryCounts,
            'lowStockThreshold' => $lowStockThreshold,
        ]);
    }

    public function show(string $id): View
    {
        $product = $this->supabase->getProductBySlug($id);

        if (!$product) {
            abort(404);
        }

        return view('products.show', compact('product'));
    }
}