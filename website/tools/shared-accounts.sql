-- Apply as database owner. The website can read the lookup view and call the verifier.
CREATE TABLE IF NOT EXISTS zs_accounts (
    id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT, revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
    hash_value CHAR(64) BINARY NOT NULL, salt CHAR(32) BINARY NOT NULL, iterations INT NOT NULL,
    email VARBINARY(256) NOT NULL, codepage INT NOT NULL,
    vote_key VARCHAR(110) CHARACTER SET ascii NOT NULL DEFAULT ''
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS zs_account_members (
    server_id INT UNSIGNED NOT NULL, profile_id INT NOT NULL, born CHAR(16) BINARY NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY(server_id,profile_id,born), KEY by_account(account_id,server_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS zs_account_imports (
    server_id INT UNSIGNED NOT NULL,epoch CHAR(32) BINARY NOT NULL,PRIMARY KEY(server_id,epoch)
) ENGINE=InnoDB;

CREATE OR REPLACE SQL SECURITY DEFINER VIEW zs_web_login_directory AS
    SELECT c.server_id,c.profile_id,c.account_stamp,a.salt,a.iterations,a.codepage,a.id account_id,a.vote_key
    FROM zs_player_credentials c
    JOIN zs_account_members m ON m.server_id=c.server_id AND m.profile_id=c.profile_id
        AND (BINARY c.account_stamp=BINARY SHA2(m.born,256) OR (BINARY m.born=BINARY '0000000000000000' AND BINARY c.account_stamp=BINARY SHA2(c.salt,256)))
    JOIN zs_accounts a ON a.id=m.account_id AND a.hash_value<>''
    UNION ALL
    SELECT c.server_id,c.profile_id,c.account_stamp,c.salt,c.iterations,c.codepage,0,''
    FROM zs_player_credentials c WHERE NOT EXISTS(SELECT 1 FROM zs_account_imports i WHERE i.server_id=c.server_id);

DROP PROCEDURE IF EXISTS zs_web_check_player;
CREATE PROCEDURE zs_web_check_player(IN sid INT, IN pid INT, IN stamp CHAR(64), IN proof CHAR(64))
    READS SQL DATA SQL SECURITY DEFINER
    SELECT EXISTS (
      SELECT 1 FROM zs_web_login_directory d LEFT JOIN zs_accounts a ON a.id=d.account_id
      JOIN zs_player_credentials c ON c.server_id=d.server_id AND c.profile_id=d.profile_id
      WHERE d.server_id=sid AND d.profile_id=pid AND BINARY d.account_stamp=BINARY stamp
        AND ((d.account_id>0 AND BINARY a.hash_value=BINARY proof)
          OR (d.account_id=0 AND BINARY c.verifier=BINARY SHA2(proof,256)))
    ) AS valid;
