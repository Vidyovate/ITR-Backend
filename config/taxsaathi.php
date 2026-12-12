<?php

return [
    // Each step unlocks only after the previous one is completed (POST /filings/{id}/steps/{n}/complete).
    // Set STEP_LOCK=false while testing endpoints in any order.
    'enforce_step_order' => (bool) env('STEP_LOCK', true),

    'frontend_urls' => array_filter(array_map('trim', explode(',', (string) env('FRONTEND_URLS', '')))),

    'ai' => [
        'driver' => env('AI_DRIVER', 'rules'),              // rules | openai
        'base_url' => rtrim((string) env('AI_BASE_URL', ''), '/'),
        'api_key' => env('AI_API_KEY'),
        'model' => env('AI_MODEL'),
        'timeout' => (int) env('AI_TIMEOUT', 45),
        'fallback_to_rules' => (bool) env('AI_FALLBACK_TO_RULES', true),
        'history_messages' => 12,
        'max_tokens' => 700,
    ],

    'extraction' => [
        'driver' => env('EXTRACTION_DRIVER', 'auto'),
        'use_llm' => (bool) env('EXTRACTION_USE_LLM', false),
        'tesseract' => env('TESSERACT_PATH', 'tesseract'),
        'qpdf' => env('QPDF_PATH', 'qpdf'),
        'pdftoppm' => env('PDFTOPPM_PATH', 'pdftoppm'),
        'max_kb' => (int) env('UPLOAD_MAX_KB', 10240),
        'mimes' => ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'json', 'csv', 'txt', 'xlsx', 'xls'],
        'disk' => 'local',
        'dir' => 'documents',
    ],

    'itr' => [
        'software_id' => env('ITR_SOFTWARE_ID', 'SW00000000'),
        'schema_dir' => storage_path('app/itr-schemas'),
    ],
];
