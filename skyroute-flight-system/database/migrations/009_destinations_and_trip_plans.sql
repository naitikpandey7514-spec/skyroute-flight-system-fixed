-- Migration 009: destination catalogue, attractions, and saved trip plans.
-- Budgets are illustrative per-person, per-day estimates. Hotels, transport, and tickets are not modelled here.

CREATE TABLE travel_destinations (
    id                  BIGSERIAL PRIMARY KEY,
    slug                VARCHAR(60)   NOT NULL,
    name                VARCHAR(100)  NOT NULL,
    country             VARCHAR(100)  NOT NULL,
    region              VARCHAR(120)  NOT NULL,
    description         TEXT          NOT NULL,
    best_time           VARCHAR(160),
    min_days            SMALLINT      NOT NULL DEFAULT 2 CHECK (min_days >= 1),
    max_days            SMALLINT      NOT NULL DEFAULT 7,
    budget_per_day_min  NUMERIC(10,2) NOT NULL CHECK (budget_per_day_min >= 0),
    budget_per_day_max  NUMERIC(10,2) NOT NULL,
    nearby_airport_id   BIGINT        REFERENCES airports (id) ON DELETE SET NULL,
    tags                VARCHAR(30)[] NOT NULL DEFAULT '{}',
    is_published        BOOLEAN       NOT NULL DEFAULT TRUE,
    created_at          TIMESTAMPTZ   NOT NULL DEFAULT now(),
    updated_at          TIMESTAMPTZ   NOT NULL DEFAULT now(),
    CONSTRAINT ux_destinations_slug UNIQUE (slug),
    CONSTRAINT ck_destinations_days CHECK (max_days >= min_days),
    CONSTRAINT ck_destinations_budget CHECK (budget_per_day_max >= budget_per_day_min),
    CONSTRAINT ck_destinations_slug CHECK (slug ~ '^[a-z0-9-]{2,60}$')
);

CREATE TABLE destination_attractions (
    id               BIGSERIAL PRIMARY KEY,
    destination_id   BIGINT        NOT NULL REFERENCES travel_destinations (id) ON DELETE CASCADE,
    name             VARCHAR(120)  NOT NULL,
    description      VARCHAR(300)  NOT NULL,
    tags             VARCHAR(30)[] NOT NULL DEFAULT '{}',
    typical_minutes  SMALLINT      NOT NULL DEFAULT 120 CHECK (typical_minutes > 0),
    sort_order       SMALLINT      NOT NULL DEFAULT 0,
    CONSTRAINT ux_attraction_name UNIQUE (destination_id, name)
);

CREATE TABLE saved_trip_plans (
    id              BIGSERIAL PRIMARY KEY,
    user_id         BIGINT        NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    destination_id  BIGINT        NOT NULL REFERENCES travel_destinations (id) ON DELETE RESTRICT,
    title           VARCHAR(120)  NOT NULL,
    start_date      DATE          NOT NULL,
    end_date        DATE          NOT NULL,
    travellers      SMALLINT      NOT NULL CHECK (travellers BETWEEN 1 AND 9),
    budget_band     VARCHAR(10)   NOT NULL CHECK (budget_band IN ('budget', 'mid', 'premium')),
    interests       VARCHAR(30)[] NOT NULL DEFAULT '{}',
    itinerary       JSONB         NOT NULL,
    estimate        JSONB         NOT NULL,
    created_at      TIMESTAMPTZ   NOT NULL DEFAULT now(),
    CONSTRAINT ck_plan_dates CHECK (end_date >= start_date)
);
CREATE INDEX ix_saved_trip_plans_user ON saved_trip_plans (user_id, created_at DESC);
