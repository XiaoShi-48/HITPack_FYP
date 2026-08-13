<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SupabaseService
{
    protected string $url;
    protected string $anonKey;
    protected string $serviceKey;

    public function __construct(protected EmbeddingService $embedder)
    {
        $this->url        = rtrim(config('supabase.url'), '/');
        $this->anonKey    = config('supabase.anon_key');
        $this->serviceKey = config('supabase.service_key');
    }

    public function getProductsCount(array $filters = []): int
    {
        try {
            $params = ['select' => 'id'];

            if (!empty($filters['category'])) {
                $cats = (array) $filters['category'];
                $params['category'] = 'in.(' . implode(',', $cats) . ')';
            }

            if (!empty($filters['q'])) {
                $params['name'] = 'ilike.*' . $filters['q'] . '*';
            }

            $priceConditions = [];
            
            if (!empty($filters['price_min'])) {
                $priceConditions[] = 'price.gte.' . (float) $filters['price_min'];
            }
            
            if (!empty($filters['price_max'])) {
                $priceConditions[] = 'price.lte.' . (float) $filters['price_max'];
            }
            
            if (!empty($priceConditions)) {
                $params['and'] = '(' . implode(',', $priceConditions) . ')';
            }

            $response = Http::withHeaders(array_merge($this->publicHeaders(), [
                'Prefer' => 'count=exact',
            ]))->get("{$this->url}/rest/v1/products", $params);

            $contentRange = $response->header('Content-Range');
            if ($contentRange && str_contains($contentRange, '/')) {
                return (int) explode('/', $contentRange)[1];
            }

            return count($response->json() ?? []);

        } catch (\Throwable $e) {
            Log::error('Supabase getProductsCount: ' . $e->getMessage());
            return 0;
        }
    }

    public function getProducts(int $limit = 15, array $filters = [], int $page = 1): array
    {
        try {
            $offset = ($page - 1) * $limit;

            $params = [
                'select' => 'id,code,name,category,price,pcs_per_ctn,image,slug,stock_quantity',
                'order'  => 'created_at.asc',
                'limit'  => $limit,
                'offset' => $offset,
            ];

            // Category filter
            if (!empty($filters['category'])) {
                $cats = (array) $filters['category'];
                $params['category'] = 'in.(' . implode(',', $cats) . ')';
            }

            // Text search
            if (!empty($filters['q'])) {
                $params['name'] = 'ilike.*' . $filters['q'] . '*';
            }

            // Combined into a single `and.(...)` clause — min/max used to both write to $params['price'], silently overwriting each other.
            $priceConditions = [];

            if (!empty($filters['price_min'])) {
                $priceConditions[] = 'price.gte.' . (float) $filters['price_min'];
            }

            if (!empty($filters['price_max'])) {
                $priceConditions[] = 'price.lte.' . (float) $filters['price_max'];
            }

            if (!empty($priceConditions)) {
                $params['and'] = '(' . implode(',', $priceConditions) . ')';
            }

            if (!empty($filters['sort'])) {
                $params['order'] = match($filters['sort']) {
                    'price-asc'  => 'price.asc',
                    'price-desc' => 'price.desc',
                    'name-asc'   => 'name.asc',
                    default      => 'created_at.asc',
                };
            }

            $response = Http::withHeaders($this->publicHeaders())
                ->get("{$this->url}/rest/v1/products", $params);

            if ($response->failed()) {
                Log::error('Supabase fetch failed', [
                    'status' => $response->status(),
                    'body'   => $response->body()
                ]);
                return [];
            }

            return $response->json() ?? [];

        } catch (\Throwable $e) {
            Log::error('Supabase exception: ' . $e->getMessage());
            return [];
        }
    }

    public function getCategoryCounts(array $filters = []): array
    {
        $categories = ['Cups', 'Containers', 'Utensils', 'Carry Bags', 'Trays'];
        $counts = [];

        foreach ($categories as $cat) {
            $catFilters = array_merge($filters, ['category' => [$cat]]);
            $counts[$cat] = Cache::remember(
                'cat_count_' . md5(serialize($catFilters)),
                300,
                fn() => $this->getProductsCount($catFilters)
            );
        }

        return $counts;
    }

    public function getProductBySlug(string $slug): ?array
    {
        // Cache individual products for 10 minutes
        return Cache::remember("product_slug_{$slug}", 600, function () use ($slug) {
            try {
                $response = Http::withHeaders($this->publicHeaders())
                    ->get("{$this->url}/rest/v1/products", [
                        'select' => 'id,code,name,description,category,price,pcs_per_ctn,image,slug,stock_quantity',
                        'slug'   => "eq.{$slug}",
                        'limit'  => 1,
                    ]);
                $data = $response->json();
                return !empty($data) ? $data[0] : null;
            } catch (\Throwable $e) {
                Log::error('Supabase getProductBySlug: ' . $e->getMessage());
                return null;
            }
        });
    }

    public function getProductByCode(string $code): ?array
    {
        return Cache::remember("product_code_{$code}", 600, function () use ($code) {
            try {
                $response = Http::withHeaders($this->publicHeaders())
                    ->get("{$this->url}/rest/v1/products", [
                        'select' => 'id,code,name,description,category,price,pcs_per_ctn,image,slug,stock_quantity',
                        'code'   => "eq.{$code}",
                        'limit'  => 1,
                    ]);
                $data = $response->json();
                return !empty($data) ? $data[0] : null;
            } catch (\Throwable $e) {
                Log::error('Supabase getProductByCode: ' . $e->getMessage());
                return null;
            }
        });
    }

    public function getCategories(): array
    {
        return Cache::remember('categories', 3600, function () {
            try {
                $response = Http::withHeaders($this->publicHeaders())
                    ->get("{$this->url}/rest/v1/rpc/get_distinct_categories");

                if ($response->failed()) {
                    // Fallback: fetch only category column with limit
                    $response = Http::withHeaders($this->publicHeaders())
                        ->get("{$this->url}/rest/v1/products", [
                            'select' => 'category',
                            'order'  => 'category.asc',
                            'limit'  => 1000,
                        ]);
                }

                $rows = $response->json() ?? [];
                return array_values(array_unique(array_filter(array_column($rows, 'category'))));

            } catch (\Throwable $e) {
                Log::error('Supabase getCategories: ' . $e->getMessage());
                return [];
            }
        });
    }

    public function semanticSearch(string $query, int $limit = 15, int $page = 1): array
    {
        try {
            $embedding = $this->embedder->embed($query);

            if (empty($embedding)) {
                return [];
            }

            $offset = ($page - 1) * $limit;
            $vector = '[' . implode(',', $embedding) . ']';

            $response = Http::withHeaders($this->publicHeaders())
                ->post("{$this->url}/rest/v1/rpc/search_products", [
                    'query_embedding' => $vector,
                    'match_limit'     => $limit,
                    'match_offset'    => $offset,
                ]);

            if ($response->failed()) {
                Log::error('Semantic search failed', ['status' => $response->status()]);
                return [];
            }

            // search_products doesn't return stock_quantity at all — one extra batched lookup fixes that without touching the shared RPC function.
            return $this->attachStockQuantities($response->json() ?? []);

        } catch (\Throwable $e) {
            Log::error('Semantic search exception: ' . $e->getMessage());
            return [];
        }
    }

    protected function attachStockQuantities(array $products): array
    {
        if (empty($products)) {
            return $products;
        }

        try {
            $codes = array_column($products, 'code');

            $response = Http::withHeaders($this->publicHeaders())
                ->get("{$this->url}/rest/v1/products", [
                    'select' => 'code,stock_quantity',
                    'code'   => 'in.(' . implode(',', $codes) . ')',
                ]);

            if ($response->failed()) {
                return $products;
            }

            $stockByCode = [];
            foreach ($response->json() ?? [] as $row) {
                $stockByCode[$row['code']] = (int) $row['stock_quantity'];
            }

            foreach ($products as &$p) {
                $p['stock_quantity'] = $stockByCode[$p['code']] ?? 0;
            }
            unset($p);

            return $products;
        } catch (\Throwable $e) {
            Log::error('attachStockQuantities exception: ' . $e->getMessage());
            return $products;
        }
    }

    /**
     * Look up a previously-cached knowledge answer by semantic similarity —
     * mirrors semanticSearch() but against knowledge_cache instead of
     * products, and requires a high confidence match since a wrong cached
     * answer is worse than a wrong product suggestion.
     *
     * @return array{answer: string, source: ?string}|null
     */
    public function searchKnowledgeCache(string $query, float $threshold = 0.82): ?array
    {
        try {
            $embedding = $this->embedder->embed($query);

            if (empty($embedding)) {
                return null;
            }

            $vector = '[' . implode(',', $embedding) . ']';

            $response = Http::withHeaders($this->publicHeaders())
                ->post("{$this->url}/rest/v1/rpc/search_knowledge_cache", [
                    'query_embedding' => $vector,
                    'match_limit'     => 1,
                ]);

            if ($response->failed()) {
                Log::error('searchKnowledgeCache failed', ['status' => $response->status()]);
                return null;
            }

            $rows = $response->json() ?? [];
            $best = $rows[0] ?? null;

            if (!$best || ($best['similarity'] ?? 0) < $threshold) {
                return null;
            }

            // language + similarity are surfaced (not just answer/source) so the caller can tell
            // a near-identical, same-language repeat (safe to reuse verbatim) apart from a merely
            // topically-similar match (only good enough to ground a fresh LLM-written answer).
            return [
                'answer'     => $best['answer'],
                'source'     => $best['source'] ?? null,
                'language'   => $best['language'] ?? null,
                'similarity' => (float) $best['similarity'],
            ];
        } catch (\Throwable $e) {
            Log::error('searchKnowledgeCache exception: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Save a final, LLM-phrased answer (already grounded and in a specific language) so a
     * genuine repeat of this question in the same language can be served straight from cache
     * next time — skipping both the web search and the LLM rewrite, not just the search.
     */
    public function saveKnowledgeCacheEntry(string $query, string $answer, ?string $source, ?string $language = null): void
    {
        try {
            $embedding = $this->embedder->embed($query);

            if (empty($embedding)) {
                return;
            }

            $vector = '[' . implode(',', $embedding) . ']';

            Http::withHeaders($this->serviceHeaders())
                ->post("{$this->url}/rest/v1/knowledge_cache", [
                    'query_text' => $query,
                    'answer'     => $answer,
                    'source'     => $source,
                    'language'   => $language,
                    'embedding'  => $vector,
                ]);
        } catch (\Throwable $e) {
            Log::error('saveKnowledgeCacheEntry exception: ' . $e->getMessage());
        }
    }

    protected function publicHeaders(): array
    {
        return [
            'apikey'        => $this->anonKey,
            'Authorization' => 'Bearer ' . $this->anonKey,
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
        ];
    }

    protected function serviceHeaders(): array
    {
        return [
            'apikey'        => $this->serviceKey,
            'Authorization' => 'Bearer ' . $this->serviceKey,
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/json',
        ];
    }
}