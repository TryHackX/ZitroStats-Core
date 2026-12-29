<?php
// php tests/website/tele_marks.php: what the website says about the objects of a map in the game (lib/tele.php): the text it
// sends is the one of fixtures/tele/cases.txt; the mark "other tele" of a run made with other objects, not with other
// colours; the state the game wrote, for the editor and for the page of the map; the name of the key. SQLite in memory.
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
foreach (['tele', 'game_settings', 'map_reset'] as $lib) require_once ZS_ROOT . '/lib/' . $lib . '.php';

moderation_site('admin');
sqlite_tables(db(), 'tele.sql');
db()->exec('ALTER TABLE zs_server ADD COLUMN settings TEXT');
foreach (['tele_set INTEGER DEFAULT 0', "tele_state TEXT DEFAULT ''"] as $column) db()->exec("ALTER TABLE zs_climb_maps ADD COLUMN $column");
same(true, tele_game_ready(), 'the decisions take the text of a set');

// the library reads the same lines (source_dll/tests/test_tele.pas)
$cases = json_decode((string) file_get_contents(__DIR__ . '/fixtures/tele/cases.json'), true, 16, JSON_THROW_ON_ERROR);
$texts = file(__DIR__ . '/fixtures/tele/cases.txt', FILE_IGNORE_NEW_LINES);
same(count($texts), count($cases), 'a text of each set');
foreach ($cases as $i => $case) {
    $err = [];
    $set = tele_clean($case['set'], $err);
    same([], $err, $case['name']);
    same($texts[$i], tele_game_text($set, $case['id'], $case['geo']), $case['name']);
}

// ---------------- the mark of a run ----------------
$version = static function (int $id, string $map, string $state, string $text): void {
    q("INSERT INTO zs_web_tele_sets (id, server_id, map_name, state, data, game_text, admin, created, published) VALUES (?, 1, ?, ?, '{}', ?, 'root', 1, 1)", [$id, $map, $state, $text]);
};
$version(1, 'ctf_Mark', 'superseded', 'v2;1;aa;T,A,a,a,10,10,c,0,0,20,80,0');
$version(2, 'ctf_Mark', 'superseded', 'v2;2;bb;T,A,a,a,10,10,c,5,0,20,80,0');
$version(3, 'ctf_Mark', 'superseded', '');
$version(4, 'ctf_Mark', 'published', 'v2;4;bb;T,A,a,a,10,10,c,0,0,20,80,0');
$marks = tele_other_marks(1, 'ctf_Mark', [10 => 4, 11 => 1, 12 => 2, 13 => 3, 14 => 0, 15 => 99]);
same([12, 13, 14, 15], array_keys($marks), 'no mark for the version in force nor for one with the same objects');
check(str_contains($marks[14], h(t('tl_other_none'))), 'a run without objects says so');
same([], tele_other_marks(1, 'ctf_None', [10 => 1]), 'a map without objects now marks nothing');

// ---------------- a publication over another one ----------------
$one = tele_clean($cases[0]['set'], $err) + ['geo' => ''];
same('409 ' . t('tl_conflict', 4), refusal(static fn() => tele_publish(1, 'ctf_Mark', $one, 2, false, '')), 'another version since the editor looked');
same('409 ' . t('tl_conflict_off'), refusal(static fn() => tele_publish(1, 'ctf_None', $one, 2, false, '')), 'the objects were switched off since');

