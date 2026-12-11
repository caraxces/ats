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

    // Đọc CV bằng Claude (App\Services\CvParser). Không có key → dùng bộ quy tắc.
    // Supabase cũ — chỉ dùng khi chuyển dữ liệu (hr:supabase-export) ở máy local.
    'supabase' => [
        'url' => env('SUPABASE_URL'),
        'service_key' => env('SUPABASE_SERVICE_KEY'),
    ],

    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'cv_model' => env('ANTHROPIC_CV_MODEL', 'claude-opus-5-5'),
        'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com'),
    ],

    // Google OAuth (ứng dụng Internal của Workspace): Calendar, Gmail, Sheets theo tài khoản từng người.
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'), // mặc định APP_URL/google/callback
        'allowed_domains' => env('GOOGLE_ALLOWED_DOMAINS', 'helidirect.com'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Bài kiểm tra nhân sự mới: chỉ tài khoản có email này thấy đáp án và chấm bài (vd HR Manager).
    'newhire_forms' => [
        'grader' => env('NEWHIRE_FORMS_GRADER'),
    ],

];
