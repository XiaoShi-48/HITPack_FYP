<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class EmbeddingService
{
    protected string $apiKey;
    protected string $baseUrl;
    protected string $model;

    public function __construct()
    {
        $this->apiKey  = config('openrouter.api.key');
        $this->baseUrl = config('openrouter.api.base_url', 'https://openrouter.ai/api/v1');
        $this->model   = config('openrouter.models.embedding', 'openai/text-embedding-3-small');
    }

    public function embed(string $text): array
    {
        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type'  => 'application/json',
            'HTTP-Referer'  => config('app.url', 'http://localhost'), 
            'X-Title'       => config('app.name', 'HITPack AI'),
        ])->post("{$this->baseUrl}/embeddings", [
            'model' => $this->model,
            'input' => $text,
        ]);

        if ($response->failed()) {
            throw new \RuntimeException('Embedding API failed: ' . $response->status() . ' ' . $response->body());
        }
            
        return $response->json('data.0.embedding') ?? [];
    }
}