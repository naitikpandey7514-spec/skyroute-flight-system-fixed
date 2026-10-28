-- Migration 004: rescheduling rules per cabin (shown on flight details, enforced in Phase 7).
ALTER TABLE fare_classes
    ADD COLUMN reschedule_allowed      BOOLEAN      NOT NULL DEFAULT TRUE,
    ADD COLUMN reschedule_fee_percent  NUMERIC(5,2) NOT NULL DEFAULT 0
                                       CHECK (reschedule_fee_percent BETWEEN 0 AND 100);

-- Demo rule values. These are not airline policy.
UPDATE fare_classes SET reschedule_fee_percent = CASE cabin_class
    WHEN 'economy' THEN 25
    WHEN 'premium_economy' THEN 15
    ELSE 0 END;

-- Supports search by route and local departure date.
CREATE INDEX IF NOT EXISTS ix_flight_fares_cabin_active ON flight_fares (cabin_class) WHERE is_active;
