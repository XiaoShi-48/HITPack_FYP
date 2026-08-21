<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Sales;

// Demo-only naive forecast (most recent month's top performer carried forward) on top of
// the REAL product catalog. Past months are SYNTHETIC order volume, since real sales history
// (~12 rows, all from the developer's own test checkouts) is too thin on its own to produce a
// convincing trend. The CURRENT month adds real cartons actually sold today on top of that same
// synthetic baseline, so a genuine purchase visibly moves the number and the trend percentage
// without real order volume alone looking too sparse to read as a populated forecast.
// Synthetic portion is seeded by today's date, so it stays stable across page loads within the
// same day — only the real-sales portion (and a new day) changes the total.
class ForecastController extends Controller
{
    public function index()
    {
        mt_srand((int) date('Ymd'));

        $months = $this->recentMonths();
        $latestMonth = end($months);
        // Explicit order matters here — without it, Postgres doesn't guarantee the same row order
        // across repeated queries, which would shift which mt_rand() draw lands on which product
        // even with an identical date-based seed, breaking the "stable within a day" guarantee.
        $products = Product::query()->select('id', 'name', 'category')->orderBy('id')->get();

        if ($products->isEmpty()) {
            return view('admin.forecast', [
                'products' => collect(), 'categories' => collect(), 'months' => $months,
                'totalOrders' => Sales::distinct('id')->count(),
            ]);
        }

        // Real cartons sold THIS calendar month, per product — the live portion of the current
        // month's figure, so an actual purchase today is reflected immediately.
        $realThisMonth = Sales::query()
            ->whereYear('created_at', now()->year)
            ->whereMonth('created_at', now()->month)
            ->selectRaw('product_id, SUM(quantity) as cartons')
            ->groupBy('product_id')
            ->pluck('cartons', 'product_id');

        $productSales = [];
        $categorySales = [];

        // Baselines are CARTONS sold (HITPack sells by the carton, not loose pieces — e.g. "1 Carton
        // (500 pcs)"), scaled to a plausible small-B2B monthly order volume per product, not raw units.
        foreach ($months as $month) {
            foreach ($products as $product) {
                $baseline = match ($product->category) {
                    'Cups' => 18,
                    'Containers' => 14,
                    'Carry Bags' => 9,
                    'Trays' => 5,
                    'Utensils' => 6,
                    default => 7,
                };
                $qty = max(0, $baseline + mt_rand(-4, 8));

                if ($month === $latestMonth) {
                    $qty += (int) ($realThisMonth[$product->id] ?? 0);
                }

                $productSales[$product->id]['name'] = $product->name;
                $productSales[$product->id]['category'] = $product->category;
                $productSales[$product->id][$month] = $qty;

                $categorySales[$product->category][$month] = ($categorySales[$product->category][$month] ?? 0) + $qty;
            }
        }

        $prevMonth = $months[count($months) - 2] ?? $latestMonth;

        $topProducts = collect($productSales)
            ->sortByDesc(fn ($row) => $row[$latestMonth])
            ->take(5)
            ->map(fn ($row) => [...$row, 'trend' => $this->trendPercent($row[$prevMonth], $row[$latestMonth])])
            ->values();

        $topCategories = collect($categorySales)
            ->map(fn ($row, $cat) => ['category' => $cat, ...$row])
            ->sortByDesc(fn ($row) => $row[$latestMonth])
            ->map(fn ($row) => [...$row, 'trend' => $this->trendPercent($row[$prevMonth], $row[$latestMonth])])
            ->values();

        return view('admin.forecast', [
            'products' => $topProducts,
            'categories' => $topCategories,
            'months' => $months,
            'totalOrders' => Sales::distinct('id')->count(),
        ]);
    }

    // The 4 months ending with the CURRENT month, computed fresh each request — so the page always
    // reads correctly whenever it's actually viewed (e.g. "...— September" in September), instead of
    // a hardcoded month name going stale the moment the calendar moves past it.
    protected function recentMonths(): array
    {
        return [
            now()->subMonths(3)->format('F'),
            now()->subMonths(2)->format('F'),
            now()->subMonth()->format('F'),
            now()->format('F'),
        ];
    }

    // Percent change from the prior to the latest simulated month, for the small trend indicator
    // next to each prediction (e.g. "+8% vs. July").
    protected function trendPercent(int $prev, int $latest): float
    {
        if ($prev <= 0) {
            return 0.0;
        }

        return round((($latest - $prev) / $prev) * 100, 1);
    }
}
