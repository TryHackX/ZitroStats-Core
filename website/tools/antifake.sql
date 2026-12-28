-- 7.10.0: AntiFake Extended on the website (PLAN.md 3.4, 3.9). Apply as the owner of the database of AntiFake
-- (soldat_antifake, the one its game servers share with Engine = mysql), never as a website account: install.py
-- antifake does it, or install.py antifake-grants prints it with the grants of the three accounts.
--
-- afx_* is the index the background worker (tools/antifake-worker.php) builds from af_db_profiles, af_db_geo and
-- af_db_verdicts: it can always be built again from them (antifake-worker.php --rebuild), except the journal afx_audit.
-- afa_* is the archive of visits and days of activity: AntiFake cuts its own visits (200 an account), the archive
-- keeps every visit it saw, so it can never be built again. --rebuild never touches it, backups keep it with its
-- data, a rollback never drops it, and a later change of it is always an ALTER (afa_state holds the schema number).
--
-- Every address column has one collation, utf8mb4_nopad_bin like afx_entries.value: "Bob" and "Bob " are two keys,
-- and the joins on an address use their indexes. Account numbers are the ones of the database (af_db_profiles.id),
-- the number a game shows is id - 1. Dates are the wall clock of the game servers, without a time zone.

-- one row an account: what the record says now. state: 0 good, 1 empty, 2 unreadable record, 3 failed to be written
-- into the index, 4 the demo recorder of a server (only this row, nothing else of it anywhere)
CREATE TABLE IF NOT EXISTS afx_accounts (
  id INT NOT NULL,
  state TINYINT NOT NULL DEFAULT 0,
  note VARCHAR(190) NULL,
  name VARCHAR(64) NOT NULL DEFAULT '', name_plain VARCHAR(64) CHARACTER SET ascii NOT NULL DEFAULT '',
  steam VARCHAR(32) NULL, computer VARCHAR(32) NULL, address VARCHAR(46) COLLATE utf8mb4_nopad_bin NULL,
  registered DATETIME NULL, last_played DATETIME NULL,
  time_played BIGINT NOT NULL DEFAULT 0, time_spectator BIGINT NOT NULL DEFAULT 0, logins BIGINT NOT NULL DEFAULT 0,
  names SMALLINT UNSIGNED NOT NULL DEFAULT 0, steams SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  computers SMALLINT UNSIGNED NOT NULL DEFAULT 0, addresses SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  visits SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  last_visit DATETIME NULL, last_country VARCHAR(4) NULL, visit_flags TINYINT UNSIGNED NOT NULL DEFAULT 0,
  steam_id VARCHAR(24) NULL, steam_persona VARCHAR(64) NULL, steam_country VARCHAR(4) NULL,
  steam_created DATE NULL, steam_fetched DATETIME NULL, steam_visible TINYINT NOT NULL DEFAULT 0,
  vac_bans TINYINT UNSIGNED NOT NULL DEFAULT 0, game_bans TINYINT UNSIGNED NOT NULL DEFAULT 0,
  community_ban TINYINT NOT NULL DEFAULT 0, trade_ban TINYINT NOT NULL DEFAULT 0, days_since_ban SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  bans_unsure TINYINT NOT NULL DEFAULT 0,
  keys_hash CHAR(40) CHARACTER SET ascii NOT NULL DEFAULT '',
  src_version BIGINT NOT NULL DEFAULT 0, src_seq BIGINT NOT NULL DEFAULT 0, src_server INT NOT NULL DEFAULT 0,
  src_updated DATETIME NULL, src_bytes INT NOT NULL DEFAULT 0, indexed_at DATETIME NOT NULL,
  PRIMARY KEY (id), KEY idx_state (state), KEY idx_last (last_played), KEY idx_plain (name_plain),
  KEY idx_steam (steam), KEY idx_computer (computer), KEY idx_address (address),
  KEY idx_country (last_country, last_played), KEY idx_registered (registered)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- a table made by an earlier version: 1 when Steam's last answer did not say whether the account has bans
ALTER TABLE afx_accounts ADD COLUMN IF NOT EXISTS bans_unsure TINYINT NOT NULL DEFAULT 0 AFTER days_since_ban;

-- the four lists of an account: names (kind 0), Steam accounts (1), computers (2), addresses (3); plain is the
-- searchable form of a name and the /24 network of an address
CREATE TABLE IF NOT EXISTS afx_entries (
  account_id INT NOT NULL, kind TINYINT NOT NULL,
  value VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_nopad_bin NOT NULL,
  plain VARCHAR(64) CHARACTER SET ascii NOT NULL DEFAULT '',
  logins BIGINT NOT NULL DEFAULT 0, time_played BIGINT NOT NULL DEFAULT 0, time_spectator BIGINT NOT NULL DEFAULT 0,
  first_used DATETIME NULL, last_used DATETIME NULL, is_current TINYINT NOT NULL DEFAULT 0,
  PRIMARY KEY (account_id, kind, value), KEY idx_value (kind, value, account_id),
  KEY idx_plain (kind, plain, account_id), KEY idx_used (kind, last_used)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- the visits AntiFake keeps of an account (the newest 200), in the order of the record; servers is the mask of
-- MysqlServerId 1 to 16 (AntiFake 2.2.0), 0 unknown
CREATE TABLE IF NOT EXISTS afx_visits (
  account_id INT NOT NULL, pos SMALLINT UNSIGNED NOT NULL,
  started DATETIME NOT NULL, seconds INT NOT NULL DEFAULT 0,
  name VARCHAR(64) NOT NULL DEFAULT '', address VARCHAR(46) COLLATE utf8mb4_nopad_bin NOT NULL DEFAULT '',
  computer VARCHAR(32) NOT NULL DEFAULT '', country VARCHAR(4) NOT NULL DEFAULT '',
  confidence TINYINT UNSIGNED NOT NULL DEFAULT 0, flags TINYINT UNSIGNED NOT NULL DEFAULT 0,
  servers SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (account_id, pos), KEY idx_started (started, account_id),
  KEY idx_country (country, started), KEY idx_address (address, started)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- the places of the addresses (af_db_geo)
CREATE TABLE IF NOT EXISTS afx_geo (
  address VARCHAR(46) COLLATE utf8mb4_nopad_bin NOT NULL, place_id INT NOT NULL DEFAULT 0,
  continent VARCHAR(32) NULL, continent_code VARCHAR(8) NULL, country VARCHAR(64) NULL, country_code VARCHAR(8) NULL,
  region VARCHAR(64) NULL, city VARCHAR(64) NULL, zip VARCHAR(16) NULL, timezone VARCHAR(32) NULL,
  isp VARCHAR(96) NULL, reverse_dns VARCHAR(128) NULL,
  mobile TINYINT NOT NULL DEFAULT 0, proxy TINYINT NOT NULL DEFAULT 0, hosting TINYINT NOT NULL DEFAULT 0,
  looked_up DATETIME NULL, src_seq BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (address), KEY idx_place (place_id), KEY idx_isp (isp), KEY idx_looked (looked_up)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- a place is a country, a city and a provider
CREATE TABLE IF NOT EXISTS afx_places (
  place_id INT NOT NULL AUTO_INCREMENT, country_code VARCHAR(8) NOT NULL DEFAULT '', region VARCHAR(64) NOT NULL DEFAULT '',
  city VARCHAR(64) NOT NULL DEFAULT '', isp VARCHAR(96) NOT NULL DEFAULT '', accounts INT NOT NULL DEFAULT 0,
  PRIMARY KEY (place_id), UNIQUE KEY uq_place (country_code, city, isp), KEY idx_accounts (accounts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS afx_account_places (
  account_id INT NOT NULL, place_id INT NOT NULL, addresses SMALLINT UNSIGNED NOT NULL DEFAULT 0, last_used DATETIME NULL,
  PRIMARY KEY (account_id, place_id), KEY idx_place (place_id, last_used)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- two accounts with something in common, a < b: bits 1 computer, 2 address, 4 Steam, 8 /24 network (LINK_* of
-- AntiFake); the patterns of time and days (handovers ... days_skipped) come with the multi-account screens
CREATE TABLE IF NOT EXISTS afx_links (
  a INT NOT NULL, b INT NOT NULL,
  bits TINYINT UNSIGNED NOT NULL,
  score TINYINT UNSIGNED NOT NULL, signals TINYINT UNSIGNED NOT NULL, name_sim TINYINT UNSIGNED NOT NULL DEFAULT 0,
  shared_computers SMALLINT UNSIGNED NOT NULL DEFAULT 0, shared_addresses SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  handovers SMALLINT UNSIGNED NOT NULL DEFAULT 0, overlaps SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  days_both SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  days_a SMALLINT UNSIGNED NOT NULL DEFAULT 0, days_b SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  day_turns SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  days_from DATE NULL, days_skipped SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (a, b), KEY idx_b (b), KEY idx_score (score, signals)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- the decisions of the admins about two accounts, copied from af_db_verdicts (the panel never reads the exchange
-- tables); verdict 0 is a decision taken back
CREATE TABLE IF NOT EXISTS afx_verdicts (
  a INT NOT NULL, b INT NOT NULL, verdict TINYINT NOT NULL DEFAULT 0,
  decided DATETIME NULL, decided_by VARCHAR(32) NULL, src_seq BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (a, b), KEY idx_b (b), KEY idx_verdict (verdict)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- an AntiFake account and the ZitroStats profiles of the same player: how 1 by Steam, 2 by the computer (steam_id
-- H:<md5>), 3 by the name only
CREATE TABLE IF NOT EXISTS afx_profiles (
  account_id INT NOT NULL, server_id INT NOT NULL, profile_id INT NOT NULL,
  how TINYINT NOT NULL,
  PRIMARY KEY (account_id, server_id, profile_id), KEY idx_profile (server_id, profile_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- the journal of looks into the data and of changes: the panel may only add and read it, the worker adds its own
-- entries and drops the ones older than audit_days. A value is kept masked and as an HMAC, never whole.
CREATE TABLE IF NOT EXISTS afx_audit (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, at_time INT UNSIGNED NOT NULL,
  actor_type VARCHAR(12) NOT NULL, actor_name VARCHAR(64) NOT NULL, action VARCHAR(24) NOT NULL,
  account_id INT NULL,
  target_show VARCHAR(64) NOT NULL DEFAULT '',
  target_hash CHAR(64) CHARACTER SET ascii NOT NULL DEFAULT '',
  detail VARCHAR(400) NOT NULL DEFAULT '', network CHAR(64) CHARACTER SET ascii NOT NULL DEFAULT '',
  KEY idx_time (at_time), KEY idx_actor (actor_name, at_time), KEY idx_action (action, at_time), KEY idx_hash (target_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- jobs the panel leaves for the worker: rebuild, verify, links, and site - the switches the worker needs (the public
-- list, its clocks, the map of the servers) as JSON in payload: the worker never reads the website's data_dir
CREATE TABLE IF NOT EXISTS afx_jobs (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, kind VARCHAR(16) NOT NULL,
  admin VARCHAR(64) NOT NULL, created_at DATETIME NOT NULL, done_at DATETIME NULL, result VARCHAR(255) NULL,
  payload TEXT NULL,
  KEY idx_open (done_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- the state of the index (the worker writes it, the panel reads it)
CREATE TABLE IF NOT EXISTS afx_state (name VARCHAR(40) NOT NULL PRIMARY KEY, value BIGINT NOT NULL DEFAULT 0, note VARCHAR(255) NULL)
  ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------- the archive of visits and days (PLAN.md 3.9) ----------------

-- every visit the worker saw in the record of an account, kept for archive_visit_days. The key is the one AntiFake
-- knows a visit by (its start and its address); live 1 = still on the account's list in AntiFake, 0 = gone from there,
-- kept here. last_seen: the game clock (updated_at of the record) when its seconds last grew, NULL for a visit known
-- only finished (the first filling, a feed from an older copy).
CREATE TABLE IF NOT EXISTS afa_visits (
  account_id INT NOT NULL,
  started DATETIME NOT NULL,
  address VARCHAR(46) COLLATE utf8mb4_nopad_bin NOT NULL DEFAULT '',
  seconds INT NOT NULL DEFAULT 0,
  name VARCHAR(64) NOT NULL DEFAULT '', computer VARCHAR(32) NOT NULL DEFAULT '', country VARCHAR(4) NOT NULL DEFAULT '',
  confidence TINYINT UNSIGNED NOT NULL DEFAULT 0, flags TINYINT UNSIGNED NOT NULL DEFAULT 0,
  servers SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  live TINYINT NOT NULL DEFAULT 1,
  first_seen DATETIME NOT NULL,
  last_seen DATETIME NULL,
  PRIMARY KEY (account_id, started, address),
  KEY idx_started (started, account_id), KEY idx_address (address, started), KEY idx_country (country, started)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- the days an account played, on the game clock: the seconds of the day (a visit over midnight is split), the visits
-- that started that day, the mask of servers; is_first marks the first day of an account with its whole history,
-- adjusted a day that got time by the game clock (a stretched visit). No address, computer or name.
CREATE TABLE IF NOT EXISTS afa_days (
  account_id INT NOT NULL, day DATE NOT NULL,
  seconds INT NOT NULL DEFAULT 0,
  visits SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  servers SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  is_first TINYINT NOT NULL DEFAULT 0,
  adjusted TINYINT NOT NULL DEFAULT 0,
  PRIMARY KEY (account_id, day), KEY idx_day (day, account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- the sums of days, weeks (from Monday) and months (kind 1, 2, 3): numbers only, no account
CREATE TABLE IF NOT EXISTS afa_totals (
  kind TINYINT NOT NULL,
  first_day DATE NOT NULL,
  accounts INT NOT NULL DEFAULT 0,
  new_accounts INT NOT NULL DEFAULT 0,
  visits INT NOT NULL DEFAULT 0, seconds BIGINT NOT NULL DEFAULT 0,
  stale TINYINT NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (kind, first_day), KEY idx_stale (stale)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- the archive's state of an account: the oldest visit it ever had under this number (whose number it is), the time
-- counters of the record at the last change (the gaps), hold = the number looks given anew (nothing written, removed or
-- shown), the visits of the record with an unreadable start and with a start in the future
CREATE TABLE IF NOT EXISTS afa_accounts (
  account_id INT NOT NULL PRIMARY KEY,
  first_visit DATETIME NULL,
  time_total BIGINT NOT NULL DEFAULT 0,
  hold TINYINT NOT NULL DEFAULT 0,
  bad_visits SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  future_visits SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  src_seq BIGINT NOT NULL DEFAULT 0, checked_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- where the archive of an account is not whole: kind 1 history cut before the archive began, 2 a gap after a break of
-- the worker; seconds missing (0 unknown)
CREATE TABLE IF NOT EXISTS afa_gaps (
  account_id INT NOT NULL, kind TINYINT NOT NULL,
  from_day DATE NOT NULL, to_day DATE NOT NULL,
  seconds BIGINT NOT NULL DEFAULT 0,
  found_at DATETIME NOT NULL,
  PRIMARY KEY (account_id, kind, from_day), KEY idx_to (to_day)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- the state of the archive, apart from afx_state: it outlives a rebuild of the index and a restore from a copy
CREATE TABLE IF NOT EXISTS afa_state (name VARCHAR(40) NOT NULL PRIMARY KEY, value BIGINT NOT NULL DEFAULT 0, note VARCHAR(255) NULL)
  ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
