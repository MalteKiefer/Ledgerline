import { afterEach, expect, it, vi } from 'vitest';

afterEach(() => {
    vi.unstubAllGlobals();
    vi.resetModules();
});

it.each([
    ['en', 'Language', 'Separator'],
    ['de', 'Sprache', 'Trennzeichen'],
    ['ru', 'Язык', 'Разделитель'],
])('localizes passphrase controls in %s', async (locale, language, separator) => {
    vi.stubGlobal('chrome', { i18n: { getUILanguage: () => locale } });
    const { t } = await import('./i18n.js');
    expect(t('gen.language')).toBe(language);
    expect(t('gen.separator')).toBe(separator);
});
