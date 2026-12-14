export const SCHOOL_COUNTRIES = ['DE', 'AT'];

// Subdivision codes + display names per country.
export const SCHOOL_REGIONS = {
    DE: [
        { code: 'DE-BW', name: 'Baden-Württemberg' },
        { code: 'DE-BY', name: 'Bayern' },
        { code: 'DE-BE', name: 'Berlin' },
        { code: 'DE-BB', name: 'Brandenburg' },
        { code: 'DE-HB', name: 'Bremen' },
        { code: 'DE-HH', name: 'Hamburg' },
        { code: 'DE-HE', name: 'Hessen' },
        { code: 'DE-MV', name: 'Mecklenburg-Vorpommern' },
        { code: 'DE-NI', name: 'Niedersachsen' },
        { code: 'DE-NW', name: 'Nordrhein-Westfalen' },
        { code: 'DE-RP', name: 'Rheinland-Pfalz' },
        { code: 'DE-SL', name: 'Saarland' },
        { code: 'DE-SN', name: 'Sachsen' },
        { code: 'DE-ST', name: 'Sachsen-Anhalt' },
        { code: 'DE-SH', name: 'Schleswig-Holstein' },
        { code: 'DE-TH', name: 'Thüringen' },
    ],
    AT: [
        { code: 'AT-1', name: 'Burgenland' },
        { code: 'AT-2', name: 'Kärnten' },
        { code: 'AT-3', name: 'Niederösterreich' },
        { code: 'AT-4', name: 'Oberösterreich' },
        { code: 'AT-5', name: 'Salzburg' },
        { code: 'AT-6', name: 'Steiermark' },
        { code: 'AT-7', name: 'Tirol' },
        { code: 'AT-8', name: 'Vorarlberg' },
        { code: 'AT-9', name: 'Wien' },
    ],
};

export function regionName(country, code) {
    return (SCHOOL_REGIONS[country] || []).find((r) => r.code === code)?.name || code;
}
