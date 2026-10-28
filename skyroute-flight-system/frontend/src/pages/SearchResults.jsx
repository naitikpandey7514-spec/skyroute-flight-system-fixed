import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { ArrowLeftRight, SlidersHorizontal } from 'lucide-react';
import { api } from '../services/api.js';
import FilterPanel from '../components/FilterPanel.jsx';
import FlightCard from '../components/FlightCard.jsx';
import { CABIN_LABELS, cleanParams, dateIn } from '../utils/format.js';

const SORTS = [
  ['fare', 'Lowest fare'],
  ['departure', 'Earliest departure'],
  ['duration', 'Shortest duration'],
  ['airline', 'Airline (A–Z)'],
];
const FILTER_KEYS = ['stops', 'airlines', 'min_price', 'max_price', 'departure_bands', 'sort', 'page'];
const PARTY_KEYS = ['cabin', 'adults', 'children', 'infants'];
const EMPTY_LEG = { loading: false, error: '', items: [], meta: null };

export default function SearchResults() {
  const [params, setParams] = useSearchParams();
  const [mobileFilters, setMobileFilters] = useState(false);
  const [outbound, setOutbound] = useState(EMPTY_LEG);
  const [inbound, setInbound] = useState(EMPTY_LEG);

  const from = params.get('from') || '';
  const to = params.get('to') || '';
  const depart = params.get('depart') || params.get('date') || '';
  const ret = params.get('return') || '';
  const isRoundTrip = params.get('trip') === 'roundtrip' && Boolean(ret);

  // Build the API query from the URL, so filters, sorting, and paging survive refresh and back navigation.
  const apiQuery = (extra) => cleanParams({
    ...Object.fromEntries(PARTY_KEYS.map((k) => [k, params.get(k) || undefined])),
    ...Object.fromEntries(FILTER_KEYS.map((k) => [k, params.get(k) || undefined])),
    ...extra,
  });

  const key = params.toString();
  useEffect(() => {
    if (!from || !to || !depart) return;
    let cancelled = false;

    setOutbound((s) => ({ ...s, loading: true, error: '' }));
    api.flights.search(apiQuery({ from, to, date: depart }))
      .then((res) => { if (!cancelled) setOutbound({ loading: false, error: '', items: res.data, meta: res.meta }); })
      .catch((err) => { if (!cancelled) setOutbound({ ...EMPTY_LEG, error: err.message }); });

    if (isRoundTrip) {
      setInbound((s) => ({ ...s, loading: true, error: '' }));
      api.flights.search(apiQuery({ from: to, to: from, date: ret }))
        .then((res) => { if (!cancelled) setInbound({ loading: false, error: '', items: res.data, meta: res.meta }); })
        .catch((err) => { if (!cancelled) setInbound({ ...EMPTY_LEG, error: err.message }); });
    } else {
      setInbound(EMPTY_LEG);
    }
    return () => { cancelled = true; };
  }, [key]); // eslint-disable-line react-hooks/exhaustive-deps

  const updateParams = (patch) => {
    const next = new URLSearchParams(params);
    Object.entries(patch).forEach(([k, v]) => {
      if (v === '' || v === undefined || v === null || v === 'any' && k === 'stops') next.delete(k);
      else next.set(k, String(v));
    });
    if (!('page' in patch)) next.delete('page');
    setParams(next);
  };

  const applied = {
    stops: params.get('stops') || 'any',
    airlines: params.get('airlines') || '',
    departure_bands: params.get('departure_bands') || '',
    min_price: params.get('min_price') || '',
    max_price: params.get('max_price') || '',
    sort: params.get('sort') || 'fare',
  };

  const resetFilters = () => {
    const next = new URLSearchParams(params);
    ['stops', 'airlines', 'departure_bands', 'min_price', 'max_price', 'page'].forEach((k) => next.delete(k));
    setParams(next);
  };

  const swap = () => {
    const next = new URLSearchParams(params);
    next.set('from', to);
    next.set('to', from);
    setParams(next);
  };

  if (!from || !to || !depart) {
    return (
      <div className="container section">
        <div className="card card-body">
          <h1 className="section-title">Search for a flight</h1>
          <p className="muted">Choose an origin, destination, and date to see flights.</p>
          <Link className="btn btn-primary" to="/">Go to search</Link>
        </div>
      </div>
    );
  }

  const cabin = params.get('cabin') || 'economy';
  // Context passed to flight detail pages so the booking flow knows the trip type and the other leg.
  const detailParams = cleanParams({
    ...Object.fromEntries(PARTY_KEYS.map((k) => [k, params.get(k) || undefined])),
    trip: params.get('trip') || undefined,
    from, to, depart,
    return: ret || undefined,
    out: params.get('out') || undefined,
  });
  // When an outbound flight is already chosen (out=ID), this page lists return flights for the reverse route.
  const returnPick = Boolean(params.get('out'));

  return (
    <>
      <section className="page-hero compact">
        <div className="container">
          <div className="summary-row">
            <div>
              <span className="status-pill">Demo inventory</span>
              <h1>{from} → {to}{isRoundTrip ? ` → ${from}` : ''}</h1>
              <p className="muted-light">
                {dateIn(`${depart}T12:00:00+05:30`, 'Asia/Kolkata')}
                {isRoundTrip && ` · return ${dateIn(`${ret}T12:00:00+05:30`, 'Asia/Kolkata')}`}
                {' · '}{params.get('adults') || 1} adult{(params.get('adults') || 1) > 1 ? 's' : ''}
                {params.get('children') > 0 && `, ${params.get('children')} child`}
                {params.get('infants') > 0 && `, ${params.get('infants')} infant`}
              </p>
            </div>
            <div className="summary-actions">
              <button className="btn btn-ghost" onClick={swap} aria-label="Swap origin and destination">
                <ArrowLeftRight size={16} /> Swap
              </button>
              <select aria-label="Cabin class" value={cabin} onChange={(e) => updateParams({ cabin: e.target.value })}>
                {Object.entries(CABIN_LABELS).map(([v, l]) => <option key={v} value={v}>{l}</option>)}
              </select>
              <Link className="btn btn-light" to={`/?${new URLSearchParams(Object.fromEntries(
                Object.entries({ from, to, depart, return: ret, trip: isRoundTrip ? 'roundtrip' : 'oneway', ...detailParams })
                  .filter(([, v]) => v)
              ))}`}>Modify search</Link>
            </div>
          </div>
        </div>
      </section>

      <div className="container section results-layout">
        {returnPick && (
          <div className="form-success full-row" role="status">
            Outbound flight selected. Choose your return flight below.
          </div>
        )}
        <div className="mobile-only">
          <button className="btn btn-ghost-dark btn-block" aria-expanded={mobileFilters}
            onClick={() => setMobileFilters((v) => !v)}>
            <SlidersHorizontal size={16} /> {mobileFilters ? 'Hide filters' : 'Show filters'}
          </button>
        </div>

        <div className={`filters-col ${mobileFilters ? 'open' : ''}`}>
          <FilterPanel
            facets={outbound.meta?.facets ?? {}}
            applied={applied}
            onChange={updateParams}
            onReset={resetFilters}
          />
        </div>

        <div className="results-col">
          <div className="results-toolbar">
            <span className="muted">
              {outbound.loading ? 'Searching…' : outbound.meta ? `${outbound.meta.total} flight${outbound.meta.total === 1 ? '' : 's'} found` : ''}
            </span>
            <label className="sort-label">
              Sort by
              <select value={applied.sort} onChange={(e) => updateParams({ sort: e.target.value })}>
                {SORTS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
              </select>
            </label>
          </div>

          <LegSection
            title={returnPick ? `Return · ${from} → ${to}` : `Outbound · ${from} → ${to}`}
            subtitle={dateIn(`${depart}T12:00:00+05:30`, 'Asia/Kolkata')}
            leg={outbound}
            legName={returnPick ? 'return' : 'outbound'}
            detailParams={detailParams}
            page={Number(params.get('page') || 1)}
            onPage={(p) => updateParams({ page: p })}
          />

          {isRoundTrip && (
            <LegSection
              title={`Return · ${to} → ${from}`}
              subtitle={dateIn(`${ret}T12:00:00+05:30`, 'Asia/Kolkata')}
              leg={inbound}
              legName="return"
              detailParams={detailParams}
              page={1}
              onPage={() => {}}
            />
          )}
        </div>
      </div>
    </>
  );
}

function LegSection({ title, subtitle, leg, legName, detailParams, page, onPage }) {
  return (
    <section className="leg" aria-labelledby={`leg-${legName}`}>
      <div className="leg-head">
        <h2 id={`leg-${legName}`}>{title}</h2>
        <span className="muted small">{subtitle}</span>
      </div>

      {leg.error && <div className="form-alert" role="alert">{leg.error}</div>}
      {leg.loading && <div className="skeleton" role="status" aria-label="Loading flights" />}

      {!leg.loading && !leg.error && leg.meta && leg.items.length === 0 && (
        <div className="empty-state">
          <h3>No flights match these filters</h3>
          <p className="muted">
            {leg.meta.hidden_sold_out > 0
              ? `${leg.meta.hidden_sold_out} flight(s) on this route do not have enough seats for your party.`
              : 'Try another date, relax your filters, or change the cabin class.'}
          </p>
          <p className="muted small">Demo schedule covers 26 October to 1 November 2026.</p>
        </div>
      )}

      {!leg.loading && leg.items.map((f) => (
        <FlightCard key={f.id} flight={f} detailParams={detailParams} leg={legName} />
      ))}

      {leg.meta && leg.meta.total_pages > 1 && (
        <nav className="pager" aria-label={`${legName} pages`}>
          <button className="btn btn-ghost-dark" disabled={page <= 1} onClick={() => onPage(page - 1)}>Previous</button>
          <span className="muted small">Page {page} of {leg.meta.total_pages}</span>
          <button className="btn btn-ghost-dark" disabled={page >= leg.meta.total_pages} onClick={() => onPage(page + 1)}>Next</button>
        </nav>
      )}

      {leg.meta && <p className="muted small demo-note">{leg.meta.demo_notice}</p>}
    </section>
  );
}
