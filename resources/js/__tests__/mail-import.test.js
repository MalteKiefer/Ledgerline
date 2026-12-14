import { describe, it, expect } from 'vitest';
import sodium from 'libsodium-wrappers-sumo';
import { Vault } from '../vault.js';
import { mlkemKeypair } from '../shared/pq-kem.js';
import { sealEml } from '../shared/mail-import.js';

async function identity() {
    await sodium.ready;
    const pair = sodium.crypto_box_keypair();
    const { ek, seed } = await mlkemKeypair();
    return {
        ...Vault, vk: sodium.randombytes_buf(32),
        _idKeys: {
            pub: sodium.to_base64(pair.publicKey, sodium.base64_variants.ORIGINAL),
            sk: pair.privateKey, mlkemEk: ek, mlkemSeed: seed,
        },
    };
}

const raw = 'From: Alice <private@example.com>\r\nSubject: confidential\r\n\r\nbody ✓';
const eml = () => new File([raw], 'personal-mail.eml');

describe('client mail import', () => {
    it('sends only opaque fields and opens byte for byte with the owner identity', async () => {
        const owner = await identity();
        const form = await sealEml(eml(), owner);
        expect([...form.keys()]).toEqual(['file', 'sealed_key', 'dedup']);
        expect(form.get('file').name).toBe('sealed.bin');
        const bytes = await form.get('file').arrayBuffer();
        expect(new TextDecoder().decode(bytes)).not.toContain('private@example.com');
        const opened = await owner.decryptMailBlob(form.get('sealed_key'), bytes);
        expect(new TextDecoder().decode(opened)).toBe(raw);
        expect(form.get('dedup')).toMatch(/^[a-f0-9]{64}$/);
        expect((await sealEml(eml(), owner)).get('dedup')).toBe(form.get('dedup'));
        expect((await sealEml(eml(), await identity())).get('dedup')).not.toBe(form.get('dedup'));
    });

    it('rejects a replaced public identity, locked vault and invalid input', async () => {
        const owner = await identity();
        owner._idKeys.pub = (await identity())._idKeys.pub;
        await expect(sealEml(eml(), owner)).rejects.toThrow();
        await expect(sealEml(new File(['not a message'], 'bad.eml'), owner)).rejects.toThrow();
        owner.vk = null;
        await expect(sealEml(eml(), owner)).rejects.toThrow();
    });
});
