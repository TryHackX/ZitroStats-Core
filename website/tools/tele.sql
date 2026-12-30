-- the teleports and launch pads of the climb maps.
-- The owner of the database runs this (install.py installs it); the website account gets per-table rights.
-- A set is one version of the objects of a map: a member's draft or proposal, the published version (never changed:
-- a change is a new row) and the ones before it. The game gets a published set as a row of zs_climb_decisions
-- (action tele_set, value = the id of the set, payload = its text for the game) and keeps it in its own file, so the
-- account of the game reads nothing of this table. Running this file again changes nothing.

CREATE TABLE IF NOT EXISTS zs_web_tele_sets (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  server_id INT NOT NULL,
  map_name VARCHAR(64) NOT NULL,
  -- the revision of the map it was drawn on (zs_climb_mapgeo.geo_hash, lower case)
  geo_hash VARCHAR(16) NOT NULL DEFAULT '',
  state ENUM('draft','proposed','published','superseded','rejected') NOT NULL DEFAULT 'draft',
  -- the version it corrects (0: none)
  based_on INT UNSIGNED NOT NULL DEFAULT 0,
  -- the editor's JSON, and the text for the game made from it (a published version only)
  data MEDIUMTEXT NOT NULL,
  game_text MEDIUMTEXT NOT NULL,
  tunnels TINYINT UNSIGNED NOT NULL DEFAULT 0,
  pads TINYINT UNSIGNED NOT NULL DEFAULT 0,
  -- the member who drew it (NULL: an admin)
  owner BINARY(32) NULL,
  admin VARCHAR(64) NOT NULL DEFAULT '',
  -- a proposal: its request of zs_web_requests (kind tele or telefix)
  request_id INT UNSIGNED NOT NULL DEFAULT 0,
  created INT UNSIGNED NOT NULL,
  published INT UNSIGNED NOT NULL DEFAULT 0,
  -- the member's words with a proposal (the reason of a rejection stands in zs_web_requests)
  note VARCHAR(500) NOT NULL DEFAULT '',
  KEY by_map (server_id, map_name, state, id),
  KEY by_owner (owner, state),
  KEY by_request (request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The text of a set in the decision for the game. The game adds the column itself when it starts; here for
-- a database where the game made the table before that. Nothing when the table is not there yet.
SET @zs_sql=IF(NOT EXISTS(SELECT 1 FROM information_schema.tables WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_climb_decisions')
  OR EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_climb_decisions' AND column_name='payload'),
  'DO 0','ALTER TABLE zs_climb_decisions ADD COLUMN payload MEDIUMTEXT NULL');
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;

-- The members' requests (tools/community.sql) get two kinds: "this map has teleports" (tele) and "fix the teleports"
-- (telefix). Nothing without the table, or when the kinds are there already.
SET @zs_sql=IF(NOT EXISTS(SELECT 1 FROM information_schema.tables WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_requests')
  OR EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_requests'
    AND column_name='kind' AND column_type LIKE '%''telefix''%'),
  'DO 0',"ALTER TABLE zs_web_requests MODIFY kind ENUM('rotation','coop','unrotate','tele','telefix') NOT NULL");
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;

-- And two about the kind of a map of Climb beside coop (7.29.0): nade and normal. Here, because the values are only appended.
SET @zs_sql=IF(NOT EXISTS(SELECT 1 FROM information_schema.tables WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_requests')
  OR EXISTS(SELECT 1 FROM information_schema.columns WHERE BINARY table_schema=BINARY DATABASE() AND table_name='zs_web_requests'
    AND column_name='kind' AND column_type LIKE '%''normal''%'),
  'DO 0',"ALTER TABLE zs_web_requests MODIFY kind ENUM('rotation','coop','unrotate','tele','telefix','nade','normal') NOT NULL");
PREPARE zs_stmt FROM @zs_sql; EXECUTE zs_stmt; DEALLOCATE PREPARE zs_stmt;
