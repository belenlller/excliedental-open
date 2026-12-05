<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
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

    // IA — Gemini. Llamada directa a la API de Gemini; el modelo por defecto por función lo decide
    // AiFeature. Cada instalación usa su propia llave, solo en su `.env`.
    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'timeout' => (int) env('GEMINI_TIMEOUT', 120),
    ],

    // MedGemma 1.5 (apoyo IA radiológico) en Vertex AI — endpoint dedicado del proyecto de Google
    // Cloud de cada instalación. En Google Cloud el token sale de la cuenta de servicio (metadata server).
    'medgemma' => [
        'project_id' => env('MEDGEMMA_PROJECT_ID'),
        'location' => env('MEDGEMMA_LOCATION', 'us-central1'),
        'endpoint_id' => env('MEDGEMMA_ENDPOINT_ID'),
        'dedicated_dns' => env('MEDGEMMA_DEDICATED_DNS'),
    ],

    // Informes para aseguradoras: carpeta con los formatos de cada instalación (no vienen en el
    // repositorio; ver README, «Informes para aseguradoras»).
    'insurance_templates' => [
        'path' => env('INSURANCE_TEMPLATES_PATH'),
    ],

    // Stripe — recarga de créditos de IA. Inerte si los secretos están vacíos (recarga manual sigue OK).
    'stripe' => [
        'key' => env('STRIPE_KEY'),                       // publishable (frontend)
        'secret' => env('STRIPE_SECRET'),                 // secret (backend)
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'), // firma del webhook
    ],

    // Facturapi (CFDI 4.0). api_key = Secret Key de la organización (test sk_test_ / live sk_live_).
    // user_key = llave de cuenta (sk_user_) solo para administrar organizaciones / subir CSD.
    'facturapi' => [
        'api_key' => env('FACTURAPI_KEY'),
        'user_key' => env('FACTURAPI_USER_KEY'),
        'base_url' => env('FACTURAPI_BASE_URL', 'https://www.facturapi.io/v2'),
        'timeout' => (int) env('FACTURAPI_TIMEOUT', 60),
    ],

    // Token compartido con el programador externo que dispara tareas programadas (job de Retraso).
    'scheduler' => [
        'token' => env('SCHEDULER_TOKEN'),
    ],

    // Claude (Anthropic) — estructura el dictado en secciones. Puede ir por Vertex AI (proyecto de
    // Google Cloud propio de la instalación) o por la API directa de Anthropic con llave propia.
    // En Google Cloud el token de Vertex sale de la cuenta de servicio (metadata server).
    // Proveedor que ESTRUCTURA el dictado en secciones: 'opus' (Claude, requiere cuota en Vertex o
    // saldo en Anthropic) o 'gemini' (Gemini Pro, respaldo). Por omisión 'opus'.
    // NOTA: en este repo ningún servicio lee aún este valor; la estructura del dictado va por Gemini.
    'dictation' => [
        'structure_provider' => env('DICTATION_STRUCTURE_PROVIDER', 'opus'),
    ],

    'anthropic' => [
        'use_vertex' => filter_var(env('ANTHROPIC_USE_VERTEX', true), FILTER_VALIDATE_BOOL),
        'vertex_region' => env('ANTHROPIC_VERTEX_REGION', 'global'),
        'vertex_project' => env('ANTHROPIC_VERTEX_PROJECT', env('MEDGEMMA_PROJECT_ID')),
        'api_key' => env('ANTHROPIC_API_KEY'),
        'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com/v1'),
        'version' => env('ANTHROPIC_VERSION', '2023-06-01'),
        'dictation_model' => env('ANTHROPIC_DICTATION_MODEL', 'claude-opus-5-5'),
        'timeout' => (int) env('ANTHROPIC_TIMEOUT', 120),
    ],

];
