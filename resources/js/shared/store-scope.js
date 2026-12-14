// Authenticate the endpoint inside the encrypted root. The same personal key
// serves several stores, so a valid MAC alone cannot identify the destination.
export function readRoot(scope, envelope) {
    if (envelope?.scope !== scope || !envelope.data || typeof envelope.data !== 'object' || Array.isArray(envelope.data)) {
        throw new Error('Invalid store scope');
    }
    return envelope.data;
}
