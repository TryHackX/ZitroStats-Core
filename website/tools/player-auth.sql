-- Run as the schema owner. The game mirror writes this table. The website may
-- select the lookup columns, never verifier, and execute the procedure.
CREATE TABLE IF NOT EXISTS zs_player_credentials (
    server_id INT NOT NULL,
    profile_id INT NOT NULL,
    account_stamp CHAR(64) NOT NULL,
    salt CHAR(32) NOT NULL,
    iterations INT NOT NULL,
    verifier CHAR(64) NOT NULL,
    codepage INT NOT NULL,
    seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (server_id, profile_id)
) ENGINE=InnoDB;

DROP PROCEDURE IF EXISTS zs_web_check_player;
CREATE PROCEDURE zs_web_check_player(IN sid INT, IN pid INT, IN stamp CHAR(64), IN proof CHAR(64))
    READS SQL DATA SQL SECURITY DEFINER
    SELECT EXISTS (
        SELECT 1 FROM zs_player_credentials
        WHERE server_id = sid AND profile_id = pid AND BINARY account_stamp = BINARY stamp
          AND BINARY verifier = BINARY SHA2(proof,256)
    ) AS valid;
