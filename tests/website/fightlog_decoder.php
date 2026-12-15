<?php
// php tests/website/fightlog_decoder.php: 7.12.0 (KL-23, PLAN.md 9.12). fl_unpack() of website/lib/fightlog.php reads
// every record the library's own packer wrote into tests/website/fixtures/fightlog (test_fightlog --write-fixtures):
// the result and every field of the detail as NAME.json says (players, hits, kills, notes, the cp1250 names turned to
// UTF-8, the longest record, the cut one); a newer version answers 2; a record cut at any byte or with a byte past its
// end answers 1 and gives no detail. The words of the values (time, distance, flight, zones, dodge) follow !lastfight.
declare(strict_types=1);

const FLT_ROOT = __DIR__ . '/../..';
function t(string $key, ...$args): string { return $args ? $key . ':' . implode(',', $args) : $key; }
function fmt_num($n, int $dec = 0): string { return number_format((float) $n, $dec, '.', "\u{00A0}"); }
require FLT_ROOT . '/website/lib/stats.php';
require FLT_ROOT . '/website/lib/fightlog.php';

function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('FAILED: ' . $what);
}

function same($want, $got, string $what): void
{
    if ($want !== $got) throw new RuntimeException('FAILED: ' . $what . "\n  want " . var_export($want, true) . "\n  got  " . var_export($got, true));
}

$dir = __DIR__ . '/fixtures/fightlog';
$names = array_map(static fn(string $f): string => basename($f, '.json'), glob($dir . '/*.json'));
sort($names);
same(['basic', 'bots_assists', 'broken', 'dodge', 'future_version', 'left', 'longest', 'notes', 'teamkill', 'truncated'], $names, 'the ten records of the packer');
$fields = 0;
foreach ($names as $name) {
    $want = json_decode((string) file_get_contents("$dir/$name.json"), true, 64, JSON_THROW_ON_ERROR);
    $bin = (string) file_get_contents("$dir/$name.bin");
    $got = fl_unpack($bin, $d);
    same($want['result'], $got, "$name: the result");
    if ($want['result'] !== 0) {
        same(null, $d, "$name: no detail for a record that cannot be read");
        continue;
    }
    same((int) $want['row']['bytes'], strlen($bin), "$name: the length of the record is the column bytes");
    // field by field, then the whole array (the same keys in the same order, the same types)
    foreach (['ver', 'flags', 'before_s', 'after_s', 'from_dt', 'end_dt'] as $k) {
        same($want['detail'][$k], $d[$k], "$name: $k");
        $fields++;
    }
    same(count($want['detail']['players']), count($d['players']), "$name: the number of players");
    foreach ($want['detail']['players'] as $i => $p) {
        foreach ($p as $k => $v) {
            same($v, $d['players'][$i][$k], "$name: player $i $k");
            $fields++;
        }
    }
    same(count($want['detail']['events']), count($d['events']), "$name: the number of events");
    same((int) $want['row']['events'], count($d['events']), "$name: the column events");
    foreach ($want['detail']['events'] as $i => $e) {
        foreach ($e as $k => $v) {
            same($v, $d['events'][$i][$k], "$name: event $i $k");
            $fields++;
        }
    }
    same($want['detail'], $d, "$name: the whole detail");
}
check($fields > 1300, "every field compared ($fields)");

// the polish names of the cp1250 game arrive as UTF-8, the notes keep their points
fl_unpack((string) file_get_contents("$dir/notes.bin"), $notes);
same('Łukasz', $notes['players'][0]['name'], 'a Polish name');
same('Zażółć gęślą', $notes['events'][1]['text'], 'a Polish note');
same(-5, $notes['events'][1]['points'], 'negative points of a note');
// the longest record: 16 players, more than 16 took part
fl_unpack((string) file_get_contents("$dir/longest.bin"), $long);
same(16, count($long['players']), 'at most 16 players');
same(1, $long['flags'] & 1, 'the flag of more than 16 players');
check(count(array_filter($long['events'], static fn(array $e): bool => ($e['who'] ?? 0) === FL_WHO_OTHER)) > 0, 'a player past the 16th is 254');

