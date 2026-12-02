<?php
return [
    'safety_margin' => 1 * 1024 * 1024 * 1024,

    'cache_quota_ttl' => 3600,

    'accounts' => [
        [
            'id'               => 1,
            'provider'         => 'backblaze',
            'name'             => 'Backblaze #1',
            'enabled'          => true,
            'priority'         => 5,
            'bucket'           => 'revivo-app',
            'endpoint'         => 's3.eu-central-003.backblazeb2.com',
            'public_base_url'  => 'https://revivo-b2-proxy.marcellino2011miranda.workers.dev',
            'key_id'           => 'KEY',
            'application_key'  => 'KEY',
        ],

        [
            'id'               => 2,
            'provider'         => 'backblaze',
            'name'             => 'Backblaze #2',
            'enabled'          => true,
            'priority'         => 6,
            'bucket'           => 'revivo-app-2',
            'endpoint'         => 's3.eu-central-003.backblazeb2.com',
            'public_base_url'  => 'https://revivo-b2-proxy.marcellino2011miranda.workers.dev',
            'key_id'           => 'KEY',
            'application_key'  => 'KEY',
        ],

        [
            'id'               => 3,
            'provider'         => 'backblaze',
            'name'             => 'Backblaze #3',
            'enabled'          => false,
            'priority'         => 30,
            'bucket'           => 'revivo-app-3',
            'endpoint'         => 's3.eu-central-003.backblazeb2.com',
            'public_base_url'  => 'https://revivo-b2-proxy.marcellino2011miranda.workers.dev',
            'key_id'           => 'KEY',
            'application_key'  => 'KEY',
        ],

        [
            'id'               => 4,
            'provider'         => 'backblaze',
            'name'             => 'Backblaze #4',
            'enabled'          => false,
            'priority'         => 40,
            'bucket'           => 'revivo-app-4',
            'endpoint'         => 's3.eu-central-003.backblazeb2.com',
            'public_base_url'  => 'https://revivo-b2-proxy.marcellino2011miranda.workers.dev',
            'key_id'           => 'KEY',
            'application_key'  => 'KEY',
        ],

        [
            'id'               => 5,
            'provider'         => 'backblaze',
            'name'             => 'Backblaze #5',
            'enabled'          => false,
            'priority'         => 50,
            'bucket'           => 'revivo-app-5',
            'endpoint'         => 's3.eu-central-003.backblazeb2.com',
            'public_base_url'  => 'https://revivo-b2-proxy.marcellino2011miranda.workers.dev',
            'key_id'           => 'KEY',
            'application_key'  => 'KEY',
        ],

        [
            'id'               => 6,
            'provider'         => 'backblaze',
            'name'             => 'Backblaze #6',
            'enabled'          => false,
            'priority'         => 60,
            'bucket'           => 'revivo-app-6',
            'endpoint'         => 's3.eu-central-003.backblazeb2.com',
            'public_base_url'  => 'https://revivo-b2-proxy.marcellino2011miranda.workers.dev',
            'key_id'           => 'KEY',
            'application_key'  => 'KEY',
        ],


        [
            'id'               => 7,
            'provider'         => 'patrins',
            'name'             => 'Patrins #1',
            'enabled'          => true,
            'priority'         => 10,
            'endpoint'         => 'https://patrins.com/api',
            'api_key'          => 'KEY',
        ],

        [
            'id'               => 8,
            'provider'         => 'patrins',
            'name'             => 'Patrins #2',
            'enabled'          => true,
            'priority'         => 80,
            'endpoint'         => 'https://patrins.com/api',
            'api_key'          => 'KEY',
        ],

        [
            'id'               => 9,
            'provider'         => 'patrins',
            'name'             => 'Patrins #3',
            'enabled'          => true,
            'priority'         => 90,
            'endpoint'         => 'https://patrins.com/api',
            'api_key'          => 'KEY',
        ],

        [
            'id'               => 10,
            'provider'         => 'patrins',
            'name'             => 'Patrins #4',
            'enabled'          => true,
            'priority'         => 100,
            'endpoint'         => 'https://patrins.com/api',
            'api_key'          => 'KEY',
        ],

        [
            'id'               => 11,
            'provider'         => 'patrins',
            'name'             => 'Patrins #5',
            'enabled'          => true,
            'priority'         => 110,
            'endpoint'         => 'https://patrins.com/api',
            'api_key'          => 'KEY',
        ],

        [
            'id'               => 12,
            'provider'         => 'patrins',
            'name'             => 'Patrins #6',
            'enabled'          => true,
            'priority'         => 120,
            'endpoint'         => 'https://patrins.com/api',
            'api_key'          => 'KEY',
        ],
    ],
];
