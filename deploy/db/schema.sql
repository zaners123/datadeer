-- DataDeer PostgreSQL schema
-- ---------------------------------------------------------------------------
-- The legacy app used several MySQL "databases" (userdata, md5, search, fbla,
-- ...). PostgreSQL models these as schemas inside a single database. The PHP
-- data layer (php/db.php -> getPDO("<name>")) selects the matching schema via
-- `SET search_path`.
--
-- This file provisions the schemas and the fully-migrated CORE tables
-- (userdata). Feature schemas (md5, search, fbla) are created empty here; their
-- tables are added as each feature is ported off MySQL (see deploy/db/README.md).
-- ---------------------------------------------------------------------------

CREATE SCHEMA IF NOT EXISTS userdata;
CREATE SCHEMA IF NOT EXISTS md5;
CREATE SCHEMA IF NOT EXISTS search;
CREATE SCHEMA IF NOT EXISTS fbla;

-- ---------------------------------------------------------------------------
-- userdata.accounts
--   passwordslow : modern password_hash() (bcrypt/argon) value
--   password     : legacy SHA-512 hex, kept only until a user signs in once so
--                  they can be upgraded; NULL afterwards.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS userdata.accounts (
    username     varchar(30) PRIMARY KEY,
    password     varchar(128),          -- legacy sha512 (nullable, deprecated)
    passwordslow text                   -- password_hash() output
);

-- ---------------------------------------------------------------------------
-- userdata.remember  ("remember me" tokens)
--   rememberkey is stored as a SHA-256 HASH of the cookie value, never the
--   raw token, so a DB leak cannot be replayed as a login.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS userdata.remember (
    rememberuser varchar(30) PRIMARY KEY
        REFERENCES userdata.accounts(username) ON DELETE CASCADE,
    rememberkey  char(64) NOT NULL
);

-- ---------------------------------------------------------------------------
-- userdata.currency  (DeerCoin ledger: append-only double-entry transfers)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS userdata.currency (
    id       bigserial PRIMARY KEY,
    fromuser varchar(30) NOT NULL,
    touser   varchar(30) NOT NULL,
    "time"   double precision NOT NULL,
    value    bigint NOT NULL CHECK (value >= 0),
    reason   text
);
CREATE INDEX IF NOT EXISTS currency_touser_idx   ON userdata.currency (touser);
CREATE INDEX IF NOT EXISTS currency_fromuser_idx ON userdata.currency (fromuser);

-- ---------------------------------------------------------------------------
-- Grant the application role access to everything it needs.
-- The role/password are created by the StatefulSet init (see k8s manifests).
-- ---------------------------------------------------------------------------
DO $$
BEGIN
    IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'website') THEN
        GRANT USAGE ON SCHEMA userdata, md5, search, fbla TO website;
        GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA userdata TO website;
        GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA userdata TO website;
        ALTER DEFAULT PRIVILEGES IN SCHEMA userdata
            GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO website;
        ALTER DEFAULT PRIVILEGES IN SCHEMA userdata
            GRANT USAGE, SELECT ON SEQUENCES TO website;
    END IF;
END
$$;
