-- 7.10.0: what the public pages may know of AntiFake (PLAN.md 3.5), in the database of the website (soldat_stats).
-- Apply as the owner of the database (install.py web and install.py antifake do it). Only the background worker of
-- AntiFake (tools/antifake-worker.php, account zs_af_worker) writes these tables; the website's account only reads
-- them. No address, place, computer, Steam account or name of a visit is here, and no account that is empty,
-- unreadable or a server's demo recorder. The archive of visits sends nothing here but two numbers (zs_afpub_state).

-- an account: the name it uses now
CREATE TABLE IF NOT EXISTS zs_afpub_accounts (
  account_id INT NOT NULL PRIMARY KEY, name VARCHAR(64) NOT NULL DEFAULT '', last_visit DATETIME NULL, updated_at DATETIME NOT NULL,
  KEY idx_last (last_visit)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- its visits: when, how long, on which servers (mask of MysqlServerId, 0 unknown)
CREATE TABLE IF NOT EXISTS zs_afpub_visits (
  account_id INT NOT NULL, pos SMALLINT UNSIGNED NOT NULL, started DATETIME NOT NULL, seconds INT NOT NULL DEFAULT 0,
  servers SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (account_id, pos), KEY idx_started (started, account_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- the ZitroStats profiles of an account: a link only with how = 1 (Steam); 2 (computer) and 3 (name) only hide
CREATE TABLE IF NOT EXISTS zs_afpub_profiles (
  account_id INT NOT NULL, server_id INT NOT NULL, profile_id INT NOT NULL, how TINYINT NOT NULL,
  PRIMARY KEY (account_id, server_id, profile_id), KEY idx_profile (server_id, profile_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 7.11.0 (WWW-32): "My AntiFake data" on request, off by default. The website's account inserts an ask (the key of the
-- signed-in person, the profiles of the sign-in as "server:profile,...") and reads the answer; the worker answers in
-- zs_afpub_own (JSON of the person's own accounts linked by Steam, masked addresses, valid 10 minutes) and removes
-- both later. The only right of the website's account here beyond SELECT: INSERT on zs_afpub_own_asks (INS-01).
CREATE TABLE IF NOT EXISTS zs_afpub_own_asks (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, owner BINARY(32) NOT NULL, profiles VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL, done_at DATETIME NULL, result VARCHAR(16) NULL,
  KEY idx_owner (owner, created_at), KEY idx_open (done_at), KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS zs_afpub_own (
  ask_id BIGINT NOT NULL PRIMARY KEY, owner BINARY(32) NOT NULL, made_at DATETIME NOT NULL, expires_at DATETIME NOT NULL,
  data MEDIUMTEXT NOT NULL,
  KEY idx_owner (owner, expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ready, visitors, rows, server_masks, updated, arch_days, day_days, address_days, visit_days, own, map ("zs:af,..." in note)
CREATE TABLE IF NOT EXISTS zs_afpub_state (name VARCHAR(40) NOT NULL PRIMARY KEY, value BIGINT NOT NULL DEFAULT 0, note VARCHAR(255) NULL)
  ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
