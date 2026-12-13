const databases = new Map<string, Promise<IDBDatabase>>();

function openDatabase(userId: number, storeUuid?: string): Promise<IDBDatabase> {
    const name = storeUuid
        ? `ca-pos-offline-${userId}-${storeUuid}`
        : `ca-pos-offline-${userId}`;
    const existing = databases.get(name);
    if (existing) return existing;

    const opening = new Promise<IDBDatabase>((resolve, reject) => {
        if (!('indexedDB' in window)) {
            reject(new Error('This browser does not support local POS storage.'));
            return;
        }

        const request = window.indexedDB.open(name, 1);
        request.onupgradeneeded = () => {
            request.result.createObjectStore('pos-state');
        };
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error ?? new Error('Could not open local POS storage.'));
    });

    databases.set(name, opening);
    return opening;
}

function transactionComplete(transaction: IDBTransaction): Promise<void> {
    return new Promise((resolve, reject) => {
        transaction.oncomplete = () => resolve();
        transaction.onerror = () => reject(transaction.error ?? new Error('Local POS storage failed.'));
        transaction.onabort = () => reject(transaction.error ?? new Error('Local POS storage was interrupted.'));
    });
}

async function readState<T>(userId: number, storeUuid?: string): Promise<T | null> {
    const database = await openDatabase(userId, storeUuid);
    const transaction = database.transaction('pos-state', 'readonly');
    const completion = transactionComplete(transaction);
    const request = transaction.objectStore('pos-state').get('state');
    const value = await new Promise<T | null>((resolve, reject) => {
        request.onsuccess = () => resolve((request.result as T | undefined) ?? null);
        request.onerror = () => reject(request.error ?? new Error('Could not read local POS data.'));
    });
    await completion;
    return value;
}

export async function loadOfflinePosState<T>(
    userId: number,
    storeUuid: string,
    migrateLegacyState: boolean,
): Promise<T | null> {
    const state = await readState<T>(userId, storeUuid);
    if (state !== null || !migrateLegacyState) return state;

    const legacyState = await readState<T>(userId);
    if (legacyState !== null) {
        await saveOfflinePosState(userId, storeUuid, legacyState);
    }

    return legacyState;
}

export async function saveOfflinePosState<T>(userId: number, storeUuid: string, state: T): Promise<void> {
    const database = await openDatabase(userId, storeUuid);
    const transaction = database.transaction('pos-state', 'readwrite');
    const completion = transactionComplete(transaction);
    transaction.objectStore('pos-state').put(state, 'state');
    await completion;
}
