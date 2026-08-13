<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('knowledge_cache', function (Blueprint $table) {
            $table->id();
            $table->text('query_text');
            $table->text('answer');
            $table->string('source')->nullable();
            $table->vector('embedding', 1536)->nullable();
            $table->timestamps();
        });

        // Mirrors the existing search_products RPC (see SupabaseService::semanticSearch)
        // so cached web-search answers can be looked up the same way product
        // matches are — cosine distance via pgvector's <=> operator, converted
        // to a 0-1 similarity score.
        DB::statement(<<<SQL
            CREATE OR REPLACE FUNCTION search_knowledge_cache(query_embedding vector(1536), match_limit int DEFAULT 3)
            RETURNS TABLE (
                id bigint,
                query_text text,
                answer text,
                source text,
                similarity float
            )
            LANGUAGE sql STABLE
            AS $$
                SELECT
                    id,
                    query_text,
                    answer,
                    source,
                    1 - (embedding <=> query_embedding) AS similarity
                FROM knowledge_cache
                WHERE embedding IS NOT NULL
                ORDER BY embedding <=> query_embedding
                LIMIT match_limit;
            $$;
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS search_knowledge_cache(vector, int)');
        Schema::dropIfExists('knowledge_cache');
    }
};
