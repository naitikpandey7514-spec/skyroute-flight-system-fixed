-- Migration 002: cabin layouts, seat inventory, fare classes, and per-flight fares and seat inventory.
-- Seat inventory here is the template for Phase 5 booking. Booking foreign keys are added in that phase.

CREATE TABLE aircraft_cabins (
    id            BIGSERIAL PRIMARY KEY,
    aircraft_id   BIGINT       NOT NULL REFERENCES aircraft (id) ON DELETE CASCADE,
    cabin_class   VARCHAR(20)  NOT NULL
                  CHECK (cabin_class IN ('economy', 'premium_economy', 'business', 'first')),
    first_row     SMALLINT     NOT NULL CHECK (first_row >= 1),
    last_row      SMALLINT     NOT NULL,
    -- Letters per row; a space marks the aisle. Example: 'ABC DEF' (3-3), 'AB CD' (2-2).
    seat_layout   VARCHAR(12)  NOT NULL CHECK (seat_layout ~ '^[A-Z ]+$'),
    exit_rows     SMALLINT[]   NOT NULL DEFAULT '{}',
    seat_count    INTEGER      GENERATED ALWAYS AS
                  ((last_row - first_row + 1) * LENGTH(REPLACE(seat_layout, ' ', ''))) STORED,
    CONSTRAINT ck_cabin_rows CHECK (last_row >= first_row),
    CONSTRAINT ux_cabin_per_aircraft UNIQUE (aircraft_id, cabin_class)
);

CREATE TABLE aircraft_seats (
    id               BIGSERIAL PRIMARY KEY,
    aircraft_id      BIGINT        NOT NULL,
    cabin_class      VARCHAR(20)   NOT NULL,
    seat_row         SMALLINT      NOT NULL CHECK (seat_row >= 1),
    seat_letter      CHAR(1)       NOT NULL CHECK (seat_letter ~ '^[A-Z]$'),
    seat_number      VARCHAR(5)    NOT NULL,
    seat_type        VARCHAR(10)   NOT NULL CHECK (seat_type IN ('window', 'middle', 'aisle')),
    is_exit_row      BOOLEAN       NOT NULL DEFAULT FALSE,
    is_extra_legroom BOOLEAN       NOT NULL DEFAULT FALSE,
    seat_surcharge   NUMERIC(10,2) NOT NULL DEFAULT 0 CHECK (seat_surcharge >= 0),
    CONSTRAINT fk_aircraft_seats_cabin FOREIGN KEY (aircraft_id, cabin_class)
        REFERENCES aircraft_cabins (aircraft_id, cabin_class) ON DELETE CASCADE,
    CONSTRAINT ux_aircraft_seat_number UNIQUE (aircraft_id, seat_number)
);
CREATE INDEX ix_aircraft_seats_cabin ON aircraft_seats (aircraft_id, cabin_class);

CREATE TABLE fare_classes (
    id                        BIGSERIAL PRIMARY KEY,
    code                      VARCHAR(20)  NOT NULL UNIQUE,
    cabin_class               VARCHAR(20)  NOT NULL UNIQUE
                              CHECK (cabin_class IN ('economy', 'premium_economy', 'business', 'first')),
    name                      VARCHAR(80)  NOT NULL,
    baggage_kg                SMALLINT     NOT NULL CHECK (baggage_kg >= 0),
    cabin_bag_kg              SMALLINT     NOT NULL DEFAULT 7 CHECK (cabin_bag_kg >= 0),
    -- 100 = non-refundable; 0 = fully refundable. Refund rules are applied in Phase 7.
    cancellation_fee_percent  NUMERIC(5,2) NOT NULL CHECK (cancellation_fee_percent BETWEEN 0 AND 100),
    created_at                TIMESTAMPTZ  NOT NULL DEFAULT now()
);

CREATE TABLE flight_fares (
    id              BIGSERIAL PRIMARY KEY,
    flight_id       BIGINT        NOT NULL REFERENCES flights (id) ON DELETE CASCADE,
    cabin_class     VARCHAR(20)   NOT NULL
                    CHECK (cabin_class IN ('economy', 'premium_economy', 'business', 'first')),
    fare_class_id   BIGINT        NOT NULL REFERENCES fare_classes (id) ON DELETE RESTRICT,
    base_fare       NUMERIC(12,2) NOT NULL CHECK (base_fare > 0),
    taxes_and_fees  NUMERIC(12,2) NOT NULL CHECK (taxes_and_fees >= 0),
    currency        VARCHAR(3)    NOT NULL DEFAULT 'INR' CHECK (currency ~ '^[A-Z]{3}$'),
    seat_capacity   INTEGER       NOT NULL CHECK (seat_capacity >= 0),
    is_active       BOOLEAN       NOT NULL DEFAULT TRUE,
    created_at      TIMESTAMPTZ   NOT NULL DEFAULT now(),
    updated_at      TIMESTAMPTZ   NOT NULL DEFAULT now(),
    CONSTRAINT ux_flight_fare_cabin UNIQUE (flight_id, cabin_class)
);

CREATE TABLE flight_seats (
    id               BIGSERIAL PRIMARY KEY,
    flight_id        BIGINT      NOT NULL REFERENCES flights (id) ON DELETE CASCADE,
    aircraft_seat_id BIGINT      NOT NULL REFERENCES aircraft_seats (id) ON DELETE CASCADE,
    status           VARCHAR(12) NOT NULL DEFAULT 'available'
                     CHECK (status IN ('available', 'held', 'booked', 'blocked')),
    held_until       TIMESTAMPTZ,
    CONSTRAINT ux_flight_seat UNIQUE (flight_id, aircraft_seat_id),
    -- A seat is held only when it has an expiry time; the expiry is cleared otherwise.
    CONSTRAINT ck_flight_seat_hold CHECK ((status = 'held') = (held_until IS NOT NULL))
);
CREATE INDEX ix_flight_seats_status ON flight_seats (flight_id, status);
