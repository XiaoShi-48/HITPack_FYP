<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('knowledge_cache', function (Blueprint $table) {
            $table->string('language', 5)->nullable()->after('source');
        });

        // Re-create to also project the new language column so a near-identical, same-language
        // match can be told apart from one that's merely similar enough to ground a fresh answer.
        // Postgres won't let CREATE OR REPLACE change a function's return row shape, so the old
        // signature has to be dropped first.
        DB::statement('DROP FUNCTION IF EXISTS search_knowledge_cache(vector, int)');

        DB::statement(<<<SQL
            CREATE FUNCTION search_knowledge_cache(query_embedding vector(1536), match_limit int DEFAULT 3)
            RETURNS TABLE (
                id bigint,
                query_text text,
                answer text,
                source text,
                language text,
                similarity float
            )
            LANGUAGE sql STABLE
            AS $$
                SELECT
                    id,
                    query_text,
                    answer,
                    source,
                    language,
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

        DB::statement(<<<SQL
            CREATE FUNCTION search_knowledge_cache(query_embedding vector(1536), match_limit int DEFAULT 3)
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

        Schema::table('knowledge_cache', function (Blueprint $table) {
            $table->dropColumn('language');
        });
    }
};
