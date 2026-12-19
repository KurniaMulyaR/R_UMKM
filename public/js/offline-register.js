/* Mendaftarkan service worker kasir dan menjaga antrean transaksi offline saat keluar akun. */
(function () {
    var QUEUE_KEY = 'rk_offline_sales';

    function queuedCount() {
        try {
            var queue = JSON.parse(window.localStorage.getItem(QUEUE_KEY) || '[]');
            return Array.isArray(queue) ? queue.length : 0;
        } catch (error) {
            return 0;
        }
    }

    if ('serviceWorker' in navigator && (window.isSecureContext || location.hostname === 'localhost')) {
        window.addEventListener('load', function () {
            navigator.serviceWorker.register('/sw.js', { scope: '/' }).then(function () {
                return navigator.serviceWorker.ready;
            }).then(function (registration) {
                var last = Number(window.sessionStorage.getItem('rk_pos_warmed') || 0);
                if (registration.active && Date.now() - last > 3600000) {
                    window.sessionStorage.setItem('rk_pos_warmed', String(Date.now()));
                    registration.active.postMessage({ type: 'warm-pos' });
                }
            }).catch(function () {});
        });
    }

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form || !form.action || !/\/logout\/?$/.test(form.action)) return;
        var count = queuedCount();
        if (count > 0 && !window.confirm(count + ' transaksi offline belum terkirim. Transaksi tetap tersimpan di perangkat ini, tetapi baru terkirim setelah Anda masuk lagi dengan akun yang sama. Tetap keluar?')) {
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }
        if (navigator.serviceWorker && navigator.serviceWorker.controller) {
            navigator.serviceWorker.controller.postMessage({ type: 'clear-pages' });
        }
    }, true);
})();
