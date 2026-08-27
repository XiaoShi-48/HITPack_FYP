<?php

namespace App\Services\Chat;

use App\Services\SupabaseService;

// Finds an in-stock alternative in the same category, preferring the same size before falling back to a different one.
class AlternativeProductFinder
{
    public function __construct(protected SupabaseService $supabase) {}

    /**
     * @return array{products: array, same_size: bool}|null
     */
    public function find(string $excludeCode, string $category): ?array
    {
        $original = $this->supabase->getProductByCode(strtoupper($excludeCode));
        $targetSize = $original ? $this->extractSizeMl($original['name'] ?? '') : null;

        // Match cup-vs-lid/tray subtype so a lid never gets suggested as an "alternative" to an actual cup, or vice versa.
        $originalIsAccessory = $original
            ? (bool) preg_match('/\b(lid|tray|cover)\b/i', $original['name'] ?? '')
            : null;

        $candidates = $this->supabase->getProducts(50, ['category' => [$category]]);

        $inStock = array_values(array_filter($candidates, function ($p) use ($excludeCode, $originalIsAccessory) {
            if (strtoupper($p['code'] ?? '') === strtoupper($excludeCode)) {
                return false;
            }

            if ((int) ($p['stock_quantity'] ?? 0) <= 0) {
                return false;
            }

            if ($originalIsAccessory !== null) {
                $isAccessory = (bool) preg_match('/\b(lid|tray|cover)\b/i', $p['name'] ?? '');
                if ($isAccessory !== $originalIsAccessory) {
                    return false;
                }
            }

            return true;
        }));

        if (empty($inStock)) {
            return null;
        }

        if ($targetSize !== null) {
            $sameSize = array_values(array_filter(
                $inStock,
                fn ($p) => $this->extractSizeMl($p['name'] ?? '') === $targetSize
            ));

            if (!empty($sameSize)) {
                return ['products' => array_slice($sameSize, 0, 3), 'same_size' => true];
            }
        }

        return ['products' => array_slice($inStock, 0, 3), 'same_size' => false];
    }

    // Normalizes oz/ml found in a name to ml, so two different-unit names can be compared.
    protected function extractSizeMl(string $name): ?int
    {
        $name = strtolower($name);

        if (preg_match('/(\d+)\s*ml\b/i', $name, $m)) {
            return (int) $m[1];
        }

        if (preg_match('/(\d+)\s*oz\b/i', $name, $m)) {
            return (int) $m[1] * 30;
        }

        return null;
    }
}
