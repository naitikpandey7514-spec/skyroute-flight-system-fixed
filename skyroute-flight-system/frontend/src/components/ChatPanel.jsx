import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { Send } from 'lucide-react';
import { api } from '../services/api.js';
import { errorText } from './admin/AdminUI.jsx';

const GREETING = {
  role: 'assistant',
  content: "Hi, I'm SkyRoute's automated demo assistant. I can help with bookings, seats, baggage, cancellations, refunds, reschedules, and flight status. I can't change bookings for you. Use the buttons in the app for that.",
  sources: [], actions: [], notice: '',
};
const CHIPS = ['How do refunds work?', 'Can I cancel my booking?', 'What is the baggage allowance?', 'Check my flight status'];

// Shared by the floating widget and the support page.
export default function ChatPanel({ compact = false }) {
  const [messages, setMessages] = useState([GREETING]);
  const [input, setInput] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const endRef = useRef(null);

  useEffect(() => { endRef.current?.scrollIntoView({ behavior: 'smooth', block: 'end' }); }, [messages, busy]);

  const send = async (text) => {
    const content = (text ?? input).trim();
    if (!content || busy) return;
    setInput('');
    setError('');
    const next = [...messages, { role: 'user', content }];
    setMessages(next);
    setBusy(true);
    try {
      // Only plain role and content pairs are sent. The server enforces the same rules.
      const history = next.filter((m) => m !== GREETING).slice(-8).map(({ role, content: c }) => ({ role, content: c }));
      const res = await api.ai.chat(history.length ? history : [{ role: 'user', content }]);
      setMessages([...next, { role: 'assistant', content: res.reply, sources: res.sources, actions: res.actions, notice: res.notice, mode: res.mode }]);
    } catch (err) {
      setError(errorText(err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className={`chat ${compact ? 'compact' : ''}`}>
      <div className="chat-log" role="log" aria-live="polite" aria-label="Conversation">
        {messages.map((m, i) => (
          <div key={i} className={`bubble ${m.role}`}>
            <p>{m.content}</p>
            {m.actions?.length > 0 && (
              <div className="chat-actions">
                {m.actions.map((a) => <Link key={a.href + a.label} className="chip" to={a.href}>{a.label}</Link>)}
              </div>
            )}
            {m.sources?.length > 0 && (
              <div className="chat-sources small">Sources: {m.sources.map((s) => (s.link ? <Link key={s.title} to={s.link}>{s.title}</Link> : s.title)).reduce((a, b) => [a, ' · ', b])}</div>
            )}
            {m.notice && m.role === 'assistant' && i > 0 && <div className="chat-notice small">{m.notice}</div>}
            {m.mode === 'rules' && <div className="chat-notice small">Fixed support answers (no AI model is configured).</div>}
          </div>
        ))}
        {busy && <div className="bubble assistant typing" aria-label="Assistant is typing">…</div>}
        <div ref={endRef} />
      </div>

      {messages.length <= 1 && (
        <div className="chip-row">
          {CHIPS.map((c) => <button key={c} type="button" className="chip" onClick={() => send(c)}>{c}</button>)}
        </div>
      )}
      {error && <div className="form-alert" role="alert">{error}</div>}

      <form className="chat-form" onSubmit={(e) => { e.preventDefault(); send(); }}>
        <label htmlFor={`chat-input-${compact ? 'page' : 'widget'}`} className="sr-only">Type your question</label>
        <input id={`chat-input-${compact ? 'page' : 'widget'}`} value={input} maxLength={1000} placeholder="Ask about your trip…"
          onChange={(e) => setInput(e.target.value)} disabled={busy} />
        <button className="btn btn-primary" type="submit" disabled={busy || !input.trim()} aria-label="Send">
          <Send size={16} />
        </button>
      </form>
      <p className="muted small">Don't share card numbers or passwords here. Support requests need a signed-in account.</p>
    </div>
  );
}
