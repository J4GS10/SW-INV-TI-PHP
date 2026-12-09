import { describe, expect, it } from 'vitest';
import { formatDate, formatDateTimeValue, formatRelativeDate, formatTime, localDayEndIso, localDayStartIso, monthName } from './dates';

describe('one date format in the application language', () => {
  it('shows a calendar day the same way whatever the input', () => {
    expect(formatDate('2026-12-07', 'es')).toBe('07 dic 2026');
    expect(formatDate('2026-12-07', 'it')).toBe('07 dic 2026');
    expect(formatDate('2026-12-07', 'en')).toBe('Dec 07, 2026');
    expect(formatDate(new Date(2026, 11, 7, 9, 5), 'es')).toBe('07 dic 2026');
  });

  it('a day without time never moves to the previous day by time zone', () => {
    expect(formatDate('2026-01-01', 'es')).toBe('01 ene 2026');
  });

  it('date and time follow the language, not the browser', () => {
    const local = new Date(2026, 11, 7, 22, 41);
    expect(formatDateTimeValue(local, 'it')).toBe('07 dic 2026, 22:41');
    expect(formatTime(local, 'it')).toBe('22:41');
    expect(formatDateTimeValue(local, 'es')).toMatch(/^07 dic 2026, 10:41\sp\.\s?m\.$/);
  });

  it('a backend date-time without a zone is UTC', () => {
    expect(formatDateTimeValue('2026-12-07T12:00:00', 'it')).toBe(formatDateTimeValue(new Date(Date.UTC(2026, 11, 7, 12)), 'it'));
  });

  it('nothing shows a dash and unreadable text is kept', () => {
    expect(formatDate(null, 'es')).toBe('—');
    expect(formatDateTimeValue('', 'es')).toBe('—');
    expect(formatDate('pronto', 'es')).toBe('pronto');
  });

  it('after a week, relative dates become the standard date', () => {
    expect(formatRelativeDate(new Date(2026, 11, 1, 12), 'es', new Date(2026, 11, 20, 12))).toBe('01 dic 2026');
  });

  it('names the month in the application language', () => {
    expect(monthName(3, 'es')).toBe('marzo');
    expect(monthName(3, 'en')).toBe('March');
  });

  it('a day chosen in a filter covers that whole local day, with its zone', () => {
    const start = new Date(localDayStartIso('2026-12-07'));
    const end = new Date(localDayEndIso('2026-12-07'));
    expect(localDayStartIso('2026-12-07')).toMatch(/Z$/);
    expect([start.getDate(), start.getHours(), start.getMinutes()]).toEqual([7, 0, 0]);
    expect([end.getDate(), end.getHours(), end.getMinutes()]).toEqual([7, 23, 59]);
  });
});
