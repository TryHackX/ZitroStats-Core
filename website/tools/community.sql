-- What the members of the website have and do there: favourites, ratings, lists, follows, requests, notifications, comments,
-- messages, reports, and the limits and marks of the moderation.
-- The owner of the database runs this (install.py does); the website's account gets its rights table by table. All times are
-- unix seconds. A map's target is its name in lower case; a run's is run_id@run_date, as in zs_web_ratings.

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
  af_week TINYINT UNSIGNED NOT NULL DEFAULT 1,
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

-- the players' requests (lib/requests.php): a map for the rotation of a server or out of it, the kind of a map of Climb
-- (coop, nade, normal), its teleports. One open request a map and kind (open_key = kind:target, NULL once decided); the players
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

-- the parts of the public profiles a member hides from the others (pages/player.php; the keys of
-- lib/community.php PROFILE_PARTS, separated by commas). Without a row every part is shown.
CREATE TABLE IF NOT EXISTS zs_web_member_privacy (
  owner BINARY(32) NOT NULL PRIMARY KEY,
  hidden VARCHAR(255) NOT NULL DEFAULT '',
  updated INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 7.32.0: the moderators and the admins by their SteamID (lib/staff.php). commands: every command of the admins their role has, of
-- ZitroStats and of AntiFake, written by the website; the game reads the table (source_dll/zs_engine_staff.inc)
CREATE TABLE IF NOT EXISTS zs_web_staff (
  steam_id64 BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  role ENUM('moderator','admin') NOT NULL DEFAULT 'moderator',
  commands TEXT NOT NULL,
  added_by VARCHAR(64) NOT NULL DEFAULT '',
  created INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- the packages of maps a signed-in member sent (lib/uploads.php): the package's number (its receipt), its
-- server and the member. Its maps and the moderators' choices stay in the package's review; told: the member heard
-- of the admin's decision (lib/uploads.php uploads_tell); hidden: what the member took off the own list, 1 the refused
-- package, 2 the refused maps of a package that got in partly.
CREATE TABLE IF NOT EXISTS zs_web_uploads (
  id CHAR(32) NOT NULL PRIMARY KEY,
  server_id INT NOT NULL,
  owner BINARY(32) NOT NULL,
  created INT UNSIGNED NOT NULL,
  told TINYINT UNSIGNED NOT NULL DEFAULT 0,
  hidden TINYINT UNSIGNED NOT NULL DEFAULT 0,
  KEY by_owner (owner,created),
  KEY by_server (server_id,created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- the lists of maps of the members (lib/lists.php). A list belongs to one server; a public one is seen by
-- everybody, on the website and in the game (!lists, !list <id>), a private one only by its owner. A moderator
-- hides a public list (state 'hidden'). The counters are counted again with each change (pins without the
-- owner's own pin). official: an admin made a public list one of the server's.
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
  official TINYINT UNSIGNED NOT NULL DEFAULT 0,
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
-- Following players, the ratings of lists and players, the difficulty voted by the players, who added a map and the
-- requests to take a map out of the rotation (lib/social.php, lib/tiers.php, lib/follows.php). A database of an earlier version gets
-- the new values and columns here: the values of an ENUM are only
-- appended (the stored ones keep their meaning), a column is added only when it is missing (information_schema,
-- for MariaDB and MySQL alike). Running this file again changes nothing. Every change of a list of values stands in a
-- condition on the last value it adds: a later file may have made the list longer still (tele.sql), and a plain MODIFY
-- would cut it back, which is an error as soon as a row has the newer value.
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_member_ratings' AND column_name='kind' AND column_type LIKE '%''player''%'),
  'DO 0','ALTER TABLE zs_web_member_ratings MODIFY kind ENUM(''map'',''run'',''list'',''player'') NOT NULL');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_requests' AND column_name='kind' AND column_type LIKE '%''unrotate''%'),
  'DO 0','ALTER TABLE zs_web_requests MODIFY kind ENUM(''rotation'',''coop'',''unrotate'') NOT NULL');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_members' AND column_name='follow_checked'),
  'DO 0','ALTER TABLE zs_web_members ADD COLUMN follow_checked INT UNSIGNED NOT NULL DEFAULT 0');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_members' AND column_name='follow_me'),
  'DO 0','ALTER TABLE zs_web_members ADD COLUMN follow_me TINYINT UNSIGNED NOT NULL DEFAULT 1');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
-- "My week" in the own AntiFake data: 0 off, 1 the last 7 days, 2 this week
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_members' AND column_name='af_week'),
  'DO 0','ALTER TABLE zs_web_members ADD COLUMN af_week TINYINT UNSIGNED NOT NULL DEFAULT 1');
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
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_lists' AND column_name='official'),
  'DO 0','ALTER TABLE zs_web_lists ADD COLUMN official TINYINT UNSIGNED NOT NULL DEFAULT 0');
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
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_uploads' AND column_name='hidden'),
  'DO 0','ALTER TABLE zs_web_uploads ADD COLUMN hidden TINYINT UNSIGNED NOT NULL DEFAULT 0');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;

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

