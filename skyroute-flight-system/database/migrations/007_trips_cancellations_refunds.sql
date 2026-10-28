-- Migration 007: cancellations, simulated refunds, reschedule requests.
-- Fare rules are snapshotted onto each booking leg, so later changes to fare classes do not alter existing bookings.

ALTER TABLE booking_flights
    ADD COLUMN cancellation_fee_percent NUMERIC(5,2) NOT NULL DEFAULT 100 CHECK (cancellation_fee_percent BETWEEN 0 AND 100),
    ADD COLUMN reschedule_allowed       BOOLEAN      NOT NULL DEFAULT FALSE,
    ADD COLUMN reschedule_fee_percent   NUMERIC(5,2) NOT NULL DEFAULT 100 CHECK (reschedule_fee_percent BETWEEN 0 AND 100);

UPDATE booking_flights bf
SET cancellation_fee_percent = fc.cancellation_fee_percent,
    reschedule_allowed = fc.reschedule_allowed,
    reschedule_fee_percent = fc.reschedule_fee_percent
FROM fare_classes fc
WHERE fc.code = bf.fare_code;

CREATE TABLE booking_cancellations (
    id                    BIGSERIAL PRIMARY KEY,
    booking_id            BIGINT        NOT NULL UNIQUE REFERENCES bookings (id) ON DELETE CASCADE,
    user_id               BIGINT        NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    reason                VARCHAR(200)  NOT NULL,
    fare_total            NUMERIC(12,2) NOT NULL CHECK (fare_total >= 0),
    fee_amount            NUMERIC(12,2) NOT NULL CHECK (fee_amount >= 0),
    seat_charges_refund   NUMERIC(12,2) NOT NULL CHECK (seat_charges_refund >= 0),
    refund_amount         NUMERIC(12,2) NOT NULL CHECK (refund_amount >= 0),
    policy_rule           VARCHAR(200)  NOT NULL,
    created_at            TIMESTAMPTZ   NOT NULL DEFAULT now()
);

CREATE TABLE refunds (
    id                 BIGSERIAL PRIMARY KEY,
    refund_reference   VARCHAR(16)   NOT NULL UNIQUE,
    booking_id         BIGINT        NOT NULL REFERENCES bookings (id) ON DELETE RESTRICT,
    payment_id         BIGINT        NOT NULL REFERENCES payments (id) ON DELETE RESTRICT,
    cancellation_id    BIGINT        NOT NULL UNIQUE REFERENCES booking_cancellations (id) ON DELETE CASCADE,
    amount             NUMERIC(12,2) NOT NULL CHECK (amount > 0),
    currency           VARCHAR(3)    NOT NULL DEFAULT 'INR',
    status             VARCHAR(12)   NOT NULL DEFAULT 'processing' CHECK (status IN ('processing', 'completed', 'failed')),
    provider           VARCHAR(20)   NOT NULL DEFAULT 'demo' CHECK (provider = 'demo'),
    created_at         TIMESTAMPTZ   NOT NULL DEFAULT now(),
    complete_after     TIMESTAMPTZ   NOT NULL,
    completed_at       TIMESTAMPTZ,
    CONSTRAINT ck_refunds_completed CHECK ((status = 'completed') = (completed_at IS NOT NULL))
);
CREATE INDEX ix_refunds_due ON refunds (status, complete_after);
CREATE INDEX ix_refunds_booking ON refunds (booking_id);

-- Reschedule requests are reviewed by operations staff (Phase 8). Passengers can only request or withdraw.
CREATE TABLE booking_change_requests (
    id               BIGSERIAL PRIMARY KEY,
    booking_id       BIGINT        NOT NULL REFERENCES bookings (id) ON DELETE CASCADE,
    user_id          BIGINT        NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    leg              VARCHAR(10)   NOT NULL CHECK (leg IN ('outbound', 'return')),
    from_flight_id   BIGINT        NOT NULL REFERENCES flights (id) ON DELETE RESTRICT,
    to_flight_id     BIGINT        NOT NULL REFERENCES flights (id) ON DELETE RESTRICT,
    status           VARCHAR(12)   NOT NULL DEFAULT 'pending'
                     CHECK (status IN ('pending', 'approved', 'rejected', 'withdrawn')),
    change_fee       NUMERIC(12,2) NOT NULL CHECK (change_fee >= 0),
    fare_difference  NUMERIC(12,2) NOT NULL,
    reason           VARCHAR(200),
    staff_note       VARCHAR(200),
    created_at       TIMESTAMPTZ   NOT NULL DEFAULT now(),
    decided_at       TIMESTAMPTZ,
    CONSTRAINT ck_change_different CHECK (from_flight_id <> to_flight_id)
);
-- One open request per booking leg.
CREATE UNIQUE INDEX ux_change_one_pending ON booking_change_requests (booking_id, leg) WHERE status = 'pending';
CREATE INDEX ix_change_booking ON booking_change_requests (booking_id, created_at DESC);
