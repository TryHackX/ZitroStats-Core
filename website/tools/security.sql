CREATE TABLE IF NOT EXISTS zs_web_login_limits (
  ip VARBINARY(16) NOT NULL PRIMARY KEY,
  failures INT UNSIGNED NOT NULL DEFAULT 0,
  window_start BIGINT UNSIGNED NOT NULL DEFAULT 0,
  strikes INT UNSIGNED NOT NULL DEFAULT 0,
  until_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
  permanent TINYINT NOT NULL DEFAULT 0,
  last_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
  blocked_log_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
  KEY expiry (permanent,last_at)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS zs_web_login_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  at_time BIGINT UNSIGNED NOT NULL,
  ip VARBINARY(16) NOT NULL,
  event VARCHAR(16) NOT NULL,
  actor VARCHAR(64) NOT NULL DEFAULT '',
  KEY event_time (at_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS zs_web_ratings (
  server_id INT NOT NULL,
  kind ENUM('map','run') NOT NULL,
  target VARBINARY(320) NOT NULL,
  voter BINARY(32) NOT NULL,
  score TINYINT UNSIGNED NOT NULL CHECK (score BETWEEN 1 AND 10),
  PRIMARY KEY (server_id,kind,target,voter)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS zs_web_run_plays (
  server_id INT NOT NULL, run_id INT NOT NULL, run_date DATETIME NOT NULL,
  visitor BINARY(32) NOT NULL, last_play DATETIME NOT NULL,
  PRIMARY KEY(server_id,run_id,run_date,visitor), KEY expiry(last_play)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS zs_web_run_totals (
  server_id INT NOT NULL, run_id INT NOT NULL, run_date DATETIME NOT NULL, plays BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY(server_id,run_id,run_date)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS zs_web_report_senders (
  sender BINARY(32) PRIMARY KEY, banned TINYINT NOT NULL DEFAULT 0
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS zs_web_run_reports (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, server_id INT NOT NULL, run_id INT NOT NULL,
  run_date DATETIME NOT NULL, actor BINARY(32) NOT NULL, network BINARY(32) NOT NULL,
  reason VARCHAR(800) NOT NULL, created DATETIME NOT NULL,
  status ENUM('open','resolved','dismissed') NOT NULL DEFAULT 'open',
  handled_by VARCHAR(100) NULL, handled_at DATETIME NULL,
  UNIQUE KEY subject(server_id,run_id,run_date,actor), KEY queue(server_id,status,id),
  KEY recent_actor(actor,created), KEY recent_network(network,created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS zs_web_map_reports (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, server_id INT NOT NULL, map_name VARCHAR(64) NOT NULL,
  kind VARCHAR(16) NOT NULL, actor BINARY(32) NOT NULL, network BINARY(32) NOT NULL,
  reason VARCHAR(800) NOT NULL, created DATETIME NOT NULL,
  status ENUM('open','resolved','dismissed') NOT NULL DEFAULT 'open',
  handled_by VARCHAR(100) NULL, handled_at DATETIME NULL,
  KEY subject(server_id,map_name,actor,status), KEY queue(server_id,status,id),
  KEY recent_actor(actor,created), KEY recent_network(network,created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
