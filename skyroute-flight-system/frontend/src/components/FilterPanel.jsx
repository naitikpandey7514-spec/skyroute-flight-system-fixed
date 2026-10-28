import { useEffect, useState } from 'react';
import { BAND_LABELS, money } from '../utils/format.js';

// Controlled by URL parameters. Each change calls onChange with the parameters to update.
export default function FilterPanel({ facets, applied, onChange, onReset }) {
  const [priceMin, setPriceMin] = useState(applied.min_price ?? '');
  const [priceMax, setPriceMax] = useState(applied.max_price ?? '');
  const [priceError, setPriceError] = useState('');

  useEffect(() => {
    setPriceMin(applied.min_price ?? '');
    setPriceMax(applied.max_price ?? '');
  }, [applied.min_price, applied.max_price]);

  const toggleList = (key, value, list) => {
    const next = list.includes(value) ? list.filter((v) => v !== value) : [...list, value];
    onChange({ [key]: next.join(',') });
  };

  const applyPrice = (e) => {
    e.preventDefault();
    setPriceError('');
    const min = priceMin === '' ? '' : Number(priceMin);
    const max = priceMax === '' ? '' : Number(priceMax);
    if ((min !== '' && min < 0) || (max !== '' && max < 0)) return setPriceError('Enter amounts of zero or more.');
    if (min !== '' && max !== '' && max < min) return setPriceError('Maximum must be at least the minimum.');
    onChange({ min_price: min, max_price: max });
  };

  const stopOptions = [
    ['any', 'Any', (facets.stops?.nonstop ?? 0) + (facets.stops?.connecting ?? 0)],
    ['nonstop', 'Non-stop only', facets.stops?.nonstop ?? 0],
    ['connecting', 'With stops', facets.stops?.connecting ?? 0],
  ];
  const selectedAirlines = applied.airlines ? applied.airlines.split(',') : [];
  const selectedBands = applied.departure_bands ? applied.departure_bands.split(',') : [];
  const hasFilters = applied.stops !== 'any' || selectedAirlines.length || selectedBands.length
    || applied.min_price !== '' || applied.max_price !== '';

  return (
    <aside className="filters card card-body" aria-label="Filter flights">
      <div className="filters-head">
        <h2>Filters</h2>
        {hasFilters && <button className="link-btn" onClick={onReset}>Reset all</button>}
      </div>

      <fieldset>
        <legend>Stops</legend>
        {stopOptions.map(([value, label, count]) => (
          <label className="check-row" key={value}>
            <input type="radio" name="stops" value={value} checked={applied.stops === value}
              onChange={() => onChange({ stops: value })} />
            <span>{label}</span><span className="count">{count}</span>
          </label>
        ))}
      </fieldset>

      <fieldset>
        <legend>Departure time</legend>
        {Object.entries(BAND_LABELS).map(([key, label]) => (
          <label className="check-row" key={key}>
            <input type="checkbox" checked={selectedBands.includes(key)}
              onChange={() => toggleList('departure_bands', key, selectedBands)} />
            <span>{label}</span><span className="count">{facets.departure_bands?.[key] ?? 0}</span>
          </label>
        ))}
      </fieldset>

      <fieldset>
        <legend>Airlines</legend>
        {(facets.airlines ?? []).length === 0 && <p className="muted small">No airlines match this search.</p>}
        {(facets.airlines ?? []).map((a) => (
          <label className="check-row" key={a.code}>
            <input type="checkbox" checked={selectedAirlines.includes(a.code)}
              onChange={() => toggleList('airlines', a.code, selectedAirlines)} />
            <span>{a.name}</span><span className="count">{a.count}</span>
          </label>
        ))}
      </fieldset>

      <fieldset>
        <legend>Price per adult (₹)</legend>
        {facets.price && (
          <p className="muted small">Range {money(facets.price.min)} – {money(facets.price.max)}</p>
        )}
        <form className="price-form" onSubmit={applyPrice} noValidate>
          <input type="number" min="0" inputMode="numeric" aria-label="Minimum price" placeholder="Min"
            value={priceMin} onChange={(e) => setPriceMin(e.target.value)} />
          <input type="number" min="0" inputMode="numeric" aria-label="Maximum price" placeholder="Max"
            value={priceMax} onChange={(e) => setPriceMax(e.target.value)} />
          <button className="btn btn-ghost-dark" type="submit">Apply</button>
        </form>
        {priceError && <div className="field-error">{priceError}</div>}
      </fieldset>
    </aside>
  );
}
