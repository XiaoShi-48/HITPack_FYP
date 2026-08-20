<?php

namespace App\Console\Commands;

use App\Models\Product;
use Illuminate\Console\Command;

// Report/demo artifact only — generates synthetic order volume on top of the REAL product
// catalog to demonstrate a naive (last-period-repeats) forecast, since real order history
// (~10 orders) is too thin to forecast from meaningfully. Never writes to the database.
class DemoSalesForecast extends Command
{
    protected $signature = 'demo:sales-forecast';
    protected $description = 'Demonstrate a simple best-seller forecast using synthetic order volume on the real product catalog';

    protected array $months = ['June', 'July', 'August'];

    public function handle()
    {
        $products = Product::query()->select('id', 'name', 'category')->get();

        if ($products->isEmpty()) {
            $this->error('No products found — cannot build a demo forecast.');
            return;
        }

        $this->warn('DEMO ONLY: order quantities below are synthetic (randomly generated), not real sales data. Product catalog is real.');
        $this->newLine();

        // product_id => [month => qty]
        $productSales = [];
        // category => [month => qty]
        $categorySales = [];

        foreach ($this->months as $month) {
            foreach ($products as $product) {
                // Loosely weight by category so the pattern looks plausible rather than pure noise.
                $baseline = match ($product->category) {
                    'Cups' => 180,
                    'Containers' => 140,
                    'Carry Bags' => 90,
                    'Trays' => 50,
                    'Utensils' => 60,
                    default => 70,
                };
                $qty = max(0, $baseline + random_int(-40, 60));

                $productSales[$product->id]['name'] = $product->name;
                $productSales[$product->id]['category'] = $product->category;
                $productSales[$product->id][$month] = $qty;

                $categorySales[$product->category][$month] = ($categorySales[$product->category][$month] ?? 0) + $qty;
            }
        }

        $latestMonth = end($this->months);

        // --- Forecast 1: best-selling product ---
        $topProduct = collect($productSales)->sortByDesc(fn ($row) => $row[$latestMonth])->first();
        $this->info("Forecast 1 — Predicted best-selling product for next month:");
        $this->line("  {$topProduct['name']} ({$topProduct['category']}) — {$topProduct[$latestMonth]} units sold in {$latestMonth}");
        $this->newLine();

        $productRows = collect($productSales)->sortByDesc(fn ($row) => $row[$latestMonth])->take(5)->map(fn ($row) => [
            $row['name'], $row['category'], ...array_map(fn ($m) => $row[$m], $this->months),
        ]);
        $this->table(['Product', 'Category', ...$this->months], $productRows);

        // --- Forecast 2: best-selling category ---
        $topCategory = collect($categorySales)->sortByDesc(fn ($row) => $row[$latestMonth])->keys()->first();
        $topCategoryQty = $categorySales[$topCategory][$latestMonth];
        $this->info("Forecast 2 — Predicted best-selling category for next month:");
        $this->line("  {$topCategory} — {$topCategoryQty} units sold in {$latestMonth}");
        $this->newLine();

        $categoryRows = collect($categorySales)->sortByDesc(fn ($row) => $row[$latestMonth])->map(fn ($row, $cat) => [
            $cat, ...array_map(fn ($m) => $row[$m], $this->months),
        ])->values();
        $this->table(['Category', ...$this->months], $categoryRows);

        $this->newLine();
        $this->comment('Forecast method: naive (most recent month\'s top performer carried forward). No ML model used.');
    }
}