// a record cut at any byte, or with a byte past its end, cannot be read
foreach (['basic', 'notes', 'bots_assists', 'dodge', 'left', 'teamkill'] as $name) {
    $bin = (string) file_get_contents("$dir/$name.bin");
    for ($n = 0; $n < strlen($bin); $n++) {
        same(1, fl_unpack(substr($bin, 0, $n), $d), "$name cut to $n bytes");
        same(null, $d, "$name cut to $n bytes: no detail");
    }
    same(1, fl_unpack($bin . "\0", $d), "$name with a byte past its end");
    $future = $bin;
    $future[0] = chr(2);
    same(2, fl_unpack($future, $d), "$name as format 2");
    $bad = $bin;
    // the first event's kind made unknown
    fl_unpack($bin, $ok);
    $at = 10;
    foreach ($ok['players'] as $p) $at += 6 + strlen($p['name']);
    if ($ok['events']) {
        $bad[$at] = chr(9);
        same(1, fl_unpack($bad, $d), "$name with an unknown kind of event");
    }
}
same(1, fl_unpack('', $d), 'an empty detail');
same(2, fl_unpack(str_repeat("\x02", 10), $d), 'ten bytes of format 2');

// the words of the values, as !lastfight says them
same('0.00 s', fl_secs(0), 'the moment of the death');
same("\u{2212}6.42 s", fl_secs(-385), 'before the death');
same('+0.35 s', fl_secs(21), 'after the death');
same('0.00 s', fl_secs(-0), 'no sign for zero');
same('35 m', fl_meters(490, false), '490 px = 35 m');
same('~36 m', fl_meters(504, true), 'an estimated distance');
same('', fl_meters(65535, false), 'an unknown distance');
same('', fl_meters(14 * 1000, false), 'past any map');
same('0.33 s', fl_flight(330, false), 'a flight');
same('~0.34 s', fl_flight(340, true), 'an estimated flight');
same('', fl_flight(65535, false), 'an unknown flight');
same('3 m/s', fl_speed(31), 'a speed in tenths');
same('', fl_speed(65535), 'an unknown speed');
same('fl_zone_0', fl_zones([1, 0, 0, 0], false), 'one hit: its zone');
same("1\u{00A0}fl_zone_1, 1\u{00A0}fl_zone_3", fl_zones([0, 1, 0, 1], false), 'several hits');
same("~2\u{00A0}fl_zone_1", fl_zones([0, 2, 0, 0], true), 'a guessed zone');
same('fl_zone_3', fl_zones([0, 0, 0, 1], true), 'no ~ for a zone not told');
same('', fl_zones([0, 0, 0, 0], false), 'no hit');
same('fl_dodge_2 fl_dodge_still', fl_dodge(18), 'hard, he stood still');
same('fl_dodge_6', fl_dodge(6), 'a blast');
same('', fl_dodge(0), 'no class for a kill');
same('Barrett M82A1', fl_weapon_name(8), 'a weapon by Soldat\'s number');
same('Fists', fl_weapon_name(255), 'fists are 255');
same('fl_no_weapon', fl_weapon_name(-1), 'no weapon in the column');
same('fl_no_weapon', fl_weapon_name(FL_WEAPON_NONE), 'no weapon in the detail');
same('Cluster Grenade', fl_weapon_name(52), 'the bomblets of a cluster');
same('fl_weapon_other', fl_weapon_name(77), 'a number the site does not know');
same(' AND weapon IN (51, 52)', fl_weapon_cond(51), 'the cluster filter takes its bomblets');
same('', fl_weapon_cond(-1), 'no filter');
same('fl_life_s:34', fl_life(34000), 'a short life');
same('fl_life_ms:2,05', fl_life(125400), 'a longer life');
foreach (FL_WEAPONS as $n => $key) check(isset(WEAPON_NAMES[$key]), "weapon $n has a name");

echo "fightlog decoder: 10 records of the packer, $fields fields, cut and longer records, the words of the values\n";
