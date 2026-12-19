/* R Kasir: service worker untuk mode offline kasir.
 * - Aset statis (/build, /css, /js, font): stale-while-revalidate.
 * - Halaman /pos: jaringan dulu (maksimal 4 detik), cadangan dari salinan terakhir. Hanya halaman kasir yang disimpan.
 * - Halaman lain saat offline: halaman pemberitahuan dengan tautan ke kasir.
 * Transaksi offline diantrekan oleh halaman kasir sendiri (localStorage) dan dikirim ulang dengan client_transaction_id yang sama. */
const VERSION = 'v1';
const STATIC_CACHE = `rk-static-${VERSION}`;
const PAGE_CACHE = `rk-pages-${VERSION}`;
const POS_PATH = '/pos';
const NETWORK_TIMEOUT_MS = 4000;

const OFFLINE_HTML = `<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Offline · R Kasir</title>
<style>body{font-family:system-ui,sans-serif;max-width:420px;margin:15vh auto;padding:0 20px;color:#1f2937}a{display:inline-block;margin-top:12px;padding:10px 16px;background:#0f766e;color:#fff;border-radius:8px;text-decoration:none}</style></head>
<body><h1>Sedang offline</h1><p>Halaman ini butuh internet. Kasir tetap bisa dipakai: transaksi disimpan di perangkat dan dikirim otomatis saat koneksi kembali.</p><a href="${POS_PATH}">Buka kasir</a></body></html>`;

self.addEventListener('install', () => self.skipWaiting());

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const keep = new Set([STATIC_CACHE, PAGE_CACHE]);
        for (const key of await caches.keys()) {
            if (key.startsWith('rk-') && !keep.has(key)) await caches.delete(key);
        }
        await self.clients.claim();
    })());
});

self.addEventListener('message', (event) => {
    if (!event.data) return;
    if (event.data.type === 'clear-pages') {
        event.waitUntil(caches.delete(PAGE_CACHE));
    }
    if (event.data.type === 'warm-pos') {
        // Simpan salinan halaman kasir agar tersedia saat offline walau kasir belum pernah dibuka setelah service worker aktif.
        event.waitUntil(posPage(new Request(POS_PATH, { credentials: 'same-origin' })).catch(() => null));
    }
});

function isStaticAsset(url) {
    return /^\/(build|css|js|fonts|images)\//.test(url.pathname) || url.pathname === '/favicon.ico';
}

async function staleWhileRevalidate(request) {
    const cache = await caches.open(STATIC_CACHE);
    const cached = await cache.match(request);
    const refresh = fetch(request).then((response) => {
        if (response.ok) cache.put(request, response.clone());
        return response;
    }).catch(() => null);

    return cached || (await refresh) || Response.error();
}

function withTimeout(promise, ms) {
    return new Promise((resolve, reject) => {
        const timer = setTimeout(() => reject(new Error('timeout')), ms);
        promise.then((value) => { clearTimeout(timer); resolve(value); }, (error) => { clearTimeout(timer); reject(error); });
    });
}

async function posPage(request) {
    const cache = await caches.open(PAGE_CACHE);
    try {
        const response = await withTimeout(fetch(request), NETWORK_TIMEOUT_MS);
        // Hanya simpan halaman kasir yang asli. Pengalihan ke halaman masuk atau galat tidak boleh menimpa salinan.
        if (response.ok && !response.redirected && new URL(response.url).pathname === POS_PATH) {
            cache.put(POS_PATH, response.clone());
        }
        return response;
    } catch (error) {
        return (await cache.match(POS_PATH)) || new Response(OFFLINE_HTML, { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
    }
}

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    if (isStaticAsset(url)) {
        event.respondWith(staleWhileRevalidate(request));
        return;
    }
    if (request.mode === 'navigate') {
        if (url.pathname === POS_PATH && !url.search) {
            event.respondWith(posPage(request));
            return;
        }
        event.respondWith(fetch(request).catch(() => new Response(OFFLINE_HTML, { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } })));
    }
});
