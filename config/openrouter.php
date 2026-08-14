<?php

// If the user has not set the environment variable we will use the default value specified here.

return [
    'api' => [
        'key' => env('OPENROUTER_API_KEY'),
        //ensure base_url works even if the user does not have set the OPENROUTER_BASE_URL in .env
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

        // Only attempted after every free model above has failed
        // A paid safety net, not a replacement.
        'paid_fallback' => env('OPENROUTER_PAID_FALLBACK_MODEL'),
    ],

    // Stop using the paid fallback once remaining account credit drops to this floor
    'paid_fallback_min_credit' => (float) env('OPENROUTER_PAID_FALLBACK_MIN_CREDIT', 2.5),
];