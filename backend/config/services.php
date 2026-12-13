<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'midtrans' => [
        'is_production' => filter_var(env('MIDTRANS_IS_PRODUCTION', false), FILTER_VALIDATE_BOOLEAN),
        'server_key' => env('MIDTRANS_SERVER_KEY', ''),
        'signature_secret_key' => env('MIDTRANS_SIGNATURE_SECRET_KEY', ''),
        // Deprecated legacy fallback; only used when signature_secret_key is empty.
        'webhook_server_key' => env('MIDTRANS_WEBHOOK_SERVER_KEY', ''),
        // Explicit opt-in legacy fallback using server_key when both signature keys are empty.
        'allow_server_key_webhook_fallback' => filter_var(
            env('MIDTRANS_ALLOW_SERVER_KEY_WEBHOOK_FALLBACK', false),
            FILTER_VALIDATE_BOOLEAN
        ),
        'client_key' => env('MIDTRANS_CLIENT_KEY', ''),
        'core_api_base_url' => env(
            'MIDTRANS_CORE_API_BASE_URL',
            filter_var(env('MIDTRANS_IS_PRODUCTION', false), FILTER_VALIDATE_BOOLEAN)
                ? 'https://api.midtrans.com'
                : 'https://api.sandbox.midtrans.com'
        ),
        'timeout_seconds' => (int) env('MIDTRANS_TIMEOUT_SECONDS', 15),
    ],

    'mqtt' => [
        'host' => env('MQTT_HOST', '127.0.0.1'),
        'port' => (int) env('MQTT_PORT', 1883),
        'tls' => filter_var(env('MQTT_TLS', false), FILTER_VALIDATE_BOOLEAN),
        'username' => env('MQTT_USERNAME', ''),
        'password' => env('MQTT_PASSWORD', ''),
        'client_id' => env('MQTT_CLIENT_ID', 'gacha-backend'),
        'topic_prefix' => trim((string) env('MQTT_TOPIC_PREFIX', 'gacha'), '/'),
        'qos' => (int) env('MQTT_QOS', 1),
    ],

    'blockchain' => [
        'rpc_url' => env('RPC_URL', 'https://sepolia.base.org'),
        'chain_id' => (int) env('CHAIN_ID', 84532),
        'contract_address' => env('GACHA_CONTRACT_ADDRESS', ''),
        'relayer_private_key' => env('RELAYER_PRIVATE_KEY', ''),
        'backend_signer_key' => env('BACKEND_SIGNER_KEY', ''),
        'refund_attestor_key' => env('REFUND_ATTESTOR_KEY', ''),
        'operator_private_key' => env('OPERATOR_PRIVATE_KEY', env('RELAYER_PRIVATE_KEY', '')),
        'vrf_timeout_seconds' => (int) env('VRF_TIMEOUT_SECONDS', 300),
        'node_binary' => env('NODE_BINARY', 'node'),
        'relayer_script' => env('BLOCKCHAIN_RELAYER_SCRIPT', base_path('../contracts/scripts/relayer-cli.mjs')),
        'timeout_seconds' => (int) env('BLOCKCHAIN_RELAYER_TIMEOUT_SECONDS', 60),
    ],

    'outbox' => [
        'processing_lease_seconds' => (int) env('OUTBOX_PROCESSING_LEASE_SECONDS', 120),
    ],

];
