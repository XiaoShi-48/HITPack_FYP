<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Sales;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index()
    {
        $productsCount = Product::count();
        $categoryCount = Product::distinct('category')->count('category');

        $lowStockThreshold = Setting::get('low_stock_threshold', 3);
        $lowStockCount = Product::where('stock_quantity', '<', $lowStockThreshold)->count();

        $totalRevenue  = Sales::sum('total_price');
        $totalOrders = Sales::distinct('id')->count();
        $orderQuantity = Sales::sum('quantity') ?? 0;

        //Chart data
        $inventoryData = Product::select('category', DB::raw('SUM(stock_quantity) as total'))
            ->groupBy('category')
            ->get();

        $salesByCategory = DB::table('sales')
            ->join('products', 'sales.product_id', '=', 'products.id')
            ->select('products.category', DB::raw('SUM(sales.total_price) as revenue'))
            ->groupBy('products.category')
            ->get();

        $monthlySales = Sales::select(
                DB::raw("TO_CHAR(created_at, 'Mon') as month"),
                DB::raw('SUM(total_price) as total')
            )
            ->groupBy(DB::raw("TO_CHAR(created_at, 'Mon')"))
            ->orderByRaw('MIN(created_at)')
            ->get();

        return view('admin.dashboard', [
            'productsCount' => $productsCount,
            'categoryCount' => $categoryCount,
            'lowStockCount' => $lowStockCount,
            
            //Sales metrics
            'totalRevenue'  => $totalRevenue,
            'totalOrders'   => $totalOrders,
            'orderQuantity' => $orderQuantity,

            //Chart arrays
            'invLabels'     => $inventoryData->pluck('category'),
            'invValues'     => $inventoryData->pluck('total'),
            'catLabels'     => $salesByCategory->pluck('category'),
            'catValues'     => $salesByCategory->pluck('revenue'),
            'monthLabels'   => $monthlySales->pluck('month'),
            'monthValues'   => $monthlySales->pluck('total'),
        ]);
    }
}