// ---------------- the state in the game ----------------
$n = 0;
// [the last decision: action, its result (null: not taken yet)], [the version and the state the game wrote]
$state = static function (?array $decision, array $game, bool $off = false) use (&$n): array {
    $map = 'ctf_S' . ++$n;
    q('INSERT INTO zs_climb_maps (server_id, map_name, tele_set, tele_state) VALUES (1, ?, ?, ?)', [$map, ...$game]);
    if ($decision !== null) {
        q('INSERT INTO zs_climb_decisions (server_id, run_id, action, map_name, value, created_at, applied_at, result) VALUES (1, 0, ?, ?, ?, ?, ?, ?)',
            [$decision[0], $map, $decision[0] === 'tele_set' ? '7' : '', '2026-12-01 10:00:00', $decision[1] === null ? null : '2026-12-01 10:01:00', $decision[1]]);
    }
    q('UPDATE zs_server SET settings = ? WHERE server_id = 1', [json_encode(['hash' => 'x', 'keys' => $off ? [['section' => 'Climb', 'key' => 'Tele', 'type' => 'bool', 'value' => '0', 'def' => '1']] : []])]);
    return [tele_game_state(1, $map)[0], tele_game_answer(1, $map), tele_tile_note(1, $map)];
};
$set = '#7';
$at = [fmt_date('2026-12-01 10:00:00'), fmt_date('2026-12-01 10:01:00')];
foreach ([
    'nothing was published' => [[null, [0, '']], ['none', ['info', ''], '']],
    'the game has not taken it yet' => [[['tele_set', null], [0, '']], ['waiting', ['info', t('tl_game_waiting', $set, $at[0]), true], t('tl_tile_not_yet')]],
    'it works' => [[['tele_set', 'ok'], [7, 'on']], ['applied', ['ok', t('tl_game_applied', $set, $at[1]) . ' ' . t('tl_game_look')], '']],
    'a game that writes no state' => [[['tele_set', 'ok'], [0, '']], ['applied', ['ok', t('tl_game_applied', $set, $at[1]) . ' ' . t('tl_game_look')], '']],
    'switched off in the game' => [[['tele_set', 'ok'], [7, 'off']], ['off', ['warn', t('tl_game_off', $set)], t('tl_tile_off')]],
    'the map changed' => [[['tele_set', 'ok'], [7, 'stale']], ['stale', ['warn', t('tl_game_stale', $set)], t('tl_tile_check')]],
    'refused, another version still works' => [[['tele_set', 'refused: name P123'], [5, 'on']],
        ['refused', ['bad', t('tl_game_refused', $set, $at[1], 'name P123') . ' ' . t('tl_game_still', 5)], t('tl_tile_not_yet')]],
    'refused, nothing works' => [[['tele_set', 'refused: name P123'], [0, 'off']], ['refused', ['bad', t('tl_game_refused', $set, $at[1], 'name P123')], t('tl_tile_not_yet')]],
    'switched off here' => [[['tele_off', 'ok'], [0, 'off']], ['applied', ['ok', t('tl_game_applied', t('tl_off_word'), $at[1])], '']],
    'switched off here, on again in the game' => [[['tele_off', 'ok'], [5, 'on']], ['back', ['warn', t('tl_game_back', 5)], '']],
    'off in the settings of the server' => [[['tele_set', 'ok'], [7, 'on'], true], ['setting', ['warn', t('tl_game_setting')], t('tl_tile_off')]],
] as $what => [$in, $want]) same($want, $state(...$in), $what);

// ---------------- the name of the key ----------------
foreach (['throw', 'changeweapon', 'flagthrow'] as $key) {
    q('UPDATE zs_server SET settings = ? WHERE server_id = 1', [json_encode(['hash' => 'x', 'keys' => [['section' => 'Climb', 'key' => 'TeleKey', 'type' => 'str', 'value' => $key, 'def' => 'changeweapon']]])]);
    same(t('tle_trig_key_' . $key), tele_editor_labels(1)['trig_key'], "the key $key by its name");
}
q('UPDATE zs_server SET settings = NULL');
same(t('tle_trig_key'), tele_editor_labels(1)['trig_key'], 'a server that sent no settings');

// ---------------- the words of the editor ----------------
preg_match_all("~\\bL\\.(\\w+)|\\bf\\('(\\w+)'~", aft_source(ZS_ROOT . '/assets/tele-editor.js'), $m);
$used = array_unique(array_filter(array_merge($m[1], $m[2])));
check(count($used) > 100, 'the words the script uses are found');
same([], array_values(array_diff($used, array_keys(tele_editor_labels(1)))), 'the script uses no word the page does not give it');
echo "Teleports as the game has them OK\n";
