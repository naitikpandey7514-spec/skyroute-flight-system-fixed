import { describe, it, expect } from 'vitest';
import { validateSearch } from '../components/FlightSearchPanel.jsx';

const base = { tripType: 'oneway', from: 'DEL', to: 'BOM', depart: '2099-01-10', ret: '', adults: 1, children: 0, infants: 0 };

describe('flight search validation', () => {
  it('accepts a valid one-way search', () => expect(validateSearch(base)).toEqual({}));
  it('rejects the same origin and destination', () => expect(validateSearch({ ...base, to: 'DEL' }).to).toMatch(/different/));
  it('rejects past departure dates', () => expect(validateSearch({ ...base, depart: '2000-01-01' }).depart).toBeTruthy());
  it('rejects a return before departure', () => expect(validateSearch({ ...base, tripType: 'roundtrip', ret: '2099-01-01' }).ret).toBeTruthy());
  it('caps travellers at nine', () => expect(validateSearch({ ...base, adults: 6, children: 4 }).passengers).toBeTruthy());
  it('needs at least one adult', () => expect(validateSearch({ ...base, adults: 0 }).adults).toBeTruthy());
  it('requires infants to have an adult', () => expect(validateSearch({ ...base, infants: 2 }).infants).toBeTruthy());
});
