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

    'security' => [
        // a new account must confirm its email with a one-time code before it can log in
        'require_email_verification' => (bool) env('REQUIRE_EMAIL_VERIFICATION', true),
        'otp_length' => 6,
        'otp_ttl_minutes' => (int) env('OTP_TTL_MINUTES', 10),
        'otp_max_attempts' => 5,                     // wrong codes before the code is cancelled
        'otp_resend_seconds' => 60,                  // wait before a new code can be sent
        'login_max_attempts' => (int) env('LOGIN_MAX_ATTEMPTS', 5),
        'login_lock_minutes' => (int) env('LOGIN_LOCK_MINUTES', 15),
        // uploaded files are stored encrypted with APP_KEY (never lose / change APP_KEY in production)
        'encrypt_files' => (bool) env('ENCRYPT_FILES', true),
        // virus scan of uploads: off | clamdscan | clamscan  (needs ClamAV installed on the server)
        'virus_scan' => env('VIRUS_SCAN', 'off'),
        'virus_scan_binary' => env('VIRUS_SCAN_BINARY'),
        // proxy / load-balancer IPs whose X-Forwarded-* headers are trusted ("*" only if the app is reachable solely through it)
        'trusted_proxies' => env('TRUSTED_PROXIES', '127.0.0.1'),
    ],

    'itr' => [
        'software_id' => env('ITR_SOFTWARE_ID', 'SW00000000'),
        'schema_dir' => storage_path('app/itr-schemas'),
    ],
];
