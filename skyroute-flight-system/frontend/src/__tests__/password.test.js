import { describe, it, expect } from 'vitest';
import { passwordChecks } from '../components/PasswordRules.jsx';

describe('password checklist', () => {
  it('flags a short password', () => expect(passwordChecks('short', 'x@example.com').some((c) => !c.ok)).toBe(true));
  it('flags a password containing the email name', () => {
    const checks = passwordChecks('Priyasharma1', 'priyasharma@example.com');
    expect(checks.find((c) => c.label.includes('email')).ok).toBe(false);
  });
  it('passes a compliant password', () => expect(passwordChecks('Mango-Cloud-7421', 'a@example.com').every((c) => c.ok)).toBe(true));
});
