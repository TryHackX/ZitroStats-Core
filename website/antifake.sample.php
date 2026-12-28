<?php
// ZitroStats website, AntiFake Extended in the admin panel (7.10.0): copy this file outside the web root, fill it in
// and point config.php at it ('antifake_file' => '/etc/zitrostats/antifake.php'). install.py web --antifake-file and, for a
// website that runs already, install.py antifake --antifake-file write it for you, as JSON of the same build. Only the
// panel's code reads it (lib/antifake.php af_cfg()). Keep it readable by the web server's user only (0640, group of the PHP pool).
return [
    // the shared database of AntiFake (its [MySQL] Engine = mysql) and the panel's own account in it: it reads the
    // index and the archive the background worker keeps (afx_*, afa_*), adds requests, journal entries and jobs, and
    // has no right on the tables of the game servers (af_db_*) - install.py antifake-grants prints its grants
    'db' => ['host' => '127.0.0.1', 'port' => 3306, 'name' => 'soldat_antifake', 'user' => 'zs_www_af', 'pass' => ''],
    // ServerID of ZitroStats => MysqlServerId of AntiFake; a server left out has the same number on both sides
    'servers' => [1 => 1, 2 => 2],
    // the code page of the names a game server older than AntiFake 2.2.0 writes (newer ones say their own)
    'codepage' => 1250,
    // the key of the hashes in the journal of looks into the data: long and random (install.py makes one)
    'audit_key' => '',
];
