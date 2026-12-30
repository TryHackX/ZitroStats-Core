<?php
// php tests/website/merge_tables.php: every table of the website (website/tools/*.sql) is either moved when an account
// goes into another one (lib/profile_links.php member_rekey, lib/social_merge.php) or stands below with the reason why
// it stays. A new table fails here until somebody decides which of the two it is.
declare(strict_types=1);

const STAYS = [
    'zs_web_account_reports' => 'about the account of the game as it was; the game forgets the reports of an account that is gone',
    'zs_web_list_hits' => 'downloads of a list, counted by a hash of the visitor',
    'zs_web_list_items' => 'belongs to the list, which moves',
    'zs_web_login_events' => 'the sign-ins of the old account, kept as they happened',
    'zs_web_login_limits' => 'wrong passwords by network, for a few minutes',
    'zs_web_map_reports' => 'the sender is a hash that nothing else uses',
    'zs_web_member_events' => 'the history of the old account, kept as it happened',
    'zs_web_report_senders' => 'bans of senders by hash and network',
    'zs_web_requests' => 'names the account of the game, which follows the merge of the game',
    'zs_web_rotation_stats' => 'views and downloads of the rotation of a server',
    'zs_web_run_plays' => 'views of a run, counted by a hash of the visitor',
    'zs_web_run_reports' => 'the sender is a hash that nothing else uses',
    'zs_web_run_totals' => 'numbers of a run',
    'zs_web_staff' => 'the rights belong to a SteamID, whatever account it opens',
    'zs_web_tier_reviews' => 'what an admin decided about the difficulty of a map',
];

$site = __DIR__ . '/../../website';
$tables = [];
foreach (glob($site . '/tools/*.sql') as $file) {
    preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?`?(zs_web_[a-z_]+)/', (string)file_get_contents($file), $found);
    foreach ($found[1] as $name) $tables[$name] = basename($file);
}
ksort($tables);
$moves = (string)file_get_contents($site . '/lib/profile_links.php') . (string)file_get_contents($site . '/lib/social_merge.php');
$bad = [];
foreach ($tables as $name => $file) {
    $moved = preg_match('/\b' . $name . '\b/', $moves) === 1;
    if (!$moved && !isset(STAYS[$name])) $bad[] = "$name ($file) is neither moved at a merge of accounts nor named in STAYS";
    if ($moved && isset(STAYS[$name])) $bad[] = "$name is moved at a merge, but STAYS says it is not";
}
foreach (array_diff_key(STAYS, $tables) as $name => $why) $bad[] = "$name of STAYS is in no file of website/tools";
if (count($tables) < 30) $bad[] = 'only ' . count($tables) . ' tables found';
foreach ($bad as $line) fwrite(STDERR, "FAIL $line\n");
echo $bad ? '' : 'merge_tables: ' . count($tables) . " tables, every one moved or left on purpose\n";
exit($bad ? 1 : 0);
