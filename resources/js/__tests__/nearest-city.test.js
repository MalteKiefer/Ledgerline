import { expect, it, vi } from 'vitest';
import { nearestCity } from '../shared/nearest-city';

it('matches a nearby city from local coordinates and localizes the label', async () => {
    const fetch = vi.fn();
    vi.stubGlobal('fetch', fetch);
    try {
        expect(await nearestCity('48.137430', '11.575490', 'de-DE')).toBe('München, Deutschland');
        expect(await nearestCity(48.13743, 11.57549, 'en')).toBe('Munich, Germany');
        expect(await nearestCity(48.13743, 11.57549, 'ru')).toBe('Мюнхен, Германия');
        expect(fetch).not.toHaveBeenCalled();
    } finally { vi.unstubAllGlobals(); }
});

it('does not invent a place for a remote point or missing coordinates', async () => {
    expect(await nearestCity(0, 0)).toBe('');
    expect(await nearestCity(null, 37)).toBe('');
    expect(await nearestCity(' ', 37)).toBe('');
    expect(await nearestCity(91, 181)).toBe('');
});
