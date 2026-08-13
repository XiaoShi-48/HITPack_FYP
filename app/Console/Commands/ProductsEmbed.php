<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\Product;
use App\Services\EmbeddingService;
use Illuminate\Support\Facades\DB;

class ProductsEmbed extends Command
{
    protected $signature = 'products:embed {--force : Re-generate all embeddings}';
    protected $description = 'Generate or re-generate product embeddings';

    public function handle(EmbeddingService $embedder)
    {
        $products = Product::query()
            ->when(!$this->option('force'), fn ($q) => $q->whereNull('embedding'))
            ->get();

        foreach ($products as $product) {
            $text = "{$product->name} {$product->category} {$product->description}";

            if (empty(trim($text))) {
                $this->warn("Skipping {$product->code}");
                continue;
            }

            $embedding = $embedder->embed($text);

            DB::statement(
                'UPDATE products SET embedding = ?::vector WHERE id = ?',
                ['[' . implode(',', $embedding) . ']', $product->id]
            );

            $this->info("Embedded: {$product->code}");
        }

        $this->info('Embedding completed.');
    }
}