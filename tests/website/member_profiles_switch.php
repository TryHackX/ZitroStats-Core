<?php
// php tests/website/member_profiles_switch.php: 7.7.0 (audit WWW-06). Private messages switched off empty the game's map
// of the players to tell of new messages (zs_web_member_profiles). An emptying that fails is said (false), and while the
// messages stay off it is tried again (member_profiles_settle: every save of the settings and the hourly clean-up) until
// nothing is left. No database: the table is a list here, and the first DELETE fails as an interrupted query would.
declare(strict_types=1);
ini_set('error_log', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zs-member-profiles-test.log');
require __DIR__ . '/../../website/lib/member_profiles.php';

$GLOBALS['pm'] = true;
$GLOBALS['table'] = [[1, 10, 5], [2, 20, 6]];
$GLOBALS['fail'] = 0;
$GLOBALS['deletes'] = 0;
function has_table(string $t): bool { return $t === 'zs_web_member_profiles'; }
function community_set(string $k) { return $k === 'pm_enabled' ? $GLOBALS['pm'] : null; }
function val(string $sql, array $args = [])
{
    if ($sql !== 'SELECT 1 FROM zs_web_member_profiles LIMIT 1') throw new RuntimeException('unexpected query: ' . $sql);
    return $GLOBALS['table'] ? 1 : null;
}
function q(string $sql, array $args = [])
{
    if ($GLOBALS['fail'] > 0) {
        $GLOBALS['fail']--;
        throw new PDOException('Lock wait timeout exceeded; try restarting transaction');
    }
    if ($sql === 'DELETE FROM zs_web_member_profiles') { $GLOBALS['deletes']++; $GLOBALS['table'] = []; return null; }
    if (str_starts_with($sql, 'INSERT IGNORE INTO zs_web_member_profiles')) { $GLOBALS['table'] = [[1, 10, 5]]; return null; }
    throw new RuntimeException('unexpected query: ' . $sql);
}
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}

// the messages are on: nothing to settle
check(member_profiles_settle() && $GLOBALS['deletes'] === 0, 'messages on: the map stays');
// switched off, and the emptying fails: said, and what is left is known
$GLOBALS['pm'] = false;
$GLOBALS['fail'] = 1;
check(member_profiles_switch(false) === false, 'a failed emptying is said');
check(member_profiles_left() && count($GLOBALS['table']) === 2, 'the map is left behind');
// the next save of the same settings (or the hourly clean-up) tries again
check(member_profiles_settle() && $GLOBALS['table'] === [] && !member_profiles_left(), 'settled at the next try');
check(member_profiles_settle() && $GLOBALS['deletes'] === 1, 'an empty map is not emptied again');
// a try that fails again stays false until it works
$GLOBALS['table'] = [[3, 30, 7]];
$GLOBALS['fail'] = 2;
check(!member_profiles_settle() && !member_profiles_settle() && member_profiles_settle() && $GLOBALS['table'] === [], 'tried again until it is done');
// switched on again: the map is filled
$GLOBALS['pm'] = true;
check(member_profiles_switch(true) && count($GLOBALS['table']) === 1, 'switched on, the map is filled');
@unlink(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zs-member-profiles-test.log');
echo "Member profiles switch OK\n";
