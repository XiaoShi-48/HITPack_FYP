<?php

return [
    'api' => [
        'key' => env('OPENROUTER_API_KEY'),
        'base_url' => env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'),
    ],
    
    'models' => [
        'chat' => env('OPENROUTER_CHAT_MODEL', 'openai/gpt-oss-20b:free'),
        'embedding' => env('OPENROUTER_EMBEDDING_MODEL', 'openai/text-embedding-3-small'),
        'fallbacks' => array_filter(array_map(
            'trim',
            explode(',', env('OPENROUTER_FALLBACK_MODELS', 'openrouter/free'))
        )),
        'intent_fallback' => env('OPENROUTER_INTENT_FALLBACK_MODEL', 'openrouter/free'),

        // Only attempted after every free model above has failed — a paid safety net, not a replacement.
        'paid_fallback' => env('OPENROUTER_PAID_FALLBACK_MODEL'),
    ],

    // Stop using the paid fallback once remaining account credit drops to this floor, so a bad night can't drain the whole balance before demo day.
    'paid_fallback_min_credit' => (float) env('OPENROUTER_PAID_FALLBACK_MIN_CREDIT', 4.0),
];