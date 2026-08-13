<?php

namespace App\Observers;

use App\Models\Product;
use App\Services\EmbeddingService;
use Illuminate\Support\Facades\DB;

class ProductObserver
{
    public function created(Product $product): void
    {
        logger("Created: ".$product->code);
        $this->embed($product);
    }

    public function updated(Product $product): void
    {
        if ($product->wasChanged(['name', 'category', 'description'])) {
            $this->embed($product);
        }
    }

    protected function embed(Product $product): void
    {
        $text = "{$product->name} {$product->category} {$product->description}";

        if (empty(trim($text))) {
            logger('Empty text for embedding');
            return;
        }

        try {
            $embedding = app(EmbeddingService::class)->embed($text);

            if (count($embedding) !== 1536) {
                throw new \RuntimeException(
                    'Embedding dimension mismatch: ' . count($embedding)
                );
            }

            logger('Embedding generated', [
                'product' => $product->code,
                'count' => count($embedding),
            ]);

            DB::statement(
                'UPDATE products SET embedding = ?::vector WHERE id = ?',
                ['[' . implode(',', $embedding) . ']', $product->id]
            );

            logger('Embedding saved', [
                'product' => $product->code,
            ]);

        } catch (\Throwable $e) {
            logger()->error('Embedding failed', [
                'product' => $product->code,
                'message' => $e->getMessage(),
            ]);
        }
    }
}