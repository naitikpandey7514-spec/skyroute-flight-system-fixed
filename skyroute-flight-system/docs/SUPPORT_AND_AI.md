# Customer Support, AI Assistant, and Staff Queue

## Design principle: the assistant answers, it does not act

The assistant can explain policies and read the signed-in user's own booking facts. It has no tools and cannot cancel, refund, change, book, or confirm anything. Its output is text only and is never parsed for commands. Every change to a booking happens when the user presses a button that calls an existing, authorised endpoint, and the server applies the same rules as the rest of the system.

## Assistant

- **Providers.** `AI_PROVIDER=none` (default) selects a rules-based assistant built from a fixed knowledge base. `AI_PROVIDER=anthropic` with `AI_API_KEY` uses the Messages API from the server. The key is never sent to the browser and never logged. If the provider fails, the assistant falls back to rules and says so.
- **Context.** The model receives the support knowledge base and, only for a signed-in user, that user's own booking facts (references, status, routes, refund and reschedule status). It never receives other users' data, passport numbers, or contact details.
- **Input handling.** The server keeps the last eight user and assistant turns, drops any `system` role supplied by the client, strips control characters, and limits each message to 1000 characters. The system prompt tells the model to treat user text as untrusted data.
- **Safety.** Messages that suggest self-harm get an immediate emergency response that bypasses the model. It names 112 and Tele-MANAS (14416, India) and states that the assistant cannot check on the user. Messages containing a card number that passes the Luhn check are refused and nothing is sent to any provider.
- **Limits.** 30 messages per 10 minutes per IP and 40 per signed-in user per 10 minutes.
- **Transcripts.** Conversations are not stored. The browser keeps them in memory for the session.

**Known limitation:** the rules-based assistant matches keywords. It cannot understand unusual phrasing well and should not be treated as complete. The AI mode is untested in this build.

## Support requests

- Categories: refund, cancellation, payment problem, baggage, service, flight disruption, other. Priority is set from the category (payment and flight issues start high).
- A request can link to one of the customer's own bookings. Linking to someone else's booking is refused.
- Statuses: open, in progress, waiting for the customer, resolved, rejected. Resolved and rejected requests are closed; replies are refused.
- Each request has a due time 24 hours after creation (configurable). Overdue requests are flagged in the staff queue.
- Customers see replies and status. Internal staff notes never appear in customer responses.

## Attachments

- JPG, PNG, and PDF only, up to 2 MB, at most five per request.
- The file type is detected from its leading bytes, not from the name or the client's claim.
- Files are stored outside the web root under random names with mode 0600. The original name is shown for display only.
- Downloads check ownership: the customer who opened the request, or staff.

**Not yet implemented:** malware scanning. Add a scanner (for example ClamAV on the server) before accepting files from the public at scale.

## Staff queue

- Admins and operations staff can filter, reply, add internal notes, change status and priority, assign requests, and record a final note when closing. Closing without a note is refused.
- Every staff action is written to the audit log.
- **Passenger notices:** staff can send an in-app notice to every passenger with a live booking on a flight. The message is recorded in the audit log.

**Not implemented:** staff refunds from the support queue. Refunds exist only through the cancellation policy (Phase 7) and airline-initiated cancellations (Phase 8). A manual refund path needs its own approval rules before it is safe.

## Disruption workflows

- Staff record delays and cancellations in the flight admin screen. Affected passengers receive in-app notifications.
- Airline-initiated cancellations refund confirmed bookings in full (demo).
- Passengers who want another flight submit a reschedule request (Phase 7). Staff review it in the reschedule queue.
- Passengers with a problem open a flight-disruption request linked to their booking.

## Notifications

In-app only. Email, SMS, and WhatsApp need provider accounts and recorded consent. See `docs/EXPLORE_STATUS_TRACKING.md`.

## Configuration

| Variable | Purpose |
|---|---|
| `AI_PROVIDER` | `none` (rules only) or `anthropic` |
| `AI_API_KEY` | Server-side key. Required only for `anthropic`. |
| `AI_MODEL` | Model identifier, default `claude-haiku-5-5` |

Keep `AI_API_KEY` out of the frontend build, out of logs, and out of version control.
