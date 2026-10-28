-- Migration 006: demo payments, e-tickets, receipts, and in-app notifications.
-- Payments are simulated. The provider column accepts only 'demo' until a real gateway is integrated.

CREATE TABLE payments (
    id                  BIGSERIAL PRIMARY KEY,
    payment_reference   VARCHAR(16)   NOT NULL,
    booking_id          BIGINT        NOT NULL REFERENCES bookings (id) ON DELETE RESTRICT,
    user_id             BIGINT        NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    method              VARCHAR(20)   NOT NULL CHECK (method IN ('upi', 'debit_card', 'credit_card', 'net_banking', 'wallet')),
    amount              NUMERIC(12,2) NOT NULL CHECK (amount > 0),
    currency            VARCHAR(3)    NOT NULL DEFAULT 'INR' CHECK (currency ~ '^[A-Z]{3}$'),
    status              VARCHAR(12)   NOT NULL DEFAULT 'initiated'
                        CHECK (status IN ('initiated', 'processing', 'succeeded', 'failed', 'cancelled')),
    provider            VARCHAR(20)   NOT NULL DEFAULT 'demo' CHECK (provider = 'demo'),
    provider_reference  VARCHAR(40),
    -- Masked only: a UPI handle fragment or card brand and last four digits. Never full card or account numbers.
    masked_instrument   VARCHAR(120),
    failure_reason      VARCHAR(200),
    request_hash        CHAR(64)      NOT NULL,
    idempotency_key     VARCHAR(64)   NOT NULL,
    created_at          TIMESTAMPTZ   NOT NULL DEFAULT now(),
    updated_at          TIMESTAMPTZ   NOT NULL DEFAULT now(),
    completed_at        TIMESTAMPTZ,
    CONSTRAINT ux_payments_reference UNIQUE (payment_reference),
    CONSTRAINT ux_payments_idempotency UNIQUE (user_id, idempotency_key),
    CONSTRAINT ck_payments_completed CHECK ((status IN ('succeeded', 'failed', 'cancelled')) = (completed_at IS NOT NULL))
);
-- A booking can have at most one successful payment, enforced by the database.
CREATE UNIQUE INDEX ux_payments_one_success ON payments (booking_id) WHERE status = 'succeeded';
CREATE INDEX ix_payments_booking ON payments (booking_id);

CREATE TABLE tickets (
    id                    BIGSERIAL PRIMARY KEY,
    booking_id            BIGINT      NOT NULL REFERENCES bookings (id) ON DELETE CASCADE,
    booking_passenger_id  BIGINT      NOT NULL REFERENCES booking_passengers (id) ON DELETE CASCADE,
    ticket_number         VARCHAR(20) NOT NULL,
    status                VARCHAR(10) NOT NULL DEFAULT 'issued' CHECK (status IN ('issued', 'void')),
    issued_at             TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT ux_tickets_number UNIQUE (ticket_number),
    CONSTRAINT ux_tickets_passenger UNIQUE (booking_id, booking_passenger_id)
);

CREATE TABLE receipts (
    id              BIGSERIAL PRIMARY KEY,
    booking_id      BIGINT      NOT NULL REFERENCES bookings (id) ON DELETE CASCADE,
    payment_id      BIGINT      NOT NULL UNIQUE REFERENCES payments (id) ON DELETE RESTRICT,
    receipt_number  VARCHAR(24) NOT NULL,
    issued_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT ux_receipts_number UNIQUE (receipt_number)
);

CREATE TABLE notifications (
    id          BIGSERIAL PRIMARY KEY,
    user_id     BIGINT       NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    type        VARCHAR(40)  NOT NULL,
    title       VARCHAR(160) NOT NULL,
    body        TEXT         NOT NULL,
    booking_id  BIGINT       REFERENCES bookings (id) ON DELETE SET NULL,
    read_at     TIMESTAMPTZ,
    created_at  TIMESTAMPTZ  NOT NULL DEFAULT now()
);
CREATE INDEX ix_notifications_user ON notifications (user_id, created_at DESC);
