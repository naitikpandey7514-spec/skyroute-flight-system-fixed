import { describe, it, expect } from 'vitest';
import { cleanParams, durationText, money, stopsText } from '../utils/format.js';

describe('formatting helpers', () => {
  it('formats durations', () => expect(durationText(125)).toBe('2h 05m'));
  it('describes stops', () => {
    expect(stopsText(0)).toBe('Non-stop');
    expect(stopsText(2)).toBe('2 stops');
  });
  it('drops empty query values', () => {
    expect(cleanParams({ a: 1, b: '', c: undefined, d: null, e: 0 })).toEqual({ a: 1, e: 0 });
  });
  it('formats rupees with grouping', () => expect(money(1000)).toContain('1,000'));
});
