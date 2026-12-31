<?php

return [
    /** Domain induk untuk subdomain gratis toko, mis. rkasir.id. Kosong berarti subdomain dimatikan. */
    'site_base_domain' => env('PUBLIC_SITE_BASE_DOMAIN'),

    /** Nama host tujuan CNAME untuk domain sendiri, mis. sites.rkasir.id. */
    'domain_target' => env('CUSTOM_DOMAIN_TARGET'),

    /** Daftar IP tujuan A record (pisahkan koma) untuk domain apex. */
    'domain_target_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('CUSTOM_DOMAIN_TARGET_IPS', ''))))),

    /** Rahasia untuk endpoint ask Caddy On-Demand TLS. */
    'domain_ask_token' => env('DOMAIN_ASK_TOKEN'),

    /** Paket yang boleh memakai domain sendiri, statistik lengkap, dan tanpa tanda "dibuat dengan R Kasir". */
    'pro_plans' => ['pro', 'business'],

    /** 2FA wajib untuk panel master. */
    'platform_require_2fa' => (bool) env('PLATFORM_REQUIRE_2FA', true),

    /** Kuota pertanyaan Asisten AI per toko per bulan menurut paket (kunci API milik toko sendiri). */
    'ai_quota' => ['free' => (int) env('AI_QUOTA_FREE', 30), 'starter' => (int) env('AI_QUOTA_STARTER', 150), 'pro' => (int) env('AI_QUOTA_PRO', 600), 'business' => (int) env('AI_QUOTA_BUSINESS', 3000)],

    /** Kunci API milik R Tech untuk menyusun bahan campaign Sorotan UMKM. Kosong berarti bahan memakai templat tanpa AI. */
    'spotlight_social_tenant_id' => env('SPOTLIGHT_SOCIAL_TENANT_ID'),
    'spotlight_ad_tenant_id' => env('SPOTLIGHT_AD_TENANT_ID'),
    'spotlight_ad_daily_cap' => (float) env('SPOTLIGHT_AD_DAILY_CAP', 50000),
    /** Harga satuan untuk memperkirakan biaya pemakaian per toko (rupiah). 0 berarti hanya jumlah yang ditampilkan. */
    'ai_price_per_million_input_idr' => (float) env('AI_PRICE_INPUT_IDR_PER_M', 0),
    'ai_price_per_million_output_idr' => (float) env('AI_PRICE_OUTPUT_IDR_PER_M', 0),
    'wa_price_per_message_idr' => (float) env('WA_PRICE_PER_MESSAGE_IDR', 0),
    /** Batas hari menanggapi permintaan hak data; sesuaikan dengan ketentuan hukum yang berlaku. */
    'pdp_request_days' => (int) env('PDP_REQUEST_DAYS', 14),
    'platform_ai_key' => env('PLATFORM_AI_KEY'),

    'platform_ai_model' => env('PLATFORM_AI_MODEL', 'claude-sonnet-5-5'),

    /** Harga paket per bulan (Rupiah) untuk perkiraan MRR di panel master. Isi lewat .env setelah harga final ditetapkan. */
    'plan_prices' => ['free' => 0, 'starter' => (int) env('PRICE_STARTER', 0), 'pro' => (int) env('PRICE_PRO', 0), 'business' => (int) env('PRICE_BUSINESS', 0)],
];
