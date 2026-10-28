-- Migration 005: bookings, passengers, per-leg snapshots, seat assignments, and seat holds.
-- Booking status and payment status are kept separate; payments are added in Phase 6.

CREATE TABLE bookings (
    id                    BIGSERIAL PRIMARY KEY,
    booking_reference     VARCHAR(8)   NOT NULL,
    user_id               BIGINT       NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    status                VARCHAR(20)  NOT NULL DEFAULT 'PENDING_PAYMENT'
                          CHECK (status IN ('PENDING_PAYMENT', 'CONFIRMED', 'CANCELLED', 'EXPIRED', 'REFUNDED')),
    trip_type             VARCHAR(10)  NOT NULL CHECK (trip_type IN ('oneway', 'roundtrip')),
    contact_email         VARCHAR(190) NOT NULL,
    contact_mobile        VARCHAR(20)  NOT NULL,
    adults                SMALLINT     NOT NULL CHECK (adults >= 1),
    children              SMALLINT     NOT NULL DEFAULT 0 CHECK (children >= 0),
    infants               SMALLINT     NOT NULL DEFAULT 0 CHECK (infants >= 0),
    total_amount          NUMERIC(12,2) NOT NULL CHECK (total_amount >= 0),
    currency              VARCHAR(3)   NOT NULL DEFAULT 'INR' CHECK (currency ~ '^[A-Z]{3}$'),
    expires_at            TIMESTAMPTZ,
    confirmed_at          TIMESTAMPTZ,
    cancelled_at          TIMESTAMPTZ,
    cancellation_reason   VARCHAR(200),
    idempotency_key       VARCHAR(64)  NOT NULL,
    request_hash          CHAR(64)     NOT NULL,
    created_at            TIMESTAMPTZ  NOT NULL DEFAULT now(),
    updated_at            TIMESTAMPTZ  NOT NULL DEFAULT now(),
    CONSTRAINT ux_bookings_reference UNIQUE (booking_reference),
    CONSTRAINT ux_bookings_idempotency UNIQUE (user_id, idempotency_key),
    CONSTRAINT ck_bookings_hold CHECK (status <> 'PENDING_PAYMENT' OR expires_at IS NOT NULL),
    CONSTRAINT ck_bookings_reference_format CHECK (booking_reference ~ '^[A-Z2-9]{6}$')
);
CREATE INDEX ix_bookings_user_created ON bookings (user_id, created_at DESC);
CREATE INDEX ix_bookings_pending_expiry ON bookings (expires_at) WHERE status = 'PENDING_PAYMENT';

CREATE TABLE booking_flights (
    id                     BIGSERIAL PRIMARY KEY,
    booking_id             BIGINT       NOT NULL REFERENCES bookings (id) ON DELETE CASCADE,
    flight_id              BIGINT       NOT NULL REFERENCES flights (id) ON DELETE RESTRICT,
    leg                    VARCHAR(10)  NOT NULL CHECK (leg IN ('outbound', 'return')),
    cabin_class            VARCHAR(20)  NOT NULL CHECK (cabin_class IN ('economy', 'premium_economy', 'business', 'first')),
    fare_code              VARCHAR(20)  NOT NULL,
    -- Snapshots at the time of booking. Later fare changes do not alter this booking.
    base_per_adult         NUMERIC(12,2) NOT NULL CHECK (base_per_adult >= 0),
    taxes_per_adult        NUMERIC(12,2) NOT NULL CHECK (taxes_per_adult >= 0),
    seat_charges_total     NUMERIC(12,2) NOT NULL DEFAULT 0 CHECK (seat_charges_total >= 0),
    leg_total              NUMERIC(12,2) NOT NULL CHECK (leg_total >= 0),
    baggage_check_in_kg    SMALLINT     NOT NULL,
    baggage_cabin_kg       SMALLINT     NOT NULL,
    created_at             TIMESTAMPTZ  NOT NULL DEFAULT now(),
    CONSTRAINT ux_booking_flights_leg UNIQUE (booking_id, leg),
    CONSTRAINT ux_booking_flights_flight UNIQUE (booking_id, flight_id)
);
CREATE INDEX ix_booking_flights_flight ON booking_flights (flight_id);

-- Passport data is minimised: only the last four characters and the expiry date are stored.
CREATE TABLE booking_passengers (
    id                BIGSERIAL PRIMARY KEY,
    booking_id        BIGINT       NOT NULL REFERENCES bookings (id) ON DELETE CASCADE,
    sequence          SMALLINT     NOT NULL CHECK (sequence >= 1),
    passenger_type    VARCHAR(10)  NOT NULL CHECK (passenger_type IN ('adult', 'child', 'infant')),
    full_name         VARCHAR(120) NOT NULL,
    date_of_birth     DATE         NOT NULL CHECK (date_of_birth <= CURRENT_DATE),
    gender            VARCHAR(20)  CHECK (gender IN ('female', 'male', 'other', 'prefer_not_to_say')),
    nationality       VARCHAR(100),
    passport_last4    VARCHAR(4),
    passport_expiry   DATE,
    created_at        TIMESTAMPTZ  NOT NULL DEFAULT now(),
    CONSTRAINT ux_booking_passengers_seq UNIQUE (booking_id, sequence)
);
CREATE INDEX ix_booking_passengers_name ON booking_passengers (LOWER(full_name), date_of_birth);

CREATE TABLE booking_seats (
    id                    BIGSERIAL PRIMARY KEY,
    booking_id            BIGINT        NOT NULL REFERENCES bookings (id) ON DELETE CASCADE,
    booking_passenger_id  BIGINT        NOT NULL REFERENCES booking_passengers (id) ON DELETE CASCADE,
    flight_id             BIGINT        NOT NULL REFERENCES flights (id) ON DELETE RESTRICT,
    flight_seat_id        BIGINT        NOT NULL REFERENCES flight_seats (id) ON DELETE RESTRICT,
    seat_number           VARCHAR(5)    NOT NULL,
    cabin_class           VARCHAR(20)   NOT NULL,
    surcharge             NUMERIC(10,2) NOT NULL DEFAULT 0 CHECK (surcharge >= 0),
    -- Inactive rows are kept for history after expiry or cancellation and no longer block the seat.
    is_active             BOOLEAN       NOT NULL DEFAULT TRUE,
    created_at            TIMESTAMPTZ   NOT NULL DEFAULT now(),
    CONSTRAINT ux_booking_seats_passenger_flight UNIQUE (booking_passenger_id, flight_id)
);
-- The database enforces one active assignment per seat per flight, even if application code has a bug.
CREATE UNIQUE INDEX ux_booking_seats_active_seat ON booking_seats (flight_id, flight_seat_id) WHERE is_active;
CREATE INDEX ix_booking_seats_booking ON booking_seats (booking_id);

-- Connect seat inventory to the booking that holds or owns it.
ALTER TABLE flight_seats
    ADD COLUMN booking_id BIGINT REFERENCES bookings (id) ON DELETE SET NULL;
ALTER TABLE flight_seats
    ADD CONSTRAINT ck_flight_seat_owner CHECK ((booking_id IS NOT NULL) = (status IN ('held', 'booked')));
CREATE INDEX ix_flight_seats_booking ON flight_seats (booking_id) WHERE booking_id IS NOT NULL;
