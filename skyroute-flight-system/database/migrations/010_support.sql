-- Migration 010: support tickets, messages, and attachments.
-- Internal staff notes are stored with is_internal = TRUE and are never returned to customers.

CREATE TABLE support_tickets (
    id           BIGSERIAL PRIMARY KEY,
    reference    VARCHAR(12)  NOT NULL,
    user_id      BIGINT       NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    booking_id   BIGINT       REFERENCES bookings (id) ON DELETE SET NULL,
    category     VARCHAR(24)  NOT NULL CHECK (category IN ('refund', 'cancellation', 'payment_failure', 'baggage', 'service', 'flight_issue', 'other')),
    status       VARCHAR(20)  NOT NULL DEFAULT 'open'
                 CHECK (status IN ('open', 'in_progress', 'awaiting_customer', 'resolved', 'rejected')),
    priority     VARCHAR(10)  NOT NULL DEFAULT 'normal' CHECK (priority IN ('low', 'normal', 'high', 'urgent')),
    subject      VARCHAR(160) NOT NULL,
    assigned_to  BIGINT       REFERENCES users (id) ON DELETE SET NULL,
    due_at       TIMESTAMPTZ  NOT NULL,
    resolved_at  TIMESTAMPTZ,
    created_at   TIMESTAMPTZ  NOT NULL DEFAULT now(),
    updated_at   TIMESTAMPTZ  NOT NULL DEFAULT now(),
    CONSTRAINT ux_support_reference UNIQUE (reference),
    CONSTRAINT ck_support_reference CHECK (reference ~ '^SUP-[A-Z2-9]{6}$'),
    CONSTRAINT ck_support_resolved CHECK ((status IN ('resolved', 'rejected')) = (resolved_at IS NOT NULL))
);
CREATE INDEX ix_support_user ON support_tickets (user_id, created_at DESC);
CREATE INDEX ix_support_queue ON support_tickets (status, priority, created_at);

CREATE TABLE support_messages (
    id              BIGSERIAL PRIMARY KEY,
    ticket_id       BIGINT      NOT NULL REFERENCES support_tickets (id) ON DELETE CASCADE,
    author_user_id  BIGINT      REFERENCES users (id) ON DELETE SET NULL,
    author_type     VARCHAR(10) NOT NULL CHECK (author_type IN ('customer', 'staff', 'system')),
    body            TEXT        NOT NULL,
    is_internal     BOOLEAN     NOT NULL DEFAULT FALSE,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT ck_support_internal_author CHECK (NOT (is_internal AND author_type = 'customer'))
);
CREATE INDEX ix_support_messages_ticket ON support_messages (ticket_id, created_at);

-- Files are stored outside the web root under a random name. The original name is kept for display only.
CREATE TABLE support_attachments (
    id             BIGSERIAL PRIMARY KEY,
    ticket_id      BIGINT       NOT NULL REFERENCES support_tickets (id) ON DELETE CASCADE,
    uploaded_by    BIGINT       REFERENCES users (id) ON DELETE SET NULL,
    original_name  VARCHAR(120) NOT NULL,
    stored_name    VARCHAR(80)  NOT NULL,
    mime           VARCHAR(40)  NOT NULL CHECK (mime IN ('image/jpeg', 'image/png', 'application/pdf')),
    size_bytes     INTEGER      NOT NULL CHECK (size_bytes > 0 AND size_bytes <= 2097152),
    sha256         CHAR(64)     NOT NULL,
    created_at     TIMESTAMPTZ  NOT NULL DEFAULT now(),
    CONSTRAINT ux_support_attachment_stored UNIQUE (stored_name)
);
CREATE INDEX ix_support_attachments_ticket ON support_attachments (ticket_id);
