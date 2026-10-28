// Small shared controls for the admin portal.
export function Alert({ kind = 'err', children }) {
  if (!children) return null;
  return <div className={kind === 'ok' ? 'form-success' : 'form-alert'} role={kind === 'ok' ? 'status' : 'alert'}>{children}</div>;
}

export function Card({ title, actions, children }) {
  return (
    <section className="card card-body admin-card">
      {(title || actions) && (
        <header className="admin-card-head">
          {title && <h2 className="section-subtitle">{title}</h2>}
          {actions && <div className="admin-actions">{actions}</div>}
        </header>
      )}
      {children}
    </section>
  );
}

export function Table({ columns, rows, empty = 'Nothing to show.' }) {
  if (!rows || rows.length === 0) return <p className="muted">{empty}</p>;
  return (
    <div className="table-wrap">
      <table className="data-table">
        <thead><tr>{columns.map((c) => <th key={c.key}>{c.label}</th>)}</tr></thead>
        <tbody>
          {rows.map((r, i) => (
            <tr key={r.id ?? i}>
              {columns.map((c) => <td key={c.key}>{c.render ? c.render(r) : r[c.key]}</td>)}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

export function Field({ label, id, error, children }) {
  return (
    <div className={`field stacked ${error ? 'has-error' : ''}`}>
      <label htmlFor={id}>{label}</label>
      {children}
      {error && <div className="field-error">{error}</div>}
    </div>
  );
}

export function Tabs({ tabs, value, onChange }) {
  return (
    <div className="tabs-row admin-tabs" role="tablist">
      {tabs.map(([v, l]) => (
        <button key={v} role="tab" aria-selected={value === v} className={value === v ? 'active' : ''} onClick={() => onChange(v)}>{l}</button>
      ))}
    </div>
  );
}

export const shortDate = (iso) => (iso ? new Date(iso).toLocaleString('en-IN', { dateStyle: 'medium', timeStyle: 'short' }) : '—');
export const badge = (text, tone = '') => <span className={`badge-status ${tone}`}>{text}</span>;

// Converts server validation messages into one readable line for alerts.
export const errorText = (err) => [err.message, ...Object.values(err.fields || {}), ...(err.details?.violations || [])].join(' ');
