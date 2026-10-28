const inr = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', maximumFractionDigits: 0 });
const inrPrecise = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', minimumFractionDigits: 2 });

export const money = (value) => inr.format(Number(value) || 0);
export const moneyPrecise = (value) => inrPrecise.format(Number(value) || 0);

// Times are shown in the airport's own time zone, as returned by the API.
export const timeIn = (iso, timeZone) =>
  new Date(iso).toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone });

export const dateIn = (iso, timeZone) =>
  new Date(iso).toLocaleDateString('en-IN', { weekday: 'short', day: 'numeric', month: 'short', timeZone });

export const durationText = (minutes) => {
  const h = Math.floor(minutes / 60);
  const m = minutes % 60;
  return `${h}h ${String(m).padStart(2, '0')}m`;
};

export const stopsText = (stops) => (stops === 0 ? 'Non-stop' : `${stops} stop${stops > 1 ? 's' : ''}`);

export const CABIN_LABELS = {
  economy: 'Economy',
  premium_economy: 'Premium Economy',
  business: 'Business',
  first: 'First Class',
};

export const BAND_LABELS = {
  early: 'Early morning (00–06)',
  morning: 'Morning (06–12)',
  afternoon: 'Afternoon (12–18)',
  evening: 'Evening (18–24)',
};

// Removes empty values so they are not sent as the literal string "undefined".
export const cleanParams = (obj) => {
  const out = {};
  Object.entries(obj).forEach(([k, v]) => {
    if (v !== undefined && v !== null && v !== '') out[k] = v;
  });
  return out;
};
