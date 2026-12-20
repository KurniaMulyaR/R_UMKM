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
];
