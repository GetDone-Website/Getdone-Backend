<?php
return [
    // Integrasi Google Calendar. Isi lewat .env (lihat docs/google-calendar-setup.md).
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', rtrim(env('APP_URL', 'http://127.0.0.1:4000'), '/') . '/api/google/callback'),
        'frontend_url' => rtrim(env('FRONTEND_URL', 'http://localhost:5173'), '/'),
        'timezone' => env('GOOGLE_CALENDAR_TIMEZONE', 'Asia/Makassar'),
        'retry_ms' => (int) env('GOOGLE_RETRY_MS', 500),
    ],
];
