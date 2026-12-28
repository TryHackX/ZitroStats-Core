<?php
// ZitroStats website: copy this file to config.php and fill it in.
// The library writes the statistics ([MySQL] Engine = mirror, or mysql / mysql-primary with WebsiteTables = 1, the
// default; for Climb also [Climb] MySQLTables = 1); the website reads them, keeps
// tables of its own (zs_web_*) and writes there what its admins and players ask the game for (see README.md).
return [
    // the name in the title bar and the header
    'title' => 'ZitroStats',

    // the database the game writes into, and in it a user of the website's own: install.py database --role web gives it
    // its rights, install.py grants prints them
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'soldat_stats',
        'user' => 'zitroweb',
        'pass' => '',
    ],

    // the servers writing into this database: [MySQL] ServerID => the name shown on the page
    // the kind of each server: climb, mixed (climb and fights), dm, pm, tm, ctf, rm, inf, htf, tw, ttw or rscs
    'server_modes' => [1 => 'climb'],
    // Optional private writable path for the admin panel's registry. Default: data_dir/servers.json.
    // 'server_registry_file' => '/var/lib/zitrostats/servers.json',
    'servers' => [
        1 => 'Climb server',
    ],

    // Public HTTPS directory, e.g. https://example.com/stats. Steam sends players back here after login.
    'public_base_url' => '',

    // Require a run linked to a server demo before listing a Climb map.
    'climb_maps_require_demo' => true,

    // the admins of the panel: name => password hash. Simplest: run
    //   php tools/set-admin.php
    // which keeps them in admins.php next to this file; or paste a hash of tools/hash-password.php
    // here. Nobody can log in while there is no admin.
    'admins' => [
    ],

    // en or pl: the language of the page for a visitor whose browser names none (robots, previews of links) and of the
    // e-mails; the others get Polish or English as their browser asks and can switch it at the bottom of the page
    'language' => 'en',

    // the time zone the dates are shown in (the server writes its own local time)
    'timezone' => 'Europe/Warsaw',

    // where the server's demos can be downloaded, the file name is added at the end
    // (e.g. 'https://example.com/demos/'); '' = no demo links
    'demo_url' => '',

    // the folders the replay viewer draws the maps and the soldier from: the server's folder (maps/) and
    // the game's folder (textures/, gostek-gfx/, anims/); the first that has a file wins. Empty: the viewer
    // draws the walls the server sent to the database, without textures.
    'asset_dirs' => [
        // 'C:/soldatserver',
        // 'C:/Program Files (x86)/Steam/steamapps/common/Soldat',
    ],
    // Optional local roots for the maps and recordings of each additional game server.
    'server_asset_dirs' => [
        // 2 => ['/srv/soldat/rscs'],
    ],

    // rows on one page of a list
    'per_page' => 30,

    // Private exchange directories, one per game server running tools/map_rotation.py.
    // Example: [1 => '/var/lib/soldat-rotations/1', 2 => '/var/lib/soldat-rotations/2']
    'rotation_dirs' => [],
    // the code page of the players' names in the demos (the game servers' Windows ANSI code page):
    // 1250 Central Europe, 1252 Western Europe, 1251 Cyrillic, 65001 UTF-8
    'demo_codepage' => 1250,
    // the ZIP archives of the page Map archive and of the rotations (gigabytes) sent by tools/pack_server.py instead of PHP: its address, e.g.
    // 'http://127.0.0.1:8093' (the site's .htaccess forwards /transfer/pack there; INSTALL.md shows its service).
    // '' = PHP sends the archives itself and holds a worker for each download
    'pack_server' => '',
    // E-mails (tools/mail-worker.php sends them: the codes and notices of the game servers with
    // [Mail] Method = website, and the notifications the members choose). Admin -> Mail sets everything below
    // but the password and keeps it in the data folder; these are only the starting values. The password of
    // an SMTP server is read from here only, never shown or saved by the panel.
    'mail' => [
        // 'enabled' => true,
        // 'from_address' => 'noreply@example.com',    // an address of your domain (SPF, DKIM, DMARC)
        // 'from_name' => 'ZitroStats',
        // 'transport' => 'mail',                       // 'mail' = PHP mail() (a local mail server), 'smtp'
        // 'smtp_host' => 'smtp.example.com',
        // 'smtp_port' => 587,
        // 'smtp_secure' => 'tls',                      // 'tls' = STARTTLS, 'ssl' = TLS from the start, 'none'
        // 'smtp_user' => 'noreply@example.com',
        // 'smtp_pass' => '',
    ],
    // a private writable folder for the server registry, the settings of the admin panel, the thumbnails
    // and the music tracks; '' = the folder data next to index.php, closed only by .htaccess: better a
    // folder outside the web root, e.g. '/var/lib/zitrostats' (writable by the web server's user)
    'data_dir' => '',
    // AntiFake Extended in the admin panel (7.10.0): the file with the panel's own connection to the shared database of
    // AntiFake, outside the web root (antifake.sample.php shows it; install.py antifake --antifake-file writes it). Only the
    // panel's code reads it; without it the panel says AntiFake is not connected.
    // 'antifake_file' => '/etc/zitrostats/antifake.php',
    // The page Privacy policy tells of AntiFake (names, IP addresses, computers) when antifake_file is set or the panel holds its
    // data. true: also for game servers that have AntiFake without the panel; false: never.
    // 'privacy_antifake' => true,
];
