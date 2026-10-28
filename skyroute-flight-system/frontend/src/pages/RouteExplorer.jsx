import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { List, Map as MapIcon, Play, RotateCcw, Square } from 'lucide-react';
import { api } from '../services/api.js';
import RouteMap from '../components/RouteMap.jsx';
import { errorText } from '../components/admin/AdminUI.jsx';
import { durationText } from '../utils/format.js';

// Route explorer: distances between real airport coordinates. Flight and road routes need external providers, so they are marked unavailable.
export default function RouteExplorer() {
  const [airports, setAirports] = useState([]);
  const [filter, setFilter] = useState('');
  const [origin, setOrigin] = useState('DEL');
  const [dest, setDest] = useState('BOM');
  const [compare, setCompare] = useState([]);
  const [route, setRoute] = useState(null);
  const [nearby, setNearby] = useState([]);
  const [comparison, setComparison] = useState([]);
  const [view, setView] = useState('map');
  const [error, setError] = useState('');
  const [playing, setPlaying] = useState(false);
  const [progress, setProgress] = useState(0);

  useEffect(() => {
    api.searchAirports('').then(setAirports).catch((e) => setError(errorText(e)));
  }, []);

  const byCode = useMemo(() => Object.fromEntries(airports.map((a) => [a.iata_code, a])), [airports]);
  const visible = airports.filter((a) => !filter || `${a.iata_code} ${a.city} ${a.name} ${a.state || ''} ${a.country}`.toLowerCase().includes(filter.toLowerCase()));

  useEffect(() => {
    if (!origin || !dest || origin === dest) { setRoute(null); return; }
    setError('');
    api.routes.distance(origin, dest).then(setRoute).catch((e) => { setRoute(null); setError(errorText(e)); });
  }, [origin, dest]);

  useEffect(() => {
    if (origin) api.routes.nearby(origin, 250).then((r) => setNearby(r.airports)).catch(() => setNearby([]));
  }, [origin]);

  useEffect(() => {
    if (!origin || compare.length === 0) { setComparison([]); return; }
    api.routes.compare(origin, compare).then(setComparison).catch((e) => setError(errorText(e)));
  }, [origin, compare.join(',')]); // eslint-disable-line react-hooks/exhaustive-deps

  // Demonstration animation only. It moves a marker along the straight line and does not represent a flight.
  useEffect(() => {
    if (!playing) return undefined;
    let raf;
    let start;
    const step = (t) => {
      if (start === undefined) start = t;
      const p = ((t - start) % 6000) / 6000;
      setProgress(p);
      raf = requestAnimationFrame(step);
    };
    raf = requestAnimationFrame(step);
    return () => cancelAnimationFrame(raf);
  }, [playing]);

  const pick = (code) => {
    if (!origin || (origin && dest)) { setOrigin(code); setDest(''); setRoute(null); return; }
    setDest(code);
  };

  const reset = () => { setOrigin('DEL'); setDest('BOM'); setCompare([]); setPlaying(false); setProgress(0); };

  const points = visible.map((a) => ({
    lat: a.latitude, lon: a.longitude, label: a.iata_code, title: `${a.city} (${a.iata_code}) · ${a.name}`,
    active: a.iata_code === origin || a.iata_code === dest,
  }));

  const position = route && playing ? {
    lat: route.from.lat + (route.to.lat - route.from.lat) * progress,
    lon: route.from.lon + (route.to.lon - route.from.lon) * progress,
  } : null;

  return (
    <>
      <section className="page-hero compact">
        <div className="container">
          <Link className="link-btn light" to="/explore">← Destinations</Link>
          <h1>Route explorer</h1>
          <p className="muted-light">Pick an origin and destination on the map or list. Distances use airport coordinates in the SkyRoute database.</p>
        </div>
      </section>

      <div className="container section explorer">
        <div className="card card-body explorer-side">
          <label className="field stacked" htmlFor="ex-filter">
            <span>Search cities and airports</span>
            <input id="ex-filter" value={filter} onChange={(e) => setFilter(e.target.value)} placeholder="Mumbai, BOM, Kerala" />
          </label>
          <div className="pick-row">
            <label className="field stacked">Origin
              <select value={origin} onChange={(e) => { setOrigin(e.target.value); setCompare(compare.filter((c) => c !== e.target.value)); }}>
                {airports.map((a) => <option key={a.iata_code} value={a.iata_code}>{a.city} ({a.iata_code})</option>)}
              </select>
            </label>
            <label className="field stacked">Destination
              <select value={dest} onChange={(e) => setDest(e.target.value)}>
                <option value="">Choose…</option>
                {airports.filter((a) => a.iata_code !== origin).map((a) => <option key={a.iata_code} value={a.iata_code}>{a.city} ({a.iata_code})</option>)}
              </select>
            </label>
          </div>
          <div className="row-actions">
            <button className="btn btn-ghost-dark small-btn" onClick={reset}><RotateCcw size={14} /> Reset</button>
            <button className="btn btn-ghost-dark small-btn" onClick={() => setView(view === 'map' ? 'list' : 'map')}>
              {view === 'map' ? <><List size={14} /> List view</> : <><MapIcon size={14} /> Map view</>}
            </button>
          </div>

          {error && <div className="form-alert" role="alert">{error}</div>}

          {route && (
            <div className="route-summary" aria-live="polite">
              <h2 className="small-title">{route.from.city} → {route.to.city}</h2>
              <table className="breakdown">
                <tbody>
                  <tr><td>Straight-line distance</td><td className="num">{route.straight_line_km.toLocaleString('en-IN')} km</td></tr>
                  <tr><td>Estimated flight time (model)</td><td className="num">≈ {durationText(route.estimated_flight_minutes)}</td></tr>
                  <tr><td>Flown-route distance</td><td className="num muted">Not configured</td></tr>
                  <tr><td>Road distance and time</td><td className="num muted">Not configured</td></tr>
                </tbody>
              </table>
              <p className="muted small">{route.estimate_basis} Road routing needs a provider. Flown distance needs an aviation data feed.</p>
              <div className="row-actions">
                <Link className="btn btn-primary small-btn" to={`/?from=${origin}&to=${dest}`}>Search flights</Link>
                <button className="btn btn-ghost-dark small-btn" onClick={() => setPlaying(!playing)}>
                  {playing ? <><Square size={14} /> Stop demo</> : <><Play size={14} /> Animate route</>}
                </button>
              </div>
              {playing && <p className="sim-note">Demonstration animation only. Not a flight position.</p>}
            </div>
          )}

          <div>
            <h3 className="small-title">Compare from {origin}</h3>
            <div className="chip-row">
              {airports.filter((a) => a.iata_code !== origin).map((a) => (
                <button key={a.iata_code} className={`chip ${compare.includes(a.iata_code) ? 'on' : ''}`}
                  aria-pressed={compare.includes(a.iata_code)}
                  disabled={!compare.includes(a.iata_code) && compare.length >= 6}
                  onClick={() => setCompare(compare.includes(a.iata_code) ? compare.filter((c) => c !== a.iata_code) : [...compare, a.iata_code])}>
                  {a.iata_code}
                </button>
              ))}
            </div>
            {comparison.length > 0 && (
              <table className="breakdown">
                <thead><tr><th>To</th><th className="num">Straight line</th><th className="num">Est. time</th></tr></thead>
                <tbody>
                  {comparison.map((c) => (
                    <tr key={c.to.iata_code}>
                      <td>{c.to.city} ({c.to.iata_code})</td>
                      <td className="num">{c.straight_line_km.toLocaleString('en-IN')} km</td>
                      <td className="num">≈ {durationText(c.estimated_flight_minutes)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </div>

          {nearby.length > 0 && (
            <div>
              <h3 className="small-title">Nearby airports to {byCode[origin]?.city || origin} (250 km)</h3>
              <ul className="nearby-list">
                {nearby.map((n) => <li key={n.iata_code}>{n.city} ({n.iata_code}) · {n.distance_km} km</li>)}
              </ul>
            </div>
          )}
        </div>

        <div className="explorer-main">
          {view === 'map' ? (
            <RouteMap
              height={560}
              points={points}
              line={route}
              position={position}
              animate={playing}
              fitKey={`${origin}-${dest}-${airports.length}`}
              onPointClick={(p) => pick(p.label)}
              label="Interactive map of Indian and international airports"
            />
          ) : (
            <div className="card card-body">
              <table className="data-table">
                <thead><tr><th>IATA</th><th>City</th><th>Airport</th><th>Country</th><th /></tr></thead>
                <tbody>
                  {visible.map((a) => (
                    <tr key={a.iata_code}>
                      <td>{a.iata_code}</td><td>{a.city}</td><td>{a.name}</td><td>{a.country}</td>
                      <td className="row-actions">
                        <button className="link-btn" onClick={() => setOrigin(a.iata_code)}>Origin</button>
                        <button className="link-btn" onClick={() => setDest(a.iata_code)}>Destination</button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          <p className="muted small">Map tiles © OpenStreetMap contributors. Click a marker to set the next origin, then the destination.</p>
        </div>
      </div>
    </>
  );
}
