-- 7.7.0: the e-mails of the website and of the game ([Mail] Method = website). Apply as the owner of the database
-- (install.py web does it with the other files of tools/); the grants of the website's user follow (install.py grants).
--
-- The outbox: the game servers (source 'game': codes, notices about a changed password or address) and the website
-- (source 'web': the notifications its members chose, test e-mails) put their e-mails here; the mail worker
-- (tools/mail-worker.php) sends them. state: 0 waits, 1 is being sent, 2 sent, 3 failed, 4 not sent (a code that expired,
-- a member who switched the kind off). A sent row keeps no code (data '') and a hidden address. The game makes the
-- same table when it is not there (source_dll/zs_service.pas, OUTBOX_TABLE): keep both alike.
CREATE TABLE IF NOT EXISTS zs_web_mail (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  created INT UNSIGNED NOT NULL,
  server_id INT NOT NULL DEFAULT 0,
  source ENUM('game','web') NOT NULL DEFAULT 'web',
  kind VARCHAR(24) NOT NULL,
  owner BINARY(32) NULL,
  recipient VARCHAR(255) NOT NULL,
  lang VARCHAR(5) NOT NULL DEFAULT '',
  data TEXT NOT NULL,
  state TINYINT UNSIGNED NOT NULL DEFAULT 0,
  tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_try INT UNSIGNED NOT NULL DEFAULT 0,
  sent INT UNSIGNED NOT NULL DEFAULT 0,
  error VARCHAR(255) NOT NULL DEFAULT '',
  KEY by_state (state,next_try),
  KEY by_owner (owner,kind,created),
  KEY by_time (created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A member's choice of the notifications it gets by e-mail (Account -> Notifications and e-mail): the kinds (lib/mail.php
-- MAIL_CATEGORIES, separated by commas), the game account whose verified address they go to, a pause of all, the
-- language of the member when it saved. Without a row nothing is sent.
CREATE TABLE IF NOT EXISTS zs_web_mail_prefs (
  owner BINARY(32) NOT NULL PRIMARY KEY,
  cats VARCHAR(200) NOT NULL DEFAULT '',
  server_id INT NOT NULL DEFAULT 0,
  profile_id INT NOT NULL DEFAULT 0,
  paused TINYINT UNSIGNED NOT NULL DEFAULT 0,
  lang VARCHAR(5) NOT NULL DEFAULT '',
  updated INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The verified recovery addresses of the game accounts. The game writes them with the accounts (source_dll/zs_mysql.pas,
-- the copy for the website); made here too, so that the grant of the website finds the table before the first copy.
CREATE TABLE IF NOT EXISTS zs_mail_contacts (
  server_id INT NOT NULL,
  profile_id INT NOT NULL,
  email VARCHAR(255) NOT NULL,
  updated DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (server_id, profile_id),
  KEY by_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
