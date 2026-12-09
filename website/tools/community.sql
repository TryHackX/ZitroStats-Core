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
  follow_checked INT UNSIGNED NOT NULL DEFAULT 0,
  follow_me TINYINT UNSIGNED NOT NULL DEFAULT 1,
  beaten_on TINYINT UNSIGNED NOT NULL DEFAULT 1,
  rate_me TINYINT UNSIGNED NOT NULL DEFAULT 0,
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
  kind ENUM('map','run','list','player') NOT NULL,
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
  kind ENUM('rotation','coop','unrotate') NOT NULL,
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

-- 7.5.0: the parts of the public profiles a member hides from the others (pages/player.php; the keys of
-- lib/community.php PROFILE_PARTS, separated by commas). Without a row every part is shown.
CREATE TABLE IF NOT EXISTS zs_web_member_privacy (
  owner BINARY(32) NOT NULL PRIMARY KEY,
  hidden VARCHAR(255) NOT NULL DEFAULT '',
  updated INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 7.5.0: the packages of maps a signed-in member sent (lib/uploads.php): the package's number (its receipt), its
-- server and the member. Its maps and the moderators' choices stay in the package's review; told: the member heard
-- of the admin's decision (lib/uploads.php uploads_tell).
CREATE TABLE IF NOT EXISTS zs_web_uploads (
  id CHAR(32) NOT NULL PRIMARY KEY,
  server_id INT NOT NULL,
  owner BINARY(32) NOT NULL,
  created INT UNSIGNED NOT NULL,
  told TINYINT UNSIGNED NOT NULL DEFAULT 0,
  KEY by_owner (owner,created),
  KEY by_server (server_id,created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 7.5.0: the lists of maps of the members (lib/lists.php). A list belongs to one server; a public one is seen by
-- everybody, on the website and in the game (!lists, !list <id>), a private one only by its owner. A moderator
-- hides a public list (state 'hidden'). The counters are counted again with each change (pins without the
-- owner's own pin).
CREATE TABLE IF NOT EXISTS zs_web_lists (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  owner BINARY(32) NOT NULL,
  server_id INT NOT NULL,
  title VARCHAR(60) NOT NULL,
  note VARCHAR(300) NOT NULL DEFAULT '',
  visibility ENUM('private','public') NOT NULL DEFAULT 'private',
  state ENUM('ok','hidden') NOT NULL DEFAULT 'ok',
  hidden_by ENUM('mod','admin') NULL,
  hidden_reason VARCHAR(200) NOT NULL DEFAULT '',
  items SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  pins INT UNSIGNED NOT NULL DEFAULT 0,
  created INT UNSIGNED NOT NULL,
  updated INT UNSIGNED NOT NULL,
  score_sum INT UNSIGNED NOT NULL DEFAULT 0,
  score_n INT UNSIGNED NOT NULL DEFAULT 0,
  views INT UNSIGNED NOT NULL DEFAULT 0,
  downloads INT UNSIGNED NOT NULL DEFAULT 0,
  KEY by_owner (owner,server_id,updated),
  KEY by_server (server_id,visibility,state,updated)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- the maps of a list: the name in lower case (target, as in zs_web_favorites) and as the server has it
CREATE TABLE IF NOT EXISTS zs_web_list_items (
  list_id INT UNSIGNED NOT NULL,
  target VARBINARY(320) NOT NULL,
  name VARCHAR(120) NOT NULL,
  created INT UNSIGNED NOT NULL,
  PRIMARY KEY (list_id,target),
  KEY by_target (target),
  KEY by_time (list_id,created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- the lists a member pinned: the own ones come first in the dialog, the others' public ones on the account page
CREATE TABLE IF NOT EXISTS zs_web_list_pins (
  owner BINARY(32) NOT NULL,
  list_id INT UNSIGNED NOT NULL,
  created INT UNSIGNED NOT NULL,
  PRIMARY KEY (owner,list_id),
  KEY by_list (list_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------------------------------------------
-- 7.5.0, second part (lib/social.php, lib/follows.php, lib/tiers.php): following players, the ratings of lists
-- and players, the difficulty voted by the players, who added a map and the requests to take a map out of the
-- rotation. A database of an earlier version gets the new values and columns here: the values of an ENUM are only
-- appended (the stored ones keep their meaning), a column is added only when it is missing (information_schema,
-- for MariaDB and MySQL alike). Running this file again changes nothing.
ALTER TABLE zs_web_member_ratings MODIFY kind ENUM('map','run','list','player') NOT NULL;
ALTER TABLE zs_web_requests MODIFY kind ENUM('rotation','coop','unrotate') NOT NULL;
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_members' AND column_name='follow_checked'),
  'DO 0','ALTER TABLE zs_web_members ADD COLUMN follow_checked INT UNSIGNED NOT NULL DEFAULT 0');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_members' AND column_name='follow_me'),
  'DO 0','ALTER TABLE zs_web_members ADD COLUMN follow_me TINYINT UNSIGNED NOT NULL DEFAULT 1');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_members' AND column_name='beaten_on'),
  'DO 0','ALTER TABLE zs_web_members ADD COLUMN beaten_on TINYINT UNSIGNED NOT NULL DEFAULT 1');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_members' AND column_name='rate_me'),
  'DO 0','ALTER TABLE zs_web_members ADD COLUMN rate_me TINYINT UNSIGNED NOT NULL DEFAULT 0');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_lists' AND column_name='score_sum'),
  'DO 0','ALTER TABLE zs_web_lists ADD COLUMN score_sum INT UNSIGNED NOT NULL DEFAULT 0');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_lists' AND column_name='score_n'),
  'DO 0','ALTER TABLE zs_web_lists ADD COLUMN score_n INT UNSIGNED NOT NULL DEFAULT 0');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_lists' AND column_name='views'),
  'DO 0','ALTER TABLE zs_web_lists ADD COLUMN views INT UNSIGNED NOT NULL DEFAULT 0');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_lists' AND column_name='downloads'),
  'DO 0','ALTER TABLE zs_web_lists ADD COLUMN downloads INT UNSIGNED NOT NULL DEFAULT 0');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;

-- the players a member follows (one profile of one server each): what he wants to hear of them (what: the keys of
-- lib/follows.php FOLLOW_EVENTS, separated by commas) and what was seen of them already (state: JSON, the best
-- band of the ranking, the number of achievements, the runs that still wait for a decision)
CREATE TABLE IF NOT EXISTS zs_web_follows (
  owner BINARY(32) NOT NULL,
  server_id INT NOT NULL,
  profile_id INT NOT NULL,
  name VARCHAR(64) NOT NULL DEFAULT '',
  what VARCHAR(80) NOT NULL DEFAULT '',
  state VARCHAR(2000) NOT NULL DEFAULT '',
  created INT UNSIGNED NOT NULL,
  PRIMARY KEY (owner,server_id,profile_id),
  KEY by_profile (server_id,profile_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- how far the runs of a server were looked through for a member (the highest run_id seen), the highest run_id the
-- server had then (a lower one later means the runs were reset: the mark starts again) and the runs of other
-- players past the member's own times that still wait for a decision (run:profile:first seen, separated by commas)
CREATE TABLE IF NOT EXISTS zs_web_follow_marks (
  owner BINARY(32) NOT NULL,
  server_id INT NOT NULL,
  last_run INT UNSIGNED NOT NULL DEFAULT 0,
  max_seen INT UNSIGNED NOT NULL DEFAULT 0,
  waiting VARCHAR(1000) NOT NULL DEFAULT '',
  PRIMARY KEY (owner,server_id)
) ENGINE=InnoDB;
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_follow_marks' AND column_name='waiting'),
  'DO 0','ALTER TABLE zs_web_follow_marks ADD COLUMN waiting VARCHAR(1000) NOT NULL DEFAULT ''''');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
-- the packages sent before the column "told" count as told (no notice of an old decision), new ones start untold
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_uploads' AND column_name='told'),
  'DO 0','ALTER TABLE zs_web_uploads ADD COLUMN told TINYINT UNSIGNED NOT NULL DEFAULT 1');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
ALTER TABLE zs_web_uploads ALTER COLUMN told SET DEFAULT 0;

-- one visit of a list's page or one download of a list per visitor and day (who: a short keyed hash of the day,
-- the kind and the member or the network, not traceable to either); removed after two days
CREATE TABLE IF NOT EXISTS zs_web_list_hits (
  list_id INT UNSIGNED NOT NULL,
  kind ENUM('view','download') NOT NULL,
  day INT UNSIGNED NOT NULL,
  who BINARY(12) NOT NULL,
  PRIMARY KEY (list_id,kind,day,who),
  KEY by_day (day)
) ENGINE=InnoDB;

-- the difficulty a member who finished a climb map thinks it has (1 Easy .. 6 Godlike, lib/tiers.php)
CREATE TABLE IF NOT EXISTS zs_web_tier_votes (
  owner BINARY(32) NOT NULL,
  server_id INT NOT NULL,
  target VARBINARY(320) NOT NULL,
  name VARCHAR(120) NOT NULL,
  tier TINYINT UNSIGNED NOT NULL CHECK (tier BETWEEN 1 AND 6),
  created INT UNSIGNED NOT NULL,
  updated INT UNSIGNED NOT NULL,
  PRIMARY KEY (owner,server_id,target),
  KEY by_map (server_id,target)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- what the moderation did with the players' difficulty of a map: set it, or left it ('dismissed') at that
-- median and number of votes (the map comes back after more votes or another median)
CREATE TABLE IF NOT EXISTS zs_web_tier_reviews (
  server_id INT NOT NULL,
  target VARBINARY(320) NOT NULL,
  name VARCHAR(120) NOT NULL,
  median TINYINT UNSIGNED NOT NULL,
  votes INT UNSIGNED NOT NULL,
  state ENUM('dismissed','set') NOT NULL,
  decided_at INT UNSIGNED NOT NULL,
  decided_by VARCHAR(64) NOT NULL DEFAULT '',
  -- the decision of the game a 'set' sent (zs_climb_decisions.id): its voters are told once the game answered
  job BIGINT UNSIGNED NULL,
  PRIMARY KEY (server_id,target)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- who sent each map of the approved packages (lib/uploads.php), on every server a package went to: added, or
-- updated when it replaced an installed map. Rebuilt from the reviews of the rotation folders (community_gc).
CREATE TABLE IF NOT EXISTS zs_web_upload_maps (
  server_id INT NOT NULL,
  target VARBINARY(320) NOT NULL,
  name VARCHAR(120) NOT NULL,
  upload_id CHAR(32) NOT NULL,
  owner BINARY(32) NOT NULL,
  kind ENUM('added','updated') NOT NULL DEFAULT 'added',
  sha256 CHAR(64) NOT NULL DEFAULT '',
  approved INT UNSIGNED NOT NULL,
  PRIMARY KEY (server_id,target),
  KEY by_owner (owner,approved),
  KEY by_upload (upload_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 7.5.1: an account of the game its owner linked to an account of the website with a password from the game
-- (/register): the account shows its profiles as its own and the website counts them as the member's
-- (lib/profile_links.php). linked: the keyed hash of the identity of the account of the game (profile_identity);
-- owner: the keyed hash of the member (as in the other tables); server_id/profile_id: the profile whose password linked
-- it; account_id: its shared account (0: the profile alone, whose new registration ends the link).
CREATE TABLE IF NOT EXISTS zs_web_profile_links (
  linked BINARY(32) NOT NULL,
  owner BINARY(32) NOT NULL,
  server_id INT NOT NULL,
  profile_id INT NOT NULL,
  account_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  created INT UNSIGNED NOT NULL,
  PRIMARY KEY (linked),
  KEY by_owner (owner)
) ENGINE=InnoDB;

-- 7.5.3: the chat of the website. A member the moderation muted (or the flood guard, for a few minutes): chat_until as
-- the other blocks (4294967295 = until further notice), who set it and the reason the member sees. The lines written
-- of the last two weeks, for the moderation (lib/webchat.php); owner: the member's keyed hash as in the other tables.
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_members' AND column_name='chat_until'),
  'DO 0','ALTER TABLE zs_web_members ADD COLUMN chat_until INT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN chat_by ENUM(''system'',''mod'',''admin'') NULL, ADD COLUMN chat_reason VARCHAR(200) NOT NULL DEFAULT ''''');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
CREATE TABLE IF NOT EXISTS zs_web_chat_lines (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  server_id INT NOT NULL,
  owner BINARY(32) NOT NULL,
  name VARCHAR(64) NOT NULL DEFAULT '',
  text VARCHAR(255) NOT NULL DEFAULT '',
  at INT UNSIGNED NOT NULL,
  KEY by_server (server_id, at),
  KEY by_owner (owner, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
