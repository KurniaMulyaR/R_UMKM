export const CHECKOUT_ID_STORAGE_KEY = 'rk_pending_checkout_id';

export function hasSuccessfulCheckoutReceipt(response, data) {
    return response?.ok === true && Boolean(data?.receipt);
}

function createUuid() {
    if (globalThis.crypto?.randomUUID) return globalThis.crypto.randomUUID();

    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (char) => {
        const value = Math.floor(Math.random() * 16);
        return (char === 'x' ? value : (value & 0x3) | 0x8).toString(16);
    });
}

function isUuid(value) {
    return typeof value === 'string'
        && /^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(value);
}

export function createClientTransactionIdentity(storageProvider, uuidFactory = createUuid) {
    let id = null;
    let persisted = false;

    function persist(value) {
        try {
            storageProvider().setItem(CHECKOUT_ID_STORAGE_KEY, value);
            persisted = true;
        } catch {
            persisted = false;
        }
    }

    function current() {
        if (id) return id;

        try {
            const storage = storageProvider();
            const saved = storage.getItem(CHECKOUT_ID_STORAGE_KEY);
            if (isUuid(saved)) {
                id = saved;
                persisted = true;
                return id;
            }
        } catch {
            persisted = false;
        }

        id = uuidFactory();
        persist(id);

        return id;
    }

    function rotateAfterSuccess() {
        id = uuidFactory();
        persist(id);

        return id;
    }

    return {
        current,
        rotateAfterSuccess,
        isPersisted: () => persisted,
    };
}
