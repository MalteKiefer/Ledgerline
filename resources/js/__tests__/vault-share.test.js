import { describe, it, expect } from 'vitest';
import { VaultShareCrypto } from '../vault';

describe('VaultShareCrypto', () => {
    describe('wrap/unwrap round-trip', () => {
        it('recovers the vault key after wrap→unwrap with the same keypair', async () => {
            const id = await VaultShareCrypto.newIdentity();
            const vk = await VaultShareCrypto.newVaultKey();
            const wrapped = await VaultShareCrypto.wrapVaultKeyFor(vk, id.pub, id.mlkemEk, 'test');
            const recovered = await VaultShareCrypto.unwrapVaultKey(wrapped, id.sk, id.mlkemSeed, 'test');
            expect(recovered).toBe(vk);
        });

        it('produces a wrapped ciphertext distinct from the plaintext key', async () => {
            const id = await VaultShareCrypto.newIdentity();
            const vk = await VaultShareCrypto.newVaultKey();
            const wrapped = await VaultShareCrypto.wrapVaultKeyFor(vk, id.pub, id.mlkemEk, 'test');
            expect(wrapped).not.toBe(vk);
            // v3 hybrid envelope: a suite-tagged JSON string {suite,epk,kem_ct,c,n},
            // far larger than the raw key and carrying the ML-KEM ciphertext.
            const env = JSON.parse(wrapped);
            expect(env.suite).toBe(1);
            expect(env.kem_ct.length).toBeGreaterThan(0);
            expect(wrapped.length).toBeGreaterThan(vk.length);
        });
    });

    describe('fingerprint', () => {
        it('binds the post quantum half even if the classical key is unchanged', async () => {
            const a = await VaultShareCrypto.newIdentity();
            const b = await VaultShareCrypto.newIdentity();
            expect(await VaultShareCrypto.fingerprint(a.pub, a.mlkemEk))
                .not.toBe(await VaultShareCrypto.fingerprint(a.pub, b.mlkemEk));
            await expect(VaultShareCrypto.fingerprint(a.pub, '')).rejects.toThrow();
        });
        it('is deterministic: same public key always produces the same fingerprint', async () => {
            const id = await VaultShareCrypto.newIdentity();
            const fp1 = await VaultShareCrypto.fingerprint(id.pub, id.mlkemEk);
            const fp2 = await VaultShareCrypto.fingerprint(id.pub, id.mlkemEk);
            expect(fp1).toBe(fp2);
        });

        it('produces a 32-character lowercase hex string (16 bytes)', async () => {
            const id = await VaultShareCrypto.newIdentity();
            const fp = await VaultShareCrypto.fingerprint(id.pub, id.mlkemEk);
            expect(fp).toHaveLength(32);
            expect(fp).toMatch(/^[0-9a-f]+$/);
        });

        it('produces different fingerprints for different public keys', async () => {
            const id1 = await VaultShareCrypto.newIdentity();
            const id2 = await VaultShareCrypto.newIdentity();
            const fp1 = await VaultShareCrypto.fingerprint(id1.pub, id1.mlkemEk);
            const fp2 = await VaultShareCrypto.fingerprint(id2.pub, id2.mlkemEk);
            expect(fp1).not.toBe(fp2);
        });

        it('server-fingerprint mismatch is detectable: computed fp differs from fp of a different key', async () => {
            // Simulates the recovery-branch guard in Vault.ensureIdentityKeys():
            // if a server returns public_key A but fingerprint field computed from key B,
            // recomputing fingerprint(A) will not equal fingerprint(B).
            const real = await VaultShareCrypto.newIdentity();
            const substitute = await VaultShareCrypto.newIdentity();
            const realFp = await VaultShareCrypto.fingerprint(real.pub, real.mlkemEk);
            const computedFp = await VaultShareCrypto.fingerprint(substitute.pub, substitute.mlkemEk);
            expect(computedFp).not.toBe(realFp);
        });
    });

    describe('wrong keypair cannot unwrap', () => {
        it('throws when a different keypair tries to unwrap', async () => {
            const owner = await VaultShareCrypto.newIdentity();
            const attacker = await VaultShareCrypto.newIdentity();
            const vk = await VaultShareCrypto.newVaultKey();
            const wrapped = await VaultShareCrypto.wrapVaultKeyFor(vk, owner.pub, owner.mlkemEk, 'test');
            await expect(
                VaultShareCrypto.unwrapVaultKey(wrapped, attacker.sk, attacker.mlkemSeed, 'test'),
            ).rejects.toThrow();
        });
    });

    describe('sealVaultManifest / openVaultManifest', () => {
        it('round-trips an arbitrary object', async () => {
            const id = await VaultShareCrypto.newIdentity();
            // Derive a raw key bytes: unwrap a freshly wrapped key to get Uint8Array
            const vkB64 = await VaultShareCrypto.newVaultKey();
            const wrapped = await VaultShareCrypto.wrapVaultKeyFor(vkB64, id.pub, id.mlkemEk, 'test');
            const recoveredB64 = await VaultShareCrypto.unwrapVaultKey(wrapped, id.sk, id.mlkemSeed, 'test');
            // Convert base64 vault key to raw bytes for sealVaultManifest
            // We need raw bytes — use atob + Uint8Array
            const vkBytes = Uint8Array.from(atob(recoveredB64), (c) => c.charCodeAt(0));

            const obj = { items: ['a', 'b', 'c'], count: 3, nested: { x: true } };
            const sealed = await VaultShareCrypto.sealVaultManifest(obj, vkBytes);
            const opened = await VaultShareCrypto.openVaultManifest(sealed, vkBytes);
            expect(opened).toEqual(obj);
        });

        it('applies the 4096-byte Padmé floor: two small objects seal to the same bucket length', async () => {
            const id = await VaultShareCrypto.newIdentity();
            const vkB64 = await VaultShareCrypto.newVaultKey();
            const wrapped = await VaultShareCrypto.wrapVaultKeyFor(vkB64, id.pub, id.mlkemEk, 'test');
            const recoveredB64 = await VaultShareCrypto.unwrapVaultKey(wrapped, id.sk, id.mlkemSeed, 'test');
            const vkBytes = Uint8Array.from(atob(recoveredB64), (c) => c.charCodeAt(0));

            const small1 = { a: 1 };
            const small2 = { b: 2, c: [1, 2, 3] };

            const sealed1 = await VaultShareCrypto.sealVaultManifest(small1, vkBytes);
            const sealed2 = await VaultShareCrypto.sealVaultManifest(small2, vkBytes);

            // Both small objects hit the 4096-floor bucket; their ciphertext JSON
            // strings should be the same length (same padded plaintext size).
            expect(sealed1.length).toBe(sealed2.length);
        });

        it('the sealed ciphertext is at least 4096 bytes of plaintext', async () => {
            const id = await VaultShareCrypto.newIdentity();
            const vkB64 = await VaultShareCrypto.newVaultKey();
            const wrapped = await VaultShareCrypto.wrapVaultKeyFor(vkB64, id.pub, id.mlkemEk, 'test');
            const recoveredB64 = await VaultShareCrypto.unwrapVaultKey(wrapped, id.sk, id.mlkemSeed, 'test');
            const vkBytes = Uint8Array.from(atob(recoveredB64), (c) => c.charCodeAt(0));

            const sealed = await VaultShareCrypto.sealVaultManifest({ tiny: true }, vkBytes);
            const { c } = JSON.parse(sealed);
            // The base64-decoded ciphertext is plaintext_len + MACBYTES (16) + NONCEBYTES (24)
            // At minimum plaintext is 4096 bytes padded
            const ciphertextBytes = atob(c).length;
            expect(ciphertextBytes).toBeGreaterThanOrEqual(4096);
        });
    });
});
