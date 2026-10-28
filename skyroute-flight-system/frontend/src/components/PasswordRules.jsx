// Live password checklist. This mirrors the backend policy for guidance only; the server decides.
export function passwordChecks(password, email = '') {
  const local = (email.split('@')[0] || '').toLowerCase();
  return [
    { label: 'At least 10 characters', ok: password.length >= 10 },
    { label: 'An uppercase letter', ok: /[A-Z]/.test(password) },
    { label: 'A lowercase letter', ok: /[a-z]/.test(password) },
    { label: 'A number', ok: /[0-9]/.test(password) },
    { label: 'Does not contain your email name', ok: local.length < 4 || !password.toLowerCase().includes(local) },
  ];
}

export default function PasswordRules({ password, email }) {
  const checks = passwordChecks(password, email);
  return (
    <ul className="rules" aria-label="Password requirements">
      {checks.map((c) => (
        <li key={c.label} className={password && c.ok ? 'ok' : ''}>
          <span aria-hidden="true">{password && c.ok ? '✓' : '○'}</span> {c.label}
        </li>
      ))}
    </ul>
  );
}
