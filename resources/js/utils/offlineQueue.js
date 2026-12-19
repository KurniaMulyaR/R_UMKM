export const OFFLINE_QUEUE_KEY = 'rk_offline_sales';

/**
 * Antrean transaksi kasir yang belum terkirim ke server. Setiap entri menyimpan isi formulir checkout apa adanya
 * (pasangan nama dan nilai) sehingga dikirim ulang persis seperti transaksi online, dengan client_transaction_id yang sama.
 */
export function loadQueue(storage) {
    try {
        const parsed = JSON.parse(storage.getItem(OFFLINE_QUEUE_KEY) || '[]');

        return Array.isArray(parsed) ? parsed.filter((entry) => entry && entry.clientTransactionId && Array.isArray(entry.fields)) : [];
    } catch {
        return [];
    }
}

function save(storage, queue) {
    storage.setItem(OFFLINE_QUEUE_KEY, JSON.stringify(queue));

    return queue;
}

/** Mengubah pasangan nama-nilai formulir menjadi entri antrean. Berkas tidak ikut karena tidak bisa disimpan. */
export function buildEntry({ fields, userId, tenantId, total, label, now = new Date() }) {
    const clean = fields.filter(([name, value]) => typeof name === 'string' && typeof value === 'string' && name !== '_token' && name !== 'payment_proof');
    const idField = clean.find(([name]) => name === 'client_transaction_id');
    if (!idField || !idField[1]) throw new Error('client_transaction_id wajib ada.');

    return {
        clientTransactionId: idField[1], userId: String(userId ?? ''), tenantId: String(tenantId ?? ''), fields: clean,
        soldAt: now.toISOString(), total: Number(total) || 0, label: label || '', status: 'pending', error: null, attempts: 0,
    };
}

export function enqueue(storage, entry) {
    const queue = loadQueue(storage);
    if (queue.some((item) => item.clientTransactionId === entry.clientTransactionId)) return queue;

    return save(storage, [...queue, entry]);
}

export function removeEntry(storage, clientTransactionId) {
    return save(storage, loadQueue(storage).filter((item) => item.clientTransactionId !== clientTransactionId));
}

export function updateEntry(storage, clientTransactionId, changes) {
    return save(storage, loadQueue(storage).map((item) => (item.clientTransactionId === clientTransactionId ? { ...item, ...changes } : item)));
}

/** Entri milik pengguna dan usaha yang sedang masuk dan masih menunggu dikirim (bukan yang ditolak server). */
export function pendingFor(queue, userId, tenantId) {
    return queue.filter((item) => item.status === 'pending' && item.userId === String(userId) && item.tenantId === String(tenantId));
}

export function failedFor(queue, userId, tenantId) {
    return queue.filter((item) => item.status === 'failed' && item.userId === String(userId) && item.tenantId === String(tenantId));
}

/** Badan permintaan untuk pengiriman ulang: isi formulir asli ditambah penanda offline dan waktu transaksi sebenarnya. */
export function buildReplayFields(entry) {
    return [...entry.fields.filter(([name]) => name !== 'offline_sync' && name !== 'offline_sold_at'), ['offline_sync', '1'], ['offline_sold_at', entry.soldAt]];
}

/**
 * Mengklasifikasikan balasan server untuk satu pengiriman ulang.
 * - sent: tersimpan (atau sudah pernah tersimpan), hapus dari antrean
 * - rejected: ditolak karena isinya (validasi), perlu ditinjau manual
 * - retry-token: token CSRF kedaluwarsa, ambil token baru lalu coba lagi
 * - stop-auth: sesi berakhir, berhenti sampai kasir masuk lagi
 * - stop-later: server atau jaringan bermasalah, coba lagi nanti
 */
export function classifyReplay(status, body) {
    if (status === 200 || status === 201) return { outcome: 'sent' };
    if (status === 419) return { outcome: 'retry-token' };
    if (status === 401 || status === 403) return { outcome: 'stop-auth' };
    if (status === 422) {
        const message = body?.message || Object.values(body?.errors || {}).flat()[0] || 'Ditolak server.';

        return { outcome: 'rejected', message };
    }
    if (status === 0 || status >= 500 || status === 429) return { outcome: 'stop-later' };

    return { outcome: 'rejected', message: body?.message || `Ditolak server (kode ${status}).` };
}
