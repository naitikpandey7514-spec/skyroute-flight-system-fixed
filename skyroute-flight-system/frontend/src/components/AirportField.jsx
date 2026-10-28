import { useEffect, useMemo, useRef, useState } from 'react';
import { MapPin } from 'lucide-react';

// Searchable airport picker. Matches name, city, IATA code, state, and country.
export default function AirportField({ id, label, valueCode, onSelect, airports, error, placeholder }) {
  const selected = airports.find((a) => a.iata_code === valueCode);
  const [query, setQuery] = useState('');
  const [open, setOpen] = useState(false);
  const wrapRef = useRef(null);

  // Keep the visible text in sync when the value is changed from outside (e.g. swap button).
  useEffect(() => {
    setQuery(selected ? `${selected.city} (${selected.iata_code})` : '');
  }, [selected?.iata_code]); // eslint-disable-line react-hooks/exhaustive-deps

  const results = useMemo(() => {
    const q = query.trim().toLowerCase();
    if (!q || (selected && query === `${selected.city} (${selected.iata_code})`)) return airports.slice(0, 8);
    return airports
      .filter((a) =>
        [a.name, a.city, a.iata_code, a.state, a.country]
          .filter(Boolean)
          .some((field) => field.toLowerCase().includes(q))
      )
      .slice(0, 8);
  }, [query, airports, selected]);

  useEffect(() => {
    const onClick = (e) => { if (wrapRef.current && !wrapRef.current.contains(e.target)) setOpen(false); };
    document.addEventListener('mousedown', onClick);
    return () => document.removeEventListener('mousedown', onClick);
  }, []);

  return (
    <div className={`field ${error ? 'has-error' : ''}`} ref={wrapRef}>
      <label htmlFor={id}>{label}</label>
      <input
        id={id}
        type="text"
        autoComplete="off"
        placeholder={placeholder}
        value={query}
        aria-invalid={Boolean(error)}
        aria-describedby={error ? `${id}-err` : undefined}
        onFocus={() => setOpen(true)}
        onChange={(e) => { setQuery(e.target.value); setOpen(true); }}
        onKeyDown={(e) => { if (e.key === 'Escape') setOpen(false); }}
      />
      <div className="field-hint" style={{ display: 'flex', alignItems: 'center', gap: 4 }}>
        <MapPin size={12} />{selected ? `${selected.name}${selected.country ? ', ' + selected.country : ''}` : 'Search city, airport, code or state'}
      </div>
      {error && <div className="field-error" id={`${id}-err`}>{error}</div>}
      {open && results.length > 0 && (
        <ul className="airport-menu" role="listbox" aria-label={`${label} suggestions`}>
          {results.map((a) => (
            <li key={a.iata_code}>
              <button
                type="button"
                role="option"
                aria-selected={a.iata_code === valueCode}
                onMouseDown={(e) => e.preventDefault()}
                onClick={() => { onSelect(a.iata_code); setOpen(false); }}
              >
                <span className="code">{a.iata_code}</span>
                {a.city}
                <span className="meta">{a.name}{a.state ? ` · ${a.state}` : ''} · {a.country}</span>
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
