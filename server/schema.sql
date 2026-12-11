CREATE TABLE users (
  id            BIGSERIAL PRIMARY KEY,
  username      TEXT UNIQUE NOT NULL,
  password_hash TEXT NOT NULL,
  role          TEXT NOT NULL CHECK (role IN ('owner','attendant')),
  active        BOOLEAN NOT NULL DEFAULT TRUE
);

CREATE TABLE computers (
  id             BIGSERIAL PRIMARY KEY,
  name           TEXT UNIQUE NOT NULL,
  mac            MACADDR UNIQUE NOT NULL,
  ip             INET UNIQUE NOT NULL,
  enrol_code     TEXT UNIQUE,
  token_hash     TEXT UNIQUE,
  boot_id        TEXT,
  last_heartbeat TIMESTAMPTZ
);

CREATE TABLE rates (
  id         BIGSERIAL PRIMARY KEY,
  name       TEXT NOT NULL,
  kind       TEXT NOT NULL CHECK (kind IN ('per_minute','bundle')),
  per_minute NUMERIC(10,2),
  min_charge NUMERIC(10,2) NOT NULL DEFAULT 0,
  minutes    INT,
  price      NUMERIC(10,2),
  speed_kbps INT,
  active     BOOLEAN NOT NULL DEFAULT TRUE,
  CHECK ((kind='per_minute' AND per_minute > 0) OR (kind='bundle' AND minutes > 0 AND price > 0))
);

CREATE TABLE services (
  id     BIGSERIAL PRIMARY KEY,
  name   TEXT NOT NULL,
  price  NUMERIC(10,2) NOT NULL CHECK (price > 0),
  active BOOLEAN NOT NULL DEFAULT TRUE
);

CREATE TABLE shifts (
  id            BIGSERIAL PRIMARY KEY,
  attendant_id  BIGINT NOT NULL REFERENCES users,
  opened_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
  closed_at     TIMESTAMPTZ,
  opening_float NUMERIC(10,2) NOT NULL,
  expected_cash NUMERIC(10,2),
  counted_cash  NUMERIC(10,2)
);
CREATE UNIQUE INDEX one_open_shift ON shifts (attendant_id) WHERE closed_at IS NULL;

CREATE TABLE sessions (
  id             BIGSERIAL PRIMARY KEY,
  computer_id    BIGINT NOT NULL REFERENCES computers,
  rate_id        BIGINT NOT NULL REFERENCES rates,
  mode           TEXT NOT NULL CHECK (mode IN ('prepaid','postpaid')),
  status         TEXT NOT NULL CHECK (status IN ('active','paused','ending','closed')),
  seconds_bought INT NOT NULL DEFAULT 0,
  seconds_paused INT NOT NULL DEFAULT 0,
  time_charge    NUMERIC(10,2) NOT NULL DEFAULT 0,
  started_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
  paused_at      TIMESTAMPTZ,
  ended_at       TIMESTAMPTZ
);
CREATE UNIQUE INDEX one_open_session ON sessions (computer_id) WHERE status IN ('active','paused');

CREATE TABLE sale_items (
  id          BIGSERIAL PRIMARY KEY,
  session_id  BIGINT REFERENCES sessions,
  shift_id    BIGINT NOT NULL REFERENCES shifts,
  description TEXT NOT NULL,
  quantity    INT NOT NULL CHECK (quantity > 0),
  unit_price  NUMERIC(10,2) NOT NULL,
  voided      BOOLEAN NOT NULL DEFAULT FALSE,
  created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE payments (
  id                  BIGSERIAL PRIMARY KEY,
  session_id          BIGINT REFERENCES sessions,
  shift_id            BIGINT REFERENCES shifts,
  computer_id         BIGINT REFERENCES computers,
  rate_id             BIGINT REFERENCES rates,
  purpose             TEXT NOT NULL DEFAULT 'bill' CHECK (purpose IN ('bill','time','voucher','refund')),
  seconds             INT,
  method              TEXT NOT NULL CHECK (method IN ('cash','mpesa')),
  amount              NUMERIC(10,2) NOT NULL,
  status              TEXT NOT NULL CHECK (status IN ('pending','confirmed','failed','unverified')),
  phone               TEXT,
  checkout_request_id TEXT UNIQUE,
  mpesa_receipt       TEXT UNIQUE,
  created_at          TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE payouts (
  id       BIGSERIAL PRIMARY KEY,
  shift_id BIGINT NOT NULL REFERENCES shifts,
  amount   NUMERIC(10,2) NOT NULL CHECK (amount > 0),
  reason   TEXT NOT NULL
);

CREATE TABLE vouchers (
  code       TEXT PRIMARY KEY,
  rate_id    BIGINT NOT NULL REFERENCES rates,
  payment_id BIGINT NOT NULL REFERENCES payments,
  sold_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
  used_at    TIMESTAMPTZ
);

CREATE TABLE commands (
  id          BIGSERIAL PRIMARY KEY,
  computer_id BIGINT NOT NULL REFERENCES computers,
  type        TEXT NOT NULL CHECK (type IN ('restart','shutdown','message')),
  payload     TEXT,
  created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
  done_at     TIMESTAMPTZ,
  result      TEXT
);

CREATE TABLE audit_log (
  id      BIGSERIAL PRIMARY KEY,
  user_id BIGINT REFERENCES users,
  action  TEXT NOT NULL,
  details JSONB,
  at      TIMESTAMPTZ NOT NULL DEFAULT now()
);
