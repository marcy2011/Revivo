<?php

$keysFile = __DIR__ . '/recall_keys.php';
$keys = is_file($keysFile) ? require $keysFile : [];

return [
    'llm' => [
        'base_url'        => 'https://api.xkiro.com/v1',
        'connect_timeout' => 8,
        'models' => [
            'interpreter' => [
                'id'               => 'mistralai/mistral-small-2603',
                'api_key'          => $keys['interpreter'] ?? '',
                'timeout'          => 25,
                'max_tokens'       => 700,
                'temperature'      => 0.1,
                'reasoning_effort' => 'none',
            ],

            'answerer' => [
                'id'               => 'qwen/qwen3.8-max:free',
                'api_key'          => $keys['answerer'] ?? '',
                'timeout'          => 80,
                'max_tokens'       => 3000,
                'temperature'      => 0.2,
                'reasoning_effort' => null,
            ],
        ],
    ],

    'search' => [
        'default_limit'    => 12,
        'max_limit'        => 30,
        'direct_limit'     => 40,
        'context_around'   => 2,
        'context_hits'     => 6,
        'max_sources'      => 26,
        'max_chars_source' => 600,
        'max_chars_total'  => 14000,
    ],

    'index' => [
        'step_seconds'    => 8,
        'batch_messages'  => 5000,
    ],

    'rate_limits' => [
        'ai_per_10min'     => 12,
        'ai_per_day'       => 150,
        'search_per_min'   => 40,
    ],

    'consent_version' => 1,
];