-- the same counters of the automatic lists, the rotation of each server (lib/lists.php rotation_hit); who saw one today stands
-- in zs_web_list_hits under a number no list gets
CREATE TABLE IF NOT EXISTS zs_web_rotation_stats (
  server_id INT NOT NULL,
  views INT UNSIGNED NOT NULL DEFAULT 0,
  downloads INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (server_id)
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

-- an account of the game its owner linked to an account of the website with a password from the game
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

-- the chat of the website. A member the moderation muted (or the flood guard, for a few minutes): chat_until as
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
  text VARCHAR(500) NOT NULL DEFAULT '',
  at INT UNSIGNED NOT NULL,
  game TINYINT UNSIGNED NOT NULL DEFAULT 1,
  KEY by_server (server_id, at),
  KEY by_owner (owner, at),
  KEY by_web (server_id, game, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- a message only for the website (game 0; 1: it went to the game too), which the live chat shows from here; a
-- message of up to three lines of the game (lib/webchat.php WEBCHAT_MAX: 500 letters); by_web: the newest of a server
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_chat_lines' AND column_name='game'),
  'DO 0','ALTER TABLE zs_web_chat_lines ADD COLUMN game TINYINT UNSIGNED NOT NULL DEFAULT 1, MODIFY text VARCHAR(500) NOT NULL DEFAULT '''', ADD KEY by_web (server_id, game, id)');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
-- a command of the game typed in the chat for everybody (!top; lib/webcmd.php): its answer as JSON, open for an hour
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_chat_lines' AND column_name='answer'),
  'DO 0','ALTER TABLE zs_web_chat_lines ADD COLUMN answer MEDIUMTEXT NULL');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;

-- ---------------------------------------------------------------------------------------------------------------
-- comments under runs and maps, private messages, friends, blocks and reports of comments and messages
-- (lib/comments.php, lib/messages.php, lib/people.php, lib/content_reports.php). A member is zs_web_members.id; a map's
-- target is its name in lower case, a run's run_id@run_date (as in zs_web_ratings). Texts are kept as written (BBCode or
-- Markdown) and drawn when read (lib/richtext.php).

-- A comment: a root (parent_id and root_id NULL) or a reply (root_id: the root of its thread, depth: 1 under a root).
-- state: visible, pending (waiting for the moderation) or deleted (a tombstone while a reply under it is visible; the
-- words of one its author deleted are wiped, one the moderation removed keeps them for a restore). plain_links: its
-- author's account was new when it was written, its links are drawn as text. score = ups - downs. link_check:
-- 0 no link to another site, 1 such a link waits for a look of the moderation, 2 the moderation saw it.
CREATE TABLE IF NOT EXISTS zs_web_comments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  server_id INT NOT NULL,
  kind ENUM('map','run') NOT NULL,
  target VARBINARY(320) NOT NULL,
  parent_id BIGINT UNSIGNED NULL,
  root_id BIGINT UNSIGNED NULL,
  depth TINYINT UNSIGNED NOT NULL DEFAULT 0,
  author_id INT UNSIGNED NOT NULL,
  body TEXT NOT NULL,
  format ENUM('bbcode','markdown') NOT NULL DEFAULT 'bbcode',
  plain_links TINYINT UNSIGNED NOT NULL DEFAULT 0,
  link_check TINYINT UNSIGNED NOT NULL DEFAULT 0,
  state ENUM('visible','pending','deleted') NOT NULL DEFAULT 'visible',
  created INT UNSIGNED NOT NULL,
  edited INT UNSIGNED NOT NULL DEFAULT 0,
  edited_by ENUM('author','mod','admin') NULL,
  deleted INT UNSIGNED NOT NULL DEFAULT 0,
  deleted_by ENUM('author','mod','admin') NULL,
  delete_reason VARCHAR(255) NOT NULL DEFAULT '',
  score INT NOT NULL DEFAULT 0,
  ups INT UNSIGNED NOT NULL DEFAULT 0,
  downs INT UNSIGNED NOT NULL DEFAULT 0,
  KEY by_target (server_id, kind, target, root_id, id),
  KEY by_root (root_id, id, parent_id, state, author_id),
  KEY by_author (author_id, created),
  KEY by_state (server_id, state, created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- the comments with links to other sites wait for a look of the moderation (a table of 7.6.0 to 7.15.0 lacks it)
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_comments' AND column_name='link_check'),
  'DO 0','ALTER TABLE zs_web_comments ADD COLUMN link_check TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER plain_links');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;

CREATE TABLE IF NOT EXISTS zs_web_comment_votes (
  comment_id BIGINT UNSIGNED NOT NULL,
  member_id INT UNSIGNED NOT NULL,
  vote TINYINT NOT NULL,
  created INT UNSIGNED NOT NULL,
  PRIMARY KEY (comment_id, member_id),
  KEY by_member (member_id, created)
) ENGINE=InnoDB;

-- One conversation per pair of members (u_low < u_high). Each side has its own place: archived, the id up to which it
-- deleted for good (cleared) and the id up to which its messages are in its Trash (trash, since trashed). A side sees
-- the messages above GREATEST(cleared, trash); its Trash holds (cleared, trash].
CREATE TABLE IF NOT EXISTS zs_web_pm_threads (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  u_low INT UNSIGNED NOT NULL,
  u_high INT UNSIGNED NOT NULL,
  starter_id INT UNSIGNED NOT NULL,
  created INT UNSIGNED NOT NULL,
  last_at INT UNSIGNED NOT NULL DEFAULT 0,
  last_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
  low_archived TINYINT UNSIGNED NOT NULL DEFAULT 0,
  low_cleared BIGINT UNSIGNED NOT NULL DEFAULT 0,
  low_trash BIGINT UNSIGNED NOT NULL DEFAULT 0,
  low_trashed INT UNSIGNED NOT NULL DEFAULT 0,
  high_archived TINYINT UNSIGNED NOT NULL DEFAULT 0,
  high_cleared BIGINT UNSIGNED NOT NULL DEFAULT 0,
  high_trash BIGINT UNSIGNED NOT NULL DEFAULT 0,
  high_trashed INT UNSIGNED NOT NULL DEFAULT 0,
  UNIQUE KEY by_pair (u_low, u_high),
  KEY by_low (u_low, last_at),
  KEY by_high (u_high, last_at),
  KEY by_starter (starter_id, created),
  KEY by_low_trash (low_trashed),
  KEY by_high_trash (high_trashed)
) ENGINE=InnoDB;

-- removed: the moderation took the words out for both (after a report; the report keeps them).
CREATE TABLE IF NOT EXISTS zs_web_pm_messages (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  thread_id INT UNSIGNED NOT NULL,
  sender_id INT UNSIGNED NOT NULL,
  body MEDIUMTEXT NOT NULL,
  format ENUM('bbcode','markdown') NOT NULL DEFAULT 'bbcode',
  created INT UNSIGNED NOT NULL,
  read_at INT UNSIGNED NOT NULL DEFAULT 0,
  reported TINYINT UNSIGNED NOT NULL DEFAULT 0,
  removed ENUM('','mod','admin') NOT NULL DEFAULT '',
  KEY by_thread (thread_id, id),
  KEY by_unread (thread_id, read_at, sender_id),
  KEY by_sender (sender_id, created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- "is writing": a row lives a few seconds (until), the clean-up removes the old ones
CREATE TABLE IF NOT EXISTS zs_web_pm_typing (
  thread_id INT UNSIGNED NOT NULL,
  member_id INT UNSIGNED NOT NULL,
  until INT UNSIGNED NOT NULL,
  PRIMARY KEY (thread_id, member_id),
  KEY by_until (until)
) ENGINE=InnoDB;

-- One row per pair (u_low < u_high): a request of requester_id (pending) or a friendship (accepted).
CREATE TABLE IF NOT EXISTS zs_web_friends (
  u_low INT UNSIGNED NOT NULL,
  u_high INT UNSIGNED NOT NULL,
  requester_id INT UNSIGNED NOT NULL,
  status ENUM('pending','accepted') NOT NULL DEFAULT 'pending',
  created INT UNSIGNED NOT NULL,
  accepted INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (u_low, u_high),
  KEY by_high (u_high, status),
  KEY by_requester (requester_id, created)
) ENGINE=InnoDB;

-- member_id blocks blocked_id (one way)
CREATE TABLE IF NOT EXISTS zs_web_blocks (
  member_id INT UNSIGNED NOT NULL,
  blocked_id INT UNSIGNED NOT NULL,
  created INT UNSIGNED NOT NULL,
  PRIMARY KEY (member_id, blocked_id),
  KEY by_blocked (blocked_id)
) ENGINE=InnoDB;

-- A report of a comment or a private message by one member. open_slot is 1 while the report is open and NULL after,
-- so one member has at most one open report of one thing and may report it again once it was closed. snapshot: the
-- words when it was reported; context (messages): the message before it in the conversation.
CREATE TABLE IF NOT EXISTS zs_web_content_reports (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  kind ENUM('comment','message') NOT NULL,
  target_id BIGINT UNSIGNED NOT NULL,
  server_id INT NOT NULL DEFAULT 0,
  author_id INT UNSIGNED NOT NULL,
  reporter_id INT UNSIGNED NOT NULL,
  category ENUM('spam','abuse','offensive','other') NOT NULL,
  text VARCHAR(300) NOT NULL DEFAULT '',
  snapshot MEDIUMTEXT NOT NULL,
  snapshot_format ENUM('bbcode','markdown') NOT NULL DEFAULT 'bbcode',
  snapshot_at INT UNSIGNED NOT NULL DEFAULT 0,
  context MEDIUMTEXT NULL,
  context_format ENUM('bbcode','markdown') NULL,
  context_sender INT UNSIGNED NULL,
  context_at INT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('open','closed') NOT NULL DEFAULT 'open',
  open_slot TINYINT UNSIGNED NULL DEFAULT 1,
  outcome VARCHAR(16) NOT NULL DEFAULT '',
  handled_type ENUM('mod','admin') NULL,
  handled_name VARCHAR(64) NOT NULL DEFAULT '',
  handled_at INT UNSIGNED NOT NULL DEFAULT 0,
  note VARCHAR(500) NOT NULL DEFAULT '',
  reply VARCHAR(1000) NOT NULL DEFAULT '',
  created INT UNSIGNED NOT NULL,
  UNIQUE KEY by_open (kind, target_id, reporter_id, open_slot),
  KEY by_queue (kind, status, created),
  KEY by_server (server_id, kind, status),
  KEY by_author (author_id, created),
  KEY by_reporter (reporter_id, created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The member: the mutes of comments and of messages (as rate_*), who may write to it and invite it (NULL: the site's
-- default), which comment notifications it wants (bits; NULL: all), the profile it shows in comments, messages and
-- among friends (social_sid/social_pid; 0: not chosen yet) and the time of its own first action (joined: the age of an
-- account counts from it, not from a row made when someone wrote to it; the rows of before 7.6.0 take created).
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_members' AND column_name='comment_until'),
  'DO 0','ALTER TABLE zs_web_members ADD COLUMN comment_until INT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN comment_by ENUM(''system'',''mod'',''admin'') NULL, ADD COLUMN comment_reason VARCHAR(200) NOT NULL DEFAULT '''', ADD COLUMN pm_until INT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN pm_by ENUM(''system'',''mod'',''admin'') NULL, ADD COLUMN pm_reason VARCHAR(200) NOT NULL DEFAULT ''''');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_members' AND column_name='pm_who'),
  'DO 0','ALTER TABLE zs_web_members ADD COLUMN pm_who ENUM(''all'',''friends'',''nobody'') NULL, ADD COLUMN fr_who ENUM(''all'',''nobody'') NULL, ADD COLUMN cmt_notify TINYINT UNSIGNED NULL, ADD COLUMN social_sid INT NOT NULL DEFAULT 0, ADD COLUMN social_pid INT NOT NULL DEFAULT 0');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
-- the column comes with a mark in its comment, made in the same statement: 'zs:fill:<time>'. The
-- rows made before that time take created while the mark is there, and the mark goes after them, so an install stopped
-- between the two copies them at its next run (also over a first action the website wrote meanwhile; the rows made
-- after the column keep theirs). A column of 7.6.0 has no mark: nothing to copy.
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_members' AND column_name='joined'),
  'DO 0',CONCAT('ALTER TABLE zs_web_members ADD COLUMN joined INT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''zs:fill:',UNIX_TIMESTAMP(),''''));
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
SET @zs_fill=(SELECT column_comment FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_members' AND column_name='joined');
SET @zs_sql=IF(@zs_fill LIKE 'zs:fill:%',CONCAT('UPDATE zs_web_members SET joined=created WHERE created<=',CAST(SUBSTRING(@zs_fill,9) AS UNSIGNED)),'DO 0');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
SET @zs_sql=IF(@zs_fill LIKE 'zs:fill:%','ALTER TABLE zs_web_members MODIFY joined INT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''''','DO 0');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
-- the counters of the new limits (the values of an ENUM are only appended)
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_member_events' AND column_name='action' AND column_type LIKE '%''report''%'),
  'DO 0','ALTER TABLE zs_web_member_events MODIFY action ENUM(''rate'',''fav'',''comment'',''cedit'',''vote'',''pm'',''pmnew'',''friend'',''people'',''report'') NOT NULL');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;

-- The member a profile of the game belongs to, as the website knows it. The game reads
-- it to tell a player of new messages: the owner of a profile is a keyed hash the game cannot make. Written while a
-- signed-in member uses the website and when somebody writes to a player who has not come yet (lib/member_profiles.php),
-- moved with merges; when the table is made, the home and the social profile of every member (a profile two members
-- name - the row a merge left behind and the member it joined - goes to the one seen last). A new
-- table comes with the mark 'zs:fill' as its comment, which goes after the rows are in: an install stopped between the
-- two fills it at its next run (INSERT IGNORE keeps what the website wrote meanwhile). A table of 7.6.0 has no mark.
CREATE TABLE IF NOT EXISTS zs_web_member_profiles (
  server_id INT NOT NULL,
  profile_id INT NOT NULL,
  member_id INT UNSIGNED NOT NULL,
  seen INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (server_id, profile_id),
  KEY by_member (member_id, seen)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='zs:fill';
SET @zs_fill=EXISTS(SELECT 1 FROM information_schema.tables WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_member_profiles' AND table_comment='zs:fill');
SET @zs_sql=IF(@zs_fill,'INSERT IGNORE INTO zs_web_member_profiles (server_id, profile_id, member_id, seen) SELECT sid, pid, id, 0 FROM (SELECT home_sid AS sid, home_pid AS pid, id, last_seen FROM zs_web_members WHERE home_sid>0 AND home_pid>0 UNION ALL SELECT social_sid, social_pid, id, last_seen FROM zs_web_members WHERE social_sid>0 AND social_pid>0) x ORDER BY last_seen DESC, id DESC','DO 0');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
SET @zs_sql=IF(@zs_fill,'ALTER TABLE zs_web_member_profiles COMMENT=''''','DO 0');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
-- The reports of lost accounts (/stolen in the game, ?p=stolen, Admin -> Lost accounts) and the networks an account without
-- Steam is played from. The game writes both and makes them itself when they are missing (REPORTS_TABLE and PLACES_TABLE of
-- source_dll/zs_identity.pas: the same columns).
CREATE TABLE IF NOT EXISTS zs_web_account_reports (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  server_id INT UNSIGNED NOT NULL,
  profile_id INT NOT NULL,
  claim CHAR(16) CHARACTER SET ascii NOT NULL,
  code_hash BINARY(32) NOT NULL,
  created INT UNSIGNED NOT NULL,
  account_name VARCHAR(64) NOT NULL,
  nick VARCHAR(64) NOT NULL,
  net VARCHAR(48) CHARACTER SET ascii NOT NULL,
  computer BINARY(8) NOT NULL,
  known TINYINT UNSIGNED NOT NULL DEFAULT 0,
  pass_set INT UNSIGNED NOT NULL DEFAULT 0,
  registered INT UNSIGNED NOT NULL DEFAULT 0,
  last_played INT UNSIGNED NOT NULL DEFAULT 0,
  played INT UNSIGNED NOT NULL DEFAULT 0,
  email TINYINT UNSIGNED NOT NULL DEFAULT 0,
  details TEXT NULL,
  details_at INT UNSIGNED NOT NULL DEFAULT 0,
  web_net VARCHAR(48) CHARACTER SET ascii NOT NULL DEFAULT '',
  state ENUM('open','giving','returned','rejected','closed') NOT NULL DEFAULT 'open',
  decided INT UNSIGNED NOT NULL DEFAULT 0,
  decided_by VARCHAR(64) NOT NULL DEFAULT '',
  answer VARCHAR(500) NOT NULL DEFAULT '',
  UNIQUE KEY by_code (code_hash),
  KEY by_state (state, created),
  KEY by_account (server_id, profile_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS zs_account_places (
  server_id INT UNSIGNED NOT NULL,
  profile_id INT NOT NULL,
  net VARCHAR(48) CHARACTER SET ascii NOT NULL,
  computer BINARY(8) NOT NULL,
  first_seen INT UNSIGNED NOT NULL,
  last_seen INT UNSIGNED NOT NULL,
  visits INT UNSIGNED NOT NULL DEFAULT 0,
  refused INT UNSIGNED NOT NULL DEFAULT 0,
  last_refused INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (server_id, profile_id, net, computer),
  KEY by_time (last_seen)
) ENGINE=InnoDB;
-- The member: new messages told in the game (pm_game, 1 = yes) and its sounds (sound_prefs, JSON; NULL = off)
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_members' AND column_name='pm_game'),
  'DO 0','ALTER TABLE zs_web_members ADD COLUMN pm_game TINYINT UNSIGNED NOT NULL DEFAULT 1, ADD COLUMN sound_prefs VARCHAR(600) NULL');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;

-- The notifications by type (lib/notify_prefs.php): the member's choice of the notifications it receives
-- (notify_prefs, JSON of the types it changed; NULL = the defaults) and room in sound_prefs for a sound of every type
SET @zs_sql=IF(EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_members' AND column_name='notify_prefs'),
  'DO 0','ALTER TABLE zs_web_members ADD COLUMN notify_prefs VARCHAR(2000) NULL, MODIFY sound_prefs TEXT NULL');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
