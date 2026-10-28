import { useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { ArrowLeft, Lock, ShieldAlert } from 'lucide-react';
import { api } from '../services/api.js';
import { CABIN_LABELS, moneyPrecise } from '../utils/format.js';

const METHODS = [
  ['upi', 'UPI'], ['debit_card', 'Debit card'], ['credit_card', 'Credit card'],
  ['net_banking', 'Net banking'], ['wallet', 'Wallet'],
];
const BANKS = [['demo_bank_a', 'Demo Bank A'], ['demo_bank_b', 'Demo Bank B'], ['demo_bank_c', 'Demo Bank C']];
const WALLETS = [['demo_wallet_a', 'Demo Wallet A'], ['demo_wallet_b', 'Demo Wallet B']];
const SCENARIOS = [
  ['success', 'Payment succeeds'],
  ['failed', 'Bank declines the payment'],
  ['cancelled', 'Customer cancels on the bank page'],
];

const uuid = () => (globalThis.crypto?.randomUUID
  ? globalThis.crypto.randomUUID()
  : Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join(''));

// Luhn check so a mistyped number is caught before the request. The server repeats this check.
const luhnOk = (digits) => {
  let sum = 0;
  let double = false;
  for (let i = digits.length - 1; i >= 0; i -= 1) {
    let d = Number(digits[i]);
    if (double) { d *= 2; if (d > 9) d -= 9; }
    sum += d;
    double = !double;
  }
  return sum % 10 === 0;
};

const wait = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });

