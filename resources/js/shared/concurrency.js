// Treat unavailable browser hints as a midrange device. Keep a core for the UI.
export function adaptiveConcurrency(max = 4) {
    const { hardwareConcurrency = 4, deviceMemory = 4, connection } = globalThis.navigator || {};
    if (connection?.saveData || /^(slow-)?2g$/.test(connection?.effectiveType)) return 1;
    return Math.max(1, Math.min(max, Math.floor(hardwareConcurrency / 2), Math.floor(deviceMemory / 2)));
}

// FIFO reservations cover concurrent batches as well as workers in one batch.
export function createLanePool(limit) {
    let available = limit;
    const queue = [];
    return async task => {
        if (available) available--;
        else await new Promise(resolve => queue.push(resolve));
        try { return await task(); }
        finally {
            if (queue.length) queue.shift()();
            else available++;
        }
    };
}
