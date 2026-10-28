-- Migration 008: admin operations support: flight disruption fields, status history, aircraft maintenance windows,
-- crew management, and rosters.

ALTER TABLE flights
    ADD COLUMN delay_minutes  INTEGER     NOT NULL DEFAULT 0 CHECK (delay_minutes >= 0),
    ADD COLUMN cancelled_at   TIMESTAMPTZ,
    ADD COLUMN cancel_reason  VARCHAR(200);

CREATE TABLE flight_status_history (
    id          BIGSERIAL PRIMARY KEY,
    flight_id   BIGINT       NOT NULL REFERENCES flights (id) ON DELETE CASCADE,
    status      VARCHAR(20)  NOT NULL,
    note        VARCHAR(200),
    changed_by  BIGINT       REFERENCES users (id) ON DELETE SET NULL,
    changed_at  TIMESTAMPTZ  NOT NULL DEFAULT now()
);
CREATE INDEX ix_flight_status_history_flight ON flight_status_history (flight_id, changed_at);

CREATE TABLE aircraft_maintenance (
    id           BIGSERIAL PRIMARY KEY,
    aircraft_id  BIGINT       NOT NULL REFERENCES aircraft (id) ON DELETE CASCADE,
    from_at      TIMESTAMPTZ  NOT NULL,
    to_at        TIMESTAMPTZ  NOT NULL,
    notes        VARCHAR(200),
    created_at   TIMESTAMPTZ  NOT NULL DEFAULT now(),
    CONSTRAINT ck_maintenance_window CHECK (to_at > from_at)
);
CREATE INDEX ix_maintenance_aircraft ON aircraft_maintenance (aircraft_id, from_at);

CREATE TABLE crew_members (
    id              BIGSERIAL PRIMARY KEY,
    employee_code   VARCHAR(12)  NOT NULL,
    full_name       VARCHAR(120) NOT NULL,
    crew_role       VARCHAR(20)  NOT NULL CHECK (crew_role IN ('pilot', 'co_pilot', 'cabin_crew', 'purser')),
    license_expiry  DATE,
    is_active       BOOLEAN      NOT NULL DEFAULT TRUE,
    created_at      TIMESTAMPTZ  NOT NULL DEFAULT now(),
    updated_at      TIMESTAMPTZ  NOT NULL DEFAULT now(),
    CONSTRAINT ux_crew_employee_code UNIQUE (employee_code),
    CONSTRAINT ck_crew_employee_code CHECK (employee_code ~ '^[A-Z0-9-]{3,12}$')
);

CREATE TABLE crew_rosters (
    id               BIGSERIAL PRIMARY KEY,
    crew_member_id   BIGINT       NOT NULL REFERENCES crew_members (id) ON DELETE CASCADE,
    flight_id        BIGINT       NOT NULL REFERENCES flights (id) ON DELETE CASCADE,
    duty_start       TIMESTAMPTZ  NOT NULL,
    duty_end         TIMESTAMPTZ  NOT NULL,
    created_by       BIGINT       REFERENCES users (id) ON DELETE SET NULL,
    created_at       TIMESTAMPTZ  NOT NULL DEFAULT now(),
    CONSTRAINT ck_roster_window CHECK (duty_end > duty_start),
    CONSTRAINT ux_roster_crew_flight UNIQUE (crew_member_id, flight_id)
);
CREATE INDEX ix_roster_crew_time ON crew_rosters (crew_member_id, duty_start);