export default function Payment() {
  const { id } = useParams();
  const navigate = useNavigate();
  const [booking, setBooking] = useState(null);
  const [loadError, setLoadError] = useState('');
  const [method, setMethod] = useState('upi');
  const [scenario, setScenario] = useState('success');
  const [form, setForm] = useState({ vpa: '', card_name: '', card_number: '', card_expiry: '', bank: 'demo_bank_a', wallet: 'demo_wallet_a' });
  const [errors, setErrors] = useState({});
  const [phase, setPhase] = useState('idle'); // idle | processing | failed | cancelled
  const [message, setMessage] = useState('');
  const [attemptKey, setAttemptKey] = useState(uuid);

  useEffect(() => {
    api.bookings.get(id).then(setBooking).catch((err) => setLoadError(err.message));
  }, [id]);

  if (loadError) return <div className="container section"><div className="form-alert" role="alert">{loadError}</div></div>;
  if (!booking) return <div className="container section" role="status">Loading payment…</div>;

  if (booking.status !== 'PENDING_PAYMENT') {
    return (
      <div className="container section">
        <div className="card card-body" style={{ maxWidth: 560 }}>
          <h1 className="section-title">No payment needed</h1>
          <p className="muted">This booking is {booking.status === 'CONFIRMED' ? 'already confirmed' : `${booking.status.toLowerCase().replace('_', ' ')}`}.</p>
          <Link className="btn btn-primary" to={`/bookings/${booking.id}`}>View booking</Link>
        </div>
      </div>
    );
  }

  const set = (key) => (e) => setForm((f) => ({ ...f, [key]: e.target.value }));

  const validate = () => {
    const found = {};
    if (method === 'upi' && !/^[a-zA-Z0-9.\-_]{2,256}@[a-zA-Z]{2,64}$/.test(form.vpa.trim())) {
      found.vpa = 'Enter a valid UPI ID, for example name@bank.';
    }
    if (method === 'debit_card' || method === 'credit_card') {
      if (form.card_name.trim().length < 2) found.card_name = 'Enter the name printed on the card.';
      const digits = form.card_number.replace(/[\s-]/g, '');
      if (!/^[0-9]{13,19}$/.test(digits) || !luhnOk(digits)) {
        found.card_number = 'Enter a valid card number. 4111 1111 1111 1111 works for a demo.';
      }
      if (!/^(0[1-9]|1[0-2])\/[0-9]{2}$/.test(form.card_expiry)) found.card_expiry = 'Enter the expiry as MM/YY.';
    }
    setErrors(found);
    return Object.keys(found).length === 0;
  };

  const buildDetails = () => {
    if (method === 'upi') return { vpa: form.vpa.trim() };
    if (method === 'debit_card' || method === 'credit_card') {
      return { card_name: form.card_name.trim(), card_number: form.card_number.replace(/[\s-]/g, ''), card_expiry: form.card_expiry };
    }
    if (method === 'net_banking') return { bank: form.bank };
    return { wallet: form.wallet };
  };

  const pay = async () => {
    if (!validate()) return;
    setPhase('processing');
    setMessage('');
    let details = buildDetails();
    try {
      const payment = await api.payments.create({ booking_id: booking.id, method, details }, attemptKey);
      // Discard card data from memory once it has been sent.
      details = null;
      setForm((f) => ({ ...f, card_number: '', card_expiry: '' }));
      await wait(2000);
      const { payment: result } = await api.payments.process({ payment_id: payment.id, scenario });

      if (result.status === 'succeeded') {
        navigate(`/bookings/${booking.id}?paid=1`, { replace: true });
        return;
      }
      setMessage(result.failure_reason || 'The payment did not complete.');
      setPhase(result.status === 'cancelled' ? 'cancelled' : 'failed');
      setAttemptKey(uuid());
    } catch (err) {
      setPhase('idle');
      setMessage([err.message, ...Object.values(err.fields || {})].join(' '));
      setErrors(err.fields ? Object.fromEntries(Object.entries(err.fields).map(([k, v]) => [k.replace('details.', ''), v])) : {});
      if (err.code === 'booking_expired' || err.code === 'already_paid') setAttemptKey(uuid());
    }
  };

  const expiresAt = booking.expires_at ? new Date(booking.expires_at) : null;
  const expiringSoon = expiresAt && expiresAt - Date.now() < 60000;

  return (
    <>
      <section className="page-hero compact">
        <div className="container">
          <Link className="link-btn light" to={`/bookings/${booking.id}`}><ArrowLeft size={16} /> Back to booking</Link>
          <h1>Pay for booking {booking.reference}</h1>
          <p className="muted-light">Total {moneyPrecise(booking.total)} · {booking.legs.length > 1 ? 'Round trip' : 'One way'}</p>
        </div>
      </section>

      <div className="container section pay-layout">
        <section className="card card-body" aria-labelledby="pay-method">
          <div className="demo-mode-banner" role="note">
            <ShieldAlert size={18} />
            <div>
              <strong>DEMO PAYMENT MODE</strong>
              <span> Simulated only. No real money is charged, no bank or card network is contacted, and card numbers are not stored.</span>
            </div>
          </div>

          <h2 id="pay-method" className="section-subtitle">Payment method</h2>
          <div className="method-tabs" role="tablist">
            {METHODS.map(([value, label]) => (
              <button key={value} role="tab" aria-selected={method === value} className={method === value ? 'active' : ''}
                onClick={() => { setMethod(value); setErrors({}); }}>{label}</button>
            ))}
          </div>

          <div className="method-form">
            {method === 'upi' && (
              <Input id="vpa" label="UPI ID" placeholder="name@bank" value={form.vpa} onChange={set('vpa')} error={errors.vpa} />
            )}

            {(method === 'debit_card' || method === 'credit_card') && (
              <div className="form-grid">
                <Input id="card_name" label="Name on card" value={form.card_name} onChange={set('card_name')} error={errors.card_name} />
                <Input id="card_number" label="Card number" inputMode="numeric" autoComplete="cc-number"
                  placeholder="4111 1111 1111 1111" value={form.card_number} onChange={set('card_number')} error={errors.card_number} />
                <Input id="card_expiry" label="Expiry (MM/YY)" placeholder="12/30" value={form.card_expiry} onChange={set('card_expiry')} error={errors.card_expiry} />
                <p className="muted small full">
                  <Lock size={14} /> Demo only. We do not ask for or store CVV, and we keep only the brand and last four digits.
                </p>
              </div>
            )}

            {method === 'net_banking' && (
              <div className="field stacked">
                <label htmlFor="bank">Bank</label>
                <select id="bank" value={form.bank} onChange={set('bank')}>
                  {BANKS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                </select>
              </div>
            )}

            {method === 'wallet' && (
              <div className="field stacked">
                <label htmlFor="wallet">Wallet</label>
                <select id="wallet" value={form.wallet} onChange={set('wallet')}>
                  {WALLETS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                </select>
              </div>
            )}
          </div>

          <fieldset className="scenario">
            <legend>Simulation outcome (demo control)</legend>
            {SCENARIOS.map(([value, label]) => (
              <label className="check-row" key={value}>
                <input type="radio" name="scenario" value={value} checked={scenario === value} onChange={() => setScenario(value)} />
                <span>{label}</span>
              </label>
            ))}
            <p className="muted small">Only a successful outcome confirms the booking. Failed or cancelled attempts leave the seats held until the timer ends.</p>
          </fieldset>

          {message && phase !== 'processing' && <div className="form-alert" role="alert">{message}</div>}
          {expiringSoon && <div className="form-alert" role="status">Your seat hold ends in less than a minute.</div>}

          <div className="step-actions">
            {phase === 'failed' || phase === 'cancelled' ? (
              <button className="btn btn-primary" onClick={() => { setPhase('idle'); setMessage(''); }}>Try another method</button>
            ) : (
              <span />
            )}
            <button className="btn btn-primary" onClick={pay} disabled={phase === 'processing'}>
              Pay {moneyPrecise(booking.total)} (demo)
            </button>
          </div>
        </section>

        <aside className="card card-body" aria-label="Booking summary">
          <h2 className="section-subtitle small-title">Summary</h2>
          {booking.legs.map((l) => (
            <div className="summary-leg" key={l.leg}>
              <span className="muted small">{l.leg === 'outbound' ? 'Outbound' : 'Return'} · {l.flight_number} · {CABIN_LABELS[l.cabin]}</span>
              <strong>{l.origin.iata_code} → {l.destination.iata_code}</strong>
            </div>
          ))}
          <div className="grand-total"><span>Amount</span><strong>{moneyPrecise(booking.total)}</strong></div>
          <p className="muted small">Currency INR. Seats are held until the timer on the booking page reaches zero.</p>
        </aside>
      </div>

      {phase === 'processing' && (
        <div className="processing-overlay" role="status" aria-live="polite">
          <div className="processing-card">
            <div className="spinner" aria-hidden="true" />
            <strong>Processing demo payment…</strong>
            <span className="muted small">Contacting the simulated bank. Please do not close this page.</span>
          </div>
        </div>
      )}
    </>
  );
}

function Input({ id, label, error, ...props }) {
  return (
    <div className={`field stacked ${error ? 'has-error' : ''}`}>
      <label htmlFor={id}>{label}</label>
      <input id={id} aria-invalid={Boolean(error)} {...props} />
      {error && <div className="field-error">{error}</div>}
    </div>
  );
}
