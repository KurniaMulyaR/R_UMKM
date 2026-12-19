import assert from 'assert';
import { OFFLINE_QUEUE_KEY, buildEntry, buildReplayFields, classifyReplay, enqueue, failedFor, loadQueue, pendingFor, removeEntry, updateEntry } from '../../resources/js/utils/offlineQueue.js';

function createStorage(initial = {}) {
    const values = new Map(Object.entries(initial));

    return { getItem: (key) => values.get(key) ?? null, setItem: (key, value) => values.set(key, value), values };
}

function test(name, callback) {
    callback();
    console.log(`✓ ${name}`);
}

const ID = 'e0f64b39-9089-4a6d-a553-e797e6f45e99';
const fields = [['_token', 'abc'], ['client_transaction_id', ID], ['items[0][variant_id]', 'v1'], ['items[0][quantity]', '2'], ['payments[0][method]', 'cash'], ['payments[0][amount]', '10000'], ['payment_proof', 'ignored']];
const entry = () => buildEntry({ fields, userId: 'u1', tenantId: 't1', total: 10000, label: '2 item', now: new Date('2026-12-20T03:00:00Z') });

test('builds an entry without the token or proof file and keeps the client transaction id', () => {
    const built = entry();
    assert.strictEqual(built.clientTransactionId, ID);
    assert.ok(!built.fields.some(([name]) => name === '_token' || name === 'payment_proof'));
    assert.strictEqual(built.soldAt, '2026-12-20T03:00:00.000Z');
    assert.strictEqual(built.status, 'pending');
});

test('refuses to queue a sale without a client transaction id', () => {
    assert.throws(() => buildEntry({ fields: [['items[0][quantity]', '1']], userId: 'u1', tenantId: 't1', total: 1 }));
});

test('enqueue is idempotent per client transaction id and survives corrupt storage', () => {
    const storage = createStorage();
    enqueue(storage, entry());
    enqueue(storage, entry());
    assert.strictEqual(loadQueue(storage).length, 1);
    assert.deepStrictEqual(loadQueue(createStorage({ [OFFLINE_QUEUE_KEY]: '{oops' })), []);
});

test('only the signed-in user and tenant see their pending and failed entries', () => {
    const storage = createStorage();
    enqueue(storage, entry());
    enqueue(storage, { ...entry(), clientTransactionId: 'b0f64b39-9089-4a6d-a553-e797e6f45e99', userId: 'u2' });
    updateEntry(storage, ID, { status: 'failed', error: 'Stok habis' });
    const queue = loadQueue(storage);
    assert.strictEqual(pendingFor(queue, 'u1', 't1').length, 0);
    assert.strictEqual(failedFor(queue, 'u1', 't1').length, 1);
    assert.strictEqual(pendingFor(queue, 'u2', 't1').length, 1);
    assert.strictEqual(pendingFor(queue, 'u1', 't2').length, 0);
});

test('removeEntry drops only the matching sale', () => {
    const storage = createStorage();
    enqueue(storage, entry());
    enqueue(storage, { ...entry(), clientTransactionId: 'b0f64b39-9089-4a6d-a553-e797e6f45e99' });
    removeEntry(storage, ID);
    assert.deepStrictEqual(loadQueue(storage).map((item) => item.clientTransactionId), ['b0f64b39-9089-4a6d-a553-e797e6f45e99']);
});

test('replay fields add the offline markers once with the original sale time', () => {
    const built = { ...entry(), fields: [...entry().fields, ['offline_sync', '0']] };
    const replay = buildReplayFields(built);
    assert.strictEqual(replay.filter(([name]) => name === 'offline_sync').length, 1);
    assert.deepStrictEqual(replay.find(([name]) => name === 'offline_sold_at'), ['offline_sold_at', '2026-12-20T03:00:00.000Z']);
    assert.deepStrictEqual(replay.find(([name]) => name === 'offline_sync'), ['offline_sync', '1']);
});

test('classifies server replies', () => {
    assert.strictEqual(classifyReplay(201, {}).outcome, 'sent');
    assert.strictEqual(classifyReplay(200, {}).outcome, 'sent');
    assert.strictEqual(classifyReplay(419, {}).outcome, 'retry-token');
    assert.strictEqual(classifyReplay(401, {}).outcome, 'stop-auth');
    assert.strictEqual(classifyReplay(0, null).outcome, 'stop-later');
    assert.strictEqual(classifyReplay(503, {}).outcome, 'stop-later');
    assert.strictEqual(classifyReplay(429, {}).outcome, 'stop-later');
    assert.deepStrictEqual(classifyReplay(422, { errors: { items: ['Stok habis'] } }), { outcome: 'rejected', message: 'Stok habis' });
    assert.strictEqual(classifyReplay(404, {}).outcome, 'rejected');
});
