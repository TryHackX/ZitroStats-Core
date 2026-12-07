-- ZitroStats 7.1.0: favourites, ratings tied to the player's account, limits and moderation.
-- 7.2.0 adds the players' requests and their notifications (the last three tables).
-- The owner of the database runs this (install.py grants / deploy.py web); the website account gets
-- per-table rights. All times are unix seconds. A map's target is its name in lower case; a run's is
-- run_id@run_date, as in zs_web_ratings.

CREATE TABLE IF NOT EXISTS zs_web_members (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  owner BINARY(32) NOT NULL,
  display VARCHAR(64) NOT NULL DEFAULT '',
  home_sid INT NOT NULL DEFAULT 0,
  home_pid INT NOT NULL DEFAULT 0,
  fav_visibility ENUM('public','members','private') NULL,
  rated_visibility ENUM('public','members','private') NULL,
  role ENUM('member','moderator') NOT NULL DEFAULT 'member',
  hold_until INT UNSIGNED NOT NULL DEFAULT 0,
  rate_until INT UNSIGNED NOT NULL DEFAULT 0,
  rate_by ENUM('system','mod','admin') NULL,
  rate_reason VARCHAR(200) NOT NULL DEFAULT '',
  fav_until INT UNSIGNED NOT NULL DEFAULT 0,
  fav_by ENUM('system','mod','admin') NULL,
  fav_reason VARCHAR(200) NOT NULL DEFAULT '',
  flagged_at INT UNSIGNED NOT NULL DEFAULT 0,
  -- the last look of a moderator: the burst detection counts only ratings changed after it
  reviewed_at INT UNSIGNED NOT NULL DEFAULT 0,
  noticed TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created INT UNSIGNED NOT NULL,
  last_seen INT UNSIGNED NOT NULL,
  UNIQUE KEY by_owner (owner),
  KEY by_role (role),
  KEY by_flag (flagged_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS zs_web_favorites (
  owner BINARY(32) NOT NULL,
  server_id INT NOT NULL,
  target VARBINARY(320) NOT NULL,
  name VARCHAR(120) NOT NULL,
  created INT UNSIGNED NOT NULL,
  PRIMARY KEY (owner,server_id,target),
  KEY by_target (server_id,target),
  KEY by_time (owner,created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Every rating made by a signed-in player since 7.1.0. zs_web_ratings keeps exactly the counted ones
-- (the averages and the game's !randomrated read only that table).
CREATE TABLE IF NOT EXISTS zs_web_member_ratings (
  owner BINARY(32) NOT NULL,
  server_id INT NOT NULL,
  kind ENUM('map','run') NOT NULL,
  target VARBINARY(320) NOT NULL,
  voter BINARY(32) NOT NULL,
  score TINYINT UNSIGNED NOT NULL CHECK (score BETWEEN 1 AND 10),
  state ENUM('counted','held','hidden') NOT NULL DEFAULT 'counted',
  -- who hid it: a moderator does not restore what an admin hid
  hidden_by ENUM('system','mod','admin') NULL,
  name VARCHAR(200) NOT NULL DEFAULT '',
  map VARCHAR(120) NOT NULL DEFAULT '',
  created INT UNSIGNED NOT NULL,
  updated INT UNSIGNED NOT NULL,
  -- the last change that counted for the limits (one correction within a minute after it is free)
  event_at INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (owner,server_id,kind,target),
  KEY by_voter (server_id,kind,target,voter),
  KEY by_state (state,updated),
  KEY by_time (updated),
  KEY by_owner_time (owner,updated)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Counters of the limits only: no map and no score.
CREATE TABLE IF NOT EXISTS zs_web_member_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  at_time INT UNSIGNED NOT NULL,
  owner BINARY(32) NOT NULL,
  network BINARY(16) NOT NULL,
  action ENUM('rate','fav') NOT NULL,
  KEY by_owner (owner,action,at_time),
  KEY by_network (network,action,at_time),
  KEY by_time (at_time)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS zs_web_moderation_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  at_time INT UNSIGNED NOT NULL,
  actor_type ENUM('system','mod','admin') NOT NULL,
  actor_owner BINARY(32) NULL,
  actor_name VARCHAR(64) NOT NULL DEFAULT '',
  action VARCHAR(32) NOT NULL,
  subject_id INT UNSIGNED NOT NULL DEFAULT 0,
  subject_name VARCHAR(64) NOT NULL DEFAULT '',
  server_id INT NOT NULL DEFAULT 0,
  kind VARCHAR(8) NOT NULL DEFAULT '',
  target VARBINARY(320) NOT NULL DEFAULT '',
  detail VARCHAR(400) NOT NULL DEFAULT '',
  KEY by_time (at_time),
  KEY by_subject (subject_id,at_time),
  KEY by_actor (actor_owner,at_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 7.2.0: the players' requests (lib/requests.php): a map for the rotation of a server, or a map of Climb
-- marked as coop. One open request a map and kind (open_key = kind:target, NULL once decided); the players
-- who asked are in zs_web_request_votes. job: the rotation's job id or d<id of zs_climb_decisions>;
-- result: ok, or why the game host refused it (state failed).
CREATE TABLE IF NOT EXISTS zs_web_requests (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  server_id INT NOT NULL,
  kind ENUM('rotation','coop') NOT NULL,
  target VARBINARY(480) NOT NULL,
  name VARCHAR(120) NOT NULL,
  state ENUM('open','approved','rejected','failed') NOT NULL DEFAULT 'open',
  created INT UNSIGNED NOT NULL,
  decided_at INT UNSIGNED NOT NULL DEFAULT 0,
  decided_by VARCHAR(64) NOT NULL DEFAULT '',
  decided_type ENUM('system','mod','admin') NULL,
  reason VARCHAR(200) NOT NULL DEFAULT '',
  job VARCHAR(40) NOT NULL DEFAULT '',
  result VARCHAR(255) NOT NULL DEFAULT '',
  open_key VARBINARY(490) NULL,
  UNIQUE KEY by_open (server_id,open_key),
  KEY by_target (server_id,kind,target,state),
  KEY by_state (state,decided_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS zs_web_request_votes (
  request_id INT UNSIGNED NOT NULL,
  owner BINARY(32) NOT NULL,
  created INT UNSIGNED NOT NULL,
  PRIMARY KEY (request_id,owner),
  KEY by_owner (owner,created)
) ENGINE=InnoDB;

-- What a player should hear of: his requests decided, what the moderation did to his ratings and his account.
-- seen: when he saw it (0 = unread). Kept 90 days after seen, a year at most (community_gc).
CREATE TABLE IF NOT EXISTS zs_web_notifications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  owner BINARY(32) NOT NULL,
  created INT UNSIGNED NOT NULL,
  seen INT UNSIGNED NOT NULL DEFAULT 0,
  kind VARCHAR(24) NOT NULL,
  server_id INT NOT NULL DEFAULT 0,
  target VARCHAR(200) NOT NULL DEFAULT '',
  detail VARCHAR(400) NOT NULL DEFAULT '',
  KEY by_owner (owner,seen,created),
  KEY by_time (created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
