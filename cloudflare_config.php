<?php
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) { http_response_code(403); exit; }

return [
    'api_token' => 'KEY',

    'account_id' => 'KEY',

    'model' => '@cf/openai/whisper-large-v3-turbo',

    'require_auth' => true,
    'auth_check_action' => 'list',

    'max_bytes' => 25 * 1024 * 1024,
    'rate_limit' => 40,
    'rate_window' => 600,
];
