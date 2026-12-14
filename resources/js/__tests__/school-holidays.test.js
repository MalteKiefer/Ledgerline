import calendar from '../components/calendar.js';
import { describe, it, expect, vi } from 'vitest';
import { regionName, SCHOOL_REGIONS } from '../shared/school-holidays.js';

describe('school-holidays', () => {
    it('imports regional events from a local file without opening a website', async () => {
        const page = Object.assign(calendar({ schoolLabel: 'Holidays' }), { state: 'ready', _save: vi.fn() });
        page.schoolForm.region = 'DE-BY';
        page._subForm.name = 'Unrelated draft';
        const text = 'BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20261224\r\nSUMMARY:Winter\r\nEND:VEVENT\r\nEND:VCALENDAR';
        await page.addSchoolHolidays(new File([text], 'regional.ics'));
        expect(page.subscriptions[0].name).toBe('Holidays Bayern');
        expect(page._subRaw[0].title).toBe('Winter');
        expect(page._subForm.name).toBe('Unrelated draft');
        expect(page._save).toHaveBeenCalledOnce();
    });

    it('resolves region names', () => {
        expect(regionName('DE', 'DE-BY')).toBe('Bayern');
        expect(regionName('AT', 'AT-9')).toBe('Wien');
        expect(regionName('DE', 'DE-XX')).toBe('DE-XX');
        expect(SCHOOL_REGIONS.DE).toHaveLength(16);
    });
});
