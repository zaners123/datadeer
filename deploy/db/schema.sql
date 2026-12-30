-- DataDeer PostgreSQL schema
-- ---------------------------------------------------------------------------
-- The legacy app used several MySQL "databases" (userdata, md5, search, fbla).
-- PostgreSQL models these as schemas inside a single database. The PHP data
-- layer (php/db.php -> getPDO("<name>")) selects the matching schema via
-- `SET search_path`.
--
-- NOTE: several legacy column names are reserved words in PostgreSQL and are
-- quoted both here and in the application queries: "user", "in", "out",
-- "length".
-- ---------------------------------------------------------------------------

CREATE SCHEMA IF NOT EXISTS userdata;
CREATE SCHEMA IF NOT EXISTS md5;
CREATE SCHEMA IF NOT EXISTS search;
CREATE SCHEMA IF NOT EXISTS fbla;

-- ===========================================================================
-- userdata
-- ===========================================================================

-- accounts
--   passwordslow : modern password_hash() (bcrypt/argon) value
--   password     : legacy SHA-512 hex, kept only until a user signs in once so
--                  they can be upgraded; NULL afterwards.
CREATE TABLE IF NOT EXISTS userdata.accounts (
    username     varchar(30) PRIMARY KEY,
    password     varchar(128),
    passwordslow text
);

-- remember  ("remember me" tokens; rememberkey is a SHA-256 HASH, not the raw
-- cookie value)
CREATE TABLE IF NOT EXISTS userdata.remember (
    rememberuser varchar(30) PRIMARY KEY
        REFERENCES userdata.accounts(username) ON DELETE CASCADE,
    rememberkey  char(64) NOT NULL
);

-- currency  (DeerCoin ledger: append-only transfers)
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

-- pchat  (private messages)
CREATE TABLE IF NOT EXISTS userdata.pchat (
    msgnum  bigserial PRIMARY KEY,
    msgtime bigint,
    msgfrom varchar(30),
    msgto   varchar(30),
    msg     text,
    msgread integer NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS pchat_to_idx   ON userdata.pchat (msgto);
CREATE INDEX IF NOT EXISTS pchat_from_idx ON userdata.pchat (msgfrom);

-- chat  (group chat rooms)
CREATE TABLE IF NOT EXISTS userdata.chat (
    id       bigserial PRIMARY KEY,
    username varchar(30),
    room     varchar(64),
    text     text
);
CREATE INDEX IF NOT EXISTS chat_room_idx ON userdata.chat (room);

-- chess  (v1 game boards, keyed by share id string)
CREATE TABLE IF NOT EXISTS userdata.chess (
    id   varchar(64) PRIMARY KEY,
    grid text
);

-- game / game_turn  (v2 games)
CREATE TABLE IF NOT EXISTS userdata.game (
    id         bigserial PRIMARY KEY,
    time_start double precision,
    time_end   double precision NOT NULL DEFAULT 0,
    board      text,
    gametype   integer,
    size       varchar(32)
);
CREATE TABLE IF NOT EXISTS userdata.game_turn (
    id     bigint NOT NULL REFERENCES userdata.game(id) ON DELETE CASCADE,
    "user" varchar(30) NOT NULL,
    role   varchar(32),
    turn   integer,
    PRIMARY KEY (id, "user")
);

-- ===========================================================================
-- md5  (hash lookup / rainbow table)
--   "out" stores the 16 raw MD5 bytes (bytea), written via decode(md5(x),'hex')
-- ===========================================================================
CREATE TABLE IF NOT EXISTS md5.hashes (
    "in"     text PRIMARY KEY,
    "out"    bytea,
    "length" integer DEFAULT 0
);
CREATE INDEX IF NOT EXISTS hashes_out_idx    ON md5.hashes ("out");
CREATE INDEX IF NOT EXISTS hashes_length_idx ON md5.hashes ("length");

-- ===========================================================================
-- search  (page search index)
-- ===========================================================================
CREATE TABLE IF NOT EXISTS search.url (
    urlid       bigint PRIMARY KEY,
    url         text,
    title       text,
    description text
);
CREATE TABLE IF NOT EXISTS search.keyword (
    keyword varchar(128),
    urlid   bigint
);
CREATE INDEX IF NOT EXISTS keyword_kw_idx ON search.keyword (keyword);

-- ===========================================================================
-- fbla  (community-service tracker; feature currently DISABLED in the app)
-- ===========================================================================
CREATE TABLE IF NOT EXISTS fbla.students (
    id        bigserial PRIMARY KEY,
    admin     varchar(30),
    firstname varchar(100),
    lastname  varchar(100),
    grade     integer
);

-- ===========================================================================
-- Grant the least-privilege application role access to everything it needs.
-- The role/password are created by the StatefulSet init (see k8s manifests).
-- ===========================================================================
DO $$
BEGIN
    IF EXISTS (SELECT FROM pg_roles WHERE rolname = 'website') THEN
        GRANT USAGE ON SCHEMA userdata, md5, search, fbla TO website;
        GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA userdata, md5, search, fbla TO website;
        GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA userdata, md5, search, fbla TO website;
        ALTER DEFAULT PRIVILEGES IN SCHEMA userdata, md5, search, fbla
            GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO website;
        ALTER DEFAULT PRIVILEGES IN SCHEMA userdata, md5, search, fbla
            GRANT USAGE, SELECT ON SEQUENCES TO website;
    END IF;
END
$$;
