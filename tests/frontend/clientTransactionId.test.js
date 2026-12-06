import assert from 'assert';
import { CHECKOUT_ID_STORAGE_KEY, createClientTransactionIdentity, hasSuccessfulCheckoutReceipt } from '../../resources/js/utils/clientTransactionId.js';

function createStorage(initial = {}) {
    const values = new Map(Object.entries(initial));

    return {
        getItem: (key) => values.get(key) ?? null,
        setItem: (key, value) => values.set(key, value),
        values,
    };
}

function test(name, callback) {
    callback();
    console.log(`✓ ${name}`);
}

test('reuses the same persisted UUID after a page refresh', () => {
    const storage = createStorage();
    const firstPage = createClientTransactionIdentity(() => storage, () => 'e0f64b39-9089-4a6d-a553-e797e6f45e99');
    const initialId = firstPage.current();

    const refreshedPage = createClientTransactionIdentity(() => storage, () => '0b74fc02-8c1e-4dce-a9ad-cfd34af24c3d');

    assert.strictEqual(refreshedPage.current(), initialId);
    assert.strictEqual(storage.getItem(CHECKOUT_ID_STORAGE_KEY), initialId);
});

test('keeps the pending UUID until success, then rotates and persists a new UUID', () => {
    const storage = createStorage();
    const identity = createClientTransactionIdentity(() => storage, () => 'e0f64b39-9089-4a6d-a553-e797e6f45e99');
    const pendingId = identity.current();

    // Failed requests and retries read the same ID; only the success handler rotates it.
    assert.strictEqual(identity.current(), pendingId);
    assert.strictEqual(identity.current(), pendingId);

    let nextId = '0b74fc02-8c1e-4dce-a9ad-cfd34af24c3d';
    const afterSuccess = createClientTransactionIdentity(() => storage, () => nextId);
    afterSuccess.current();
    nextId = 'dd3c8d8f-85bf-4e50-9b13-bec7bd6a8cc2';
    const rotatedId = afterSuccess.rotateAfterSuccess();

    assert.notStrictEqual(rotatedId, pendingId);
    assert.strictEqual(storage.getItem(CHECKOUT_ID_STORAGE_KEY), rotatedId);
    assert.strictEqual(createClientTransactionIdentity(() => storage).current(), rotatedId);
});

test('requires a successful response with a receipt before checkout is confirmed', () => {
    assert.strictEqual(hasSuccessfulCheckoutReceipt({ ok: false }, { receipt: {} }), false);
    assert.strictEqual(hasSuccessfulCheckoutReceipt({ ok: true }, {}), false);
    assert.strictEqual(hasSuccessfulCheckoutReceipt({ ok: true }, { receipt: { sale_number: 'SAL/2026/00001' } }), true);
});

test('replaces malformed stored IDs and reports storage failures', () => {
    const storage = createStorage({ [CHECKOUT_ID_STORAGE_KEY]: 'not-a-uuid' });
    const identity = createClientTransactionIdentity(() => storage, () => 'e0f64b39-9089-4a6d-a553-e797e6f45e99');

    assert.strictEqual(identity.current(), 'e0f64b39-9089-4a6d-a553-e797e6f45e99');
    assert.strictEqual(identity.isPersisted(), true);

    const unavailable = createClientTransactionIdentity(() => {
        throw new Error('storage blocked');
    }, () => '0b74fc02-8c1e-4dce-a9ad-cfd34af24c3d');

    assert.strictEqual(unavailable.current(), '0b74fc02-8c1e-4dce-a9ad-cfd34af24c3d');
    assert.strictEqual(unavailable.isPersisted(), false);
});

console.log('4 frontend idempotency tests passed.');
