-- Migration 003: account profile, saved passengers, server-side sessions, password resets,
-- rate limiting, audit log, and simulated mail outbox.

ALTER TABLE users
    ADD COLUMN terms_accepted_at  TIMESTAMPTZ,
    ADD COLUMN password_changed_at TIMESTAMPTZ,
    ADD COLUMN last_login_at      TIMESTAMPTZ;

CREATE TABLE user_profiles (
    user_id            BIGINT PRIMARY KEY REFERENCES users (id) ON DELETE CASCADE,
    address_line       VARCHAR(200),
    city               VARCHAR(100),
    state              VARCHAR(100),
    postal_code        VARCHAR(12),
    country            VARCHAR(100),
    nationality        VARCHAR(100),
    preferred_cabin    VARCHAR(20) NOT NULL DEFAULT 'economy'
                       CHECK (preferred_cabin IN ('economy', 'premium_economy', 'business', 'first')),
    preferred_seat     VARCHAR(10) NOT NULL DEFAULT 'any'
                       CHECK (preferred_seat IN ('window', 'aisle', 'middle', 'any')),
    newsletter_opt_in  BOOLEAN NOT NULL DEFAULT FALSE,
    updated_at         TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- Saved passengers store only the details needed to pre-fill a booking.
-- Passport numbers are deliberately NOT stored (data minimisation); they are collected per booking when required.
CREATE TABLE saved_passengers (
    id             BIGSERIAL PRIMARY KEY,
    user_id        BIGINT       NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    full_name      VARCHAR(120) NOT NULL,
    date_of_birth  DATE         NOT NULL CHECK (date_of_birth <= CURRENT_DATE),
    gender         VARCHAR(20)  CHECK (gender IN ('female', 'male', 'other', 'prefer_not_to_say')),
    nationality    VARCHAR(100),
    relation_type  VARCHAR(20)  NOT NULL DEFAULT 'other'
                   CHECK (relation_type IN ('self', 'family', 'friend', 'other')),
    created_at     TIMESTAMPTZ  NOT NULL DEFAULT now(),
    updated_at     TIMESTAMPTZ  NOT NULL DEFAULT now()
);
CREATE INDEX ix_saved_passengers_user ON saved_passengers (user_id);

-- Server-side sessions. The browser holds a random token; the database stores only its SHA-256 hash.
CREATE TABLE user_sessions (
    id                   BIGSERIAL PRIMARY KEY,
    user_id              BIGINT       NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    token_hash           CHAR(64)     NOT NULL UNIQUE,
    csrf_token           CHAR(64)     NOT NULL,
    ip_address           VARCHAR(45),
    user_agent           VARCHAR(255),
    created_at           TIMESTAMPTZ  NOT NULL DEFAULT now(),
    last_seen_at         TIMESTAMPTZ  NOT NULL DEFAULT now(),
    idle_expires_at      TIMESTAMPTZ  NOT NULL,
    absolute_expires_at  TIMESTAMPTZ  NOT NULL,
    CONSTRAINT ck_session_expiry CHECK (absolute_expires_at > created_at)
);
CREATE INDEX ix_user_sessions_user ON user_sessions (user_id);
CREATE INDEX ix_user_sessions_absolute ON user_sessions (absolute_expires_at);

-- Password reset tokens are single-use and short-lived. Only the hash is stored.
CREATE TABLE password_reset_tokens (
    id           BIGSERIAL PRIMARY KEY,
    user_id      BIGINT      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    token_hash   CHAR(64)    NOT NULL UNIQUE,
    expires_at   TIMESTAMPTZ NOT NULL,
    used_at      TIMESTAMPTZ,
    created_at   TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX ix_reset_tokens_user ON password_reset_tokens (user_id);

-- Fixed-window rate limiting. Keys are hashed or composed identifiers, never raw passwords.
CREATE TABLE rate_limits (
    bucket_key    VARCHAR(190) PRIMARY KEY,
    hits          INTEGER      NOT NULL CHECK (hits >= 0),
    window_start  TIMESTAMPTZ  NOT NULL
);

CREATE TABLE audit_logs (
    id             BIGSERIAL PRIMARY KEY,
    actor_user_id  BIGINT REFERENCES users (id) ON DELETE SET NULL,
    action         VARCHAR(80)  NOT NULL,
    entity_type    VARCHAR(60)  NOT NULL,
    entity_id      VARCHAR(60),
    metadata       JSONB        NOT NULL DEFAULT '{}'::jsonb,
    ip_address     VARCHAR(45),
    created_at     TIMESTAMPTZ  NOT NULL DEFAULT now()
);
CREATE INDEX ix_audit_logs_created ON audit_logs (created_at);
CREATE INDEX ix_audit_logs_actor ON audit_logs (actor_user_id);

-- Messages are stored here instead of being sent when no mail provider is configured.
-- status 'simulated' means nothing left the system.
CREATE TABLE mail_outbox (
    id           BIGSERIAL PRIMARY KEY,
    to_address   VARCHAR(190) NOT NULL,
    subject      VARCHAR(200) NOT NULL,
    body         TEXT         NOT NULL,
    status       VARCHAR(12)  NOT NULL DEFAULT 'simulated' CHECK (status IN ('simulated', 'sent', 'failed')),
    created_at   TIMESTAMPTZ  NOT NULL DEFAULT now()
);
