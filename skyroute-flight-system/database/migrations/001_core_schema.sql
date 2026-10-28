-- Migration 001: core identity, airport, fleet, and flight tables (Phase 1-2 scope).
-- Later phases add bookings, seats, payments, refunds, support, crew, and destinations.
-- All currency columns use NUMERIC and default to INR. Timestamps are timestamptz (stored UTC).

CREATE TABLE users (
    id                  BIGSERIAL PRIMARY KEY,
    full_name           VARCHAR(120) NOT NULL,
    email               VARCHAR(190) NOT NULL,
    mobile              VARCHAR(20),
    date_of_birth       DATE,
    password_hash       VARCHAR(255) NOT NULL,
    role                VARCHAR(20)  NOT NULL DEFAULT 'passenger'
                        CHECK (role IN ('passenger', 'operations', 'admin')),
    is_active           BOOLEAN      NOT NULL DEFAULT TRUE,
    email_verified_at   TIMESTAMPTZ,
    created_at          TIMESTAMPTZ  NOT NULL DEFAULT now(),
    updated_at          TIMESTAMPTZ  NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX ux_users_email_lower ON users (LOWER(email));

CREATE TABLE airports (
    id            BIGSERIAL PRIMARY KEY,
    iata_code     VARCHAR(3)   NOT NULL,
    icao_code     VARCHAR(4),
    name          VARCHAR(160) NOT NULL,
    city          VARCHAR(100) NOT NULL,
    state         VARCHAR(100),
    country       VARCHAR(100) NOT NULL,
    latitude      NUMERIC(9,6) NOT NULL CHECK (latitude BETWEEN -90 AND 90),
    longitude     NUMERIC(9,6) NOT NULL CHECK (longitude BETWEEN -180 AND 180),
    time_zone     VARCHAR(64)  NOT NULL,
    is_active     BOOLEAN      NOT NULL DEFAULT TRUE,
    created_at    TIMESTAMPTZ  NOT NULL DEFAULT now(),
    updated_at    TIMESTAMPTZ  NOT NULL DEFAULT now(),
    CONSTRAINT ck_airports_iata CHECK (iata_code ~ '^[A-Z]{3}$')
);
CREATE UNIQUE INDEX ux_airports_iata ON airports (iata_code);
CREATE INDEX ix_airports_city_lower ON airports (LOWER(city));

CREATE TABLE airlines (
    id          BIGSERIAL PRIMARY KEY,
    code        VARCHAR(3)   NOT NULL,
    name        VARCHAR(120) NOT NULL,
    is_demo     BOOLEAN      NOT NULL DEFAULT TRUE,   -- TRUE = sample record, not a real carrier
    created_at  TIMESTAMPTZ  NOT NULL DEFAULT now(),
    CONSTRAINT ck_airlines_code CHECK (code ~ '^[A-Z0-9]{2,3}$')
);
CREATE UNIQUE INDEX ux_airlines_code ON airlines (code);

CREATE TABLE aircraft (
    id                     BIGSERIAL PRIMARY KEY,
    registration           VARCHAR(20)  NOT NULL,
    manufacturer           VARCHAR(60)  NOT NULL,
    model                  VARCHAR(60)  NOT NULL,
    total_seats            INTEGER      NOT NULL CHECK (total_seats > 0),
    status                 VARCHAR(20)  NOT NULL DEFAULT 'active'
                           CHECK (status IN ('active', 'maintenance', 'retired')),
    last_maintenance_on    DATE,
    next_maintenance_due   DATE,
    created_at             TIMESTAMPTZ  NOT NULL DEFAULT now(),
    updated_at             TIMESTAMPTZ  NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX ux_aircraft_registration ON aircraft (registration);

CREATE TABLE flights (
    id                      BIGSERIAL PRIMARY KEY,
    airline_id              BIGINT       NOT NULL REFERENCES airlines (id) ON DELETE RESTRICT,
    flight_number           VARCHAR(10)  NOT NULL,
    origin_airport_id       BIGINT       NOT NULL REFERENCES airports (id) ON DELETE RESTRICT,
    destination_airport_id  BIGINT       NOT NULL REFERENCES airports (id) ON DELETE RESTRICT,
    aircraft_id             BIGINT       REFERENCES aircraft (id) ON DELETE SET NULL,
    departure_at            TIMESTAMPTZ  NOT NULL,
    arrival_at              TIMESTAMPTZ  NOT NULL,
    stops                   SMALLINT     NOT NULL DEFAULT 0 CHECK (stops >= 0),
    status                  VARCHAR(20)  NOT NULL DEFAULT 'scheduled'
                            CHECK (status IN ('scheduled', 'boarding', 'departed', 'in_flight',
                                              'delayed', 'landed', 'cancelled')),
    is_demo                 BOOLEAN      NOT NULL DEFAULT TRUE,
    created_at              TIMESTAMPTZ  NOT NULL DEFAULT now(),
    updated_at              TIMESTAMPTZ  NOT NULL DEFAULT now(),
    CONSTRAINT ck_flights_route CHECK (origin_airport_id <> destination_airport_id),
    CONSTRAINT ck_flights_times CHECK (arrival_at > departure_at),
    CONSTRAINT ux_flights_identity UNIQUE (airline_id, flight_number, departure_at)
);
CREATE INDEX ix_flights_route_departure ON flights (origin_airport_id, destination_airport_id, departure_at);
CREATE INDEX ix_flights_number ON flights (flight_number);
CREATE INDEX ix_flights_departure ON flights (departure_at);
