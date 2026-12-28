<?php
// TEST-03 (the website's part): lib/antifake_codec.php against the fixtures AntiFake's affixture writes
// (tests/website/fixtures/antifake/, synthetic accounts only): every field of every record, the code pages,
// KeptToConsole, SanitizeString, the whole CalculateSimilarity table, LinkScoreOf, records cut short, with bytes too
// many or absurd counts, and the dates the way MyDate writes them.
declare(strict_types=1);
require __DIR__ . '/antifake_common.inc';

const AFT_FIX = __DIR__ . '/fixtures/antifake/';

function fixture(string $name): array
{
    return json_decode((string) file_get_contents(AFT_FIX . $name), true, 64, JSON_THROW_ON_ERROR);
}

function hex(string $s): string
{
    return strtoupper(bin2hex($s));
}

// a date of a fixture: {"bits": the 8 bytes as they lie in memory, "value": %.17g}
function same_date(array $want, float $got, string $what): void
{
    if ($want['value'] === 'NaN') {
        check(is_nan($got), "$what is NaN");
    } else {
        same($want['bits'], hex(pack('e', $got)), "$what (bits)");
    }
}

function same_text(array $want, string $raw, int $codepage, string $what): void
{
    same($want['hex'], hex($raw), "$what (bytes)");
    same($want['utf8'], af_clean_utf8(af_cp_text($raw, $codepage)), "$what (UTF-8)");
}

// ---- every account fixture, field by field
$profiles = 0;
foreach (glob(AFT_FIX . 'profile-*.json') as $file) {
    $f = fixture(basename($file));
    $bin = (string) file_get_contents(AFT_FIX . $f['file']);
    $cp = (int) $f['codepage'];
    $tag = $f['file'];
    same($f['size'], strlen($bin), "$tag size");
    $r = af_unpack_profile($bin);
    check($r['ok'], "$tag decodes: " . ($r['error'] ?? ''));
    same([], $r['warn'], "$tag has no warnings");
    $h = $r['head'];
    foreach (['name', 'steam', 'hwid', 'ip'] as $k) {
        same_text($f['head'][$k], $h[$k], $cp, "$tag head $k");
        same($f['head'][$k . '_len'], $h[$k . '_len'], "$tag head {$k}_len");
    }
    same_date($f['head']['register_time'], $h['register_time'], "$tag registered");
    same_date($f['head']['last_played'], $h['last_played'], "$tag last played");
    same($f['head']['time_played'], $h['time_played'], "$tag time played");
    same($f['head']['time_spectator'], $h['time_spectator'], "$tag time spectator");
    same($f['head']['counts'], $h['counts'], "$tag counts");
    foreach (['names', 'steams', 'hwids', 'ips'] as $kind => $list) {
        same(count($f[$list]), count($r['lists'][$kind]), "$tag $list count");
        foreach ($f[$list] as $q => $e) {
            $g = $r['lists'][$kind][$q];
            same_text($e['text'], $g['text'], $cp, "$tag {$list} #$q text");
            same($e['len'], $g['len'], "$tag {$list} #$q len");
            // the counted text is the field up to Len, cut at a zero byte
            $field = substr(hex2bin($e['field_hex']), 0, min($e['len'], 64));
            same(strpos($field, "\0") === false ? $field : substr($field, 0, strpos($field, "\0")), $g['text'], "$tag {$list} #$q field");
            foreach (['is_active', 'first_used', 'last_used', 'logins', 'spectator', 'played'] as $k) same($e[$k], $g[$k], "$tag {$list} #$q $k");
            same_date($e['first_date'], $g['first_date'], "$tag {$list} #$q first date");
            same_date($e['last_date'], $g['last_date'], "$tag {$list} #$q last date");
        }
    }
    same(count($f['visits']), count($r['visits']), "$tag visit count");
    foreach ($f['visits'] as $q => $v) {
        $g = $r['visits'][$q];
        same_date($v['started'], $g['started'], "$tag visit $q start");
        foreach (['seconds', 'confidence', 'flags', 'servers'] as $k) same($v[$k], $g[$k], "$tag visit $q $k");
        foreach (['ip' => 'ip', 'name' => 'name', 'hwid' => 'hwid', 'country' => 'country'] as $k => $mine) {
            same_text($v[$k], $g[$mine], $cp, "$tag visit $q $k");
        }
    }
    $s = $f['steam_info'];
    foreach (['steam_id', 'persona', 'country'] as $k) same_text($s[$k], $r['steam'][$k], $cp, "$tag steam $k");
    $pf = hex2bin($s['persona_field_hex']);
    same(strpos($pf, "\0") === false ? $pf : substr($pf, 0, strpos($pf, "\0")), $r['steam']['persona'], "$tag persona field");
    same_date($s['created'], $r['steam']['created'], "$tag steam created");
    same_date($s['fetched'], $r['steam']['fetched'], "$tag steam fetched");
    foreach (['visible', 'vac_bans', 'game_bans', 'community_ban', 'trade_ban', 'days_since_last_ban'] as $k) {
        same($s[$k], $r['steam'][$k], "$tag steam $k");
    }
    $profiles++;
}
same(12, $profiles, 'the twelve account fixtures');

// ---- what the special fixtures are about
$r = af_unpack_profile((string) file_get_contents(AFT_FIX . 'profile-empty.bin'));
check(af_profile_empty($r) && !af_is_technical($r), 'the empty account is empty');
check(!af_profile_empty(af_unpack_profile((string) file_get_contents(AFT_FIX . 'profile-minimal.bin'))), 'the minimal account is not');
$r = af_unpack_profile((string) file_get_contents(AFT_FIX . 'profile-name64.bin'));
same(64, strlen($r['head']['name']), 'a name of 64 bytes without a zero after it is read whole');
same(64, mb_strlen(af_db_text($r['head']['name'], 1250, 64), 'UTF-8'), 'and fits its column');
$r = af_unpack_profile((string) file_get_contents(AFT_FIX . 'profile-visits200.bin'));
same(200, count($r['visits']), 'two hundred visits');
same($r['visits'], af_keep_newest($r['visits'], 200), 'KeepNewestVisits keeps all 200');
$r = af_unpack_profile((string) file_get_contents(AFT_FIX . 'profile-bad-dates.bin'));
same(null, af_dt($r['head']['register_time']), 'NaN is never');
same(null, af_dt($r['head']['last_played']), '-1e300 is never');
same(null, af_dt($r['lists'][0][0]['last_date']), 'infinity is never');
same(null, af_dt($r['lists'][3][0]['first_date']), '-1 is never');
same(null, af_dt($r['lists'][3][0]['last_date']), '1e300 is never');
same(-5, $r['visits'][0]['seconds'], 'a visit of -5 seconds is read as it is');
$r = af_unpack_profile((string) file_get_contents(AFT_FIX . 'profile-steam-utf8.bin'));
same('Żółw', af_shown(af_cp_text(af_text_kept($r['steam']['persona'], 1250), 1250)), 'an old Steam name in raw UTF-8 is read as Żółw');
same('Żółw', af_cp_text(af_text_kept("\xAF\xF3\xB3w", 1250), 1250), 'and the same name kept in 1250 too');
$a = af_unpack_profile((string) file_get_contents(AFT_FIX . 'profile-bytes-1250.bin'));
$texts = array_map(static fn($e) => af_db_text($e['text'], 1250, 64), $a['lists'][0]);
same(count($texts), count(array_unique($texts)), 'the bytes 81 83 88 90 98 stay five different names in 1250');
$b = af_unpack_profile((string) file_get_contents(AFT_FIX . 'profile-pairs.bin'));
$texts = array_map(static fn($e) => $e['text'], $b['lists'][0]);
same(count($texts), count(array_unique($texts)), 'names differing only by case, a trailing space or an accent stay apart');

// ---- the columns SharedRow writes, from the record (what --check-source compares)
$r = af_unpack_profile((string) file_get_contents(AFT_FIX . 'profile-minimal.bin'));
same(['name' => 'Gracz', 'steam' => 'S12345678', 'computer' => 'A1B2C3D4E5F60718', 'address' => '192.0.2.10',
    'last_played' => af_dt($r['head']['last_played']), 'time_played' => 3600], af_header_columns($r, 1250), 'header columns');
$r = af_unpack_profile((string) file_get_contents(AFT_FIX . 'profile-empty.bin'));
same(['name' => '', 'steam' => null, 'computer' => '', 'address' => '', 'last_played' => null, 'time_played' => 0],
    af_header_columns($r, 1250), 'an empty account: no Steam id is NULL, the rest empty');

// ---- broken records
$good = (string) file_get_contents(AFT_FIX . 'profile-full.bin');
check(af_unpack_profile($good)['ok'], 'profile-full is good');
check(!af_unpack_profile(substr($good, 0, -1))['ok'], 'one byte short');
check(!af_unpack_profile($good . "\0")['ok'], 'one byte too many');
check(!af_unpack_profile(substr($good, 0, 340))['ok'], 'shorter than an empty record');
check(!af_unpack_profile('')['ok'], 'nothing');
$absurd = substr_replace($good, pack('V', 100001), 204, 4);
check(!af_unpack_profile($absurd)['ok'], 'a list count above 100000');
check(!af_unpack_profile(substr_replace($good, pack('V', 0xFFFFFFFF), 204, 4))['ok'], 'a negative list count');
$empty = (string) file_get_contents(AFT_FIX . 'profile-empty.bin');
check(!af_unpack_profile(substr_replace($empty, pack('V', 100001), 220, 4))['ok'], 'a visit count above 100000');
check(!af_unpack_profile(substr_replace($empty, pack('V', 1), 220, 4))['ok'], 'a visit count with no visit after it');
check(!af_unpack_profile(substr_replace($empty, pack('V', 0xFFFFFFFF), 0, 4))['ok'], 'a negative index');
$r = af_unpack_profile(substr_replace($empty, pack('v', 3), 4 + 192, 2));
check($r['ok'] && $r['warn'] === ['count 0'], 'a count of the profile unlike its list is a warning only');
$r = af_unpack_profile(substr_replace($empty, pack('V', 7), 0, 4));
check($r['ok'] && $r['warn'] === ['index 7'], 'an index other than 0 is a warning only');
// a record of the builder of the tests is a record of the library
same($empty, aft_record([]), 'the builder writes the empty record of the library');
$built = aft_record(aft_player('Gracz', 'S12345678', 'A1B2C3D4E5F60718', '192.0.2.10', [aft_visit('2026-12-01 10:00:00', 600)]));
check(af_unpack_profile($built)['ok'], 'a built record decodes');

// ---- places
$places = 0;
foreach (glob(AFT_FIX . 'geo-*.json') as $file) {
    $f = fixture(basename($file));
    $bin = (string) file_get_contents(AFT_FIX . $f['file']);
    $g = af_unpack_geo($bin);
    check($g !== null, "{$f['file']} decodes");
    foreach (['ip', 'continent', 'continent_code', 'country', 'country_code', 'region', 'city', 'isp', 'reverse_dns', 'zip', 'timezone'] as $k) {
        same_text($f[$k], $g[$k], (int) $f['codepage'], "{$f['file']} $k");
    }
    foreach (['is_mobile', 'is_proxy', 'is_hosting'] as $k) same($f[$k], $g[$k], "{$f['file']} $k");
    same_date($f['last_updated'], $g['last_updated'], "{$f['file']} last updated");
    $places++;
}
same(6, $places, 'the six place fixtures');
same(null, af_unpack_geo(str_repeat("\0", 514)), 'a place of 514 bytes');
same(null, af_unpack_geo(str_repeat("\0", 516)), 'a place of 516 bytes');

// ---- code pages, KeptToConsole, SanitizeString
$f = fixture('codepage.json');
foreach ($f['cases'] as [$cp, $byte, $utf8]) same($utf8, hex(af_cp_text(hex2bin($byte), $cp)), "CodepageToUtf8 $cp $byte");
same(4 * 128, count($f['cases']), 'every upper byte of 1250, 1252, UTF-8 (alone, each is ?) and another code page');
same('Gżegżółka', af_cp_text("G\xBFeg\xBF\xF3\xB3ka", 1250), '1250 text');
foreach (fixture('kepttoconsole.json')['cases'] as $c) {
    same($c['out'], hex(af_text_kept(hex2bin($c['in']), $c['codepage'])), "KeptToConsole {$c['codepage']} {$c['in']}");
}
foreach (fixture('sanitize.json')['cases'] as $c) same($c['out'], hex(af_name_plain(hex2bin($c['in']))), "SanitizeString {$c['in']}");

// ---- CalculateSimilarity: the whole table and the pairs, as names with their raw bytes
function af_similarity(string $a, string $b): int
{
    return af_similarity_plain(af_name_plain($a), af_name_plain($b), af_same_name($a, $b));
}
$f = fixture('similarity.json');
foreach ($f['table'] as [$len, $dist, $value]) same($value, AF_SIMILARITY[$len][$dist], "similarity table $len $dist");
same(count($f['table']), array_sum(array_map('count', AF_SIMILARITY)), 'no value more in the table');
foreach ($f['pairs'] as $p) same($p['value'], af_similarity(hex2bin($p['a']), hex2bin($p['b'])), "similarity {$p['a']} {$p['b']}");
same(62, AF_SIMILARITY[8][3], 'Round(62.5) of Pascal is 62');
same(0, af_similarity('', ''), 'two empty names say nothing');
same(100, af_similarity('***', '***'), 'the same name of signs alone');
same(0, af_similarity('***', '-=-'), 'two names of signs alone are not alike for that');
same(0, af_similarity('Kowal', '^^'), 'an empty plain name and a name are not');
same(1, af_similarity_plain('name', str_repeat('a', 70)), 'past 64 letters the formula');
same(50, af_similarity_plain(str_repeat('a', 66), str_repeat('a', 33) . str_repeat('b', 33)), 'past 64 letters an exact 50');

// ---- LinkScoreOf
$f = fixture('linkscore.json');
same(['computer' => AF_LINK_COMPUTER, 'address' => AF_LINK_ADDRESS, 'steam' => AF_LINK_STEAM, 'network' => AF_LINK_NETWORK], $f['bits'], 'the bits');
foreach ($f['cases'] as $c) {
    $sim = af_similarity($c['a'], $c['b']);
    same([$c['score'], $c['signals']], af_link_score($c['bits'], $c['named'], $sim), "LinkScoreOf {$c['bits']} {$c['a']}/{$c['b']} {$c['named']}");
}

// ---- dates: MyDate rounds to the millisecond and drops it
$noon = aft_td('2026-12-01 12:00:00');
same('2026-12-01 12:00:00', af_dt($noon), 'noon');
same('2026-12-01 12:00:00', af_dt($noon + 0.6 / 86400), '12:00:00.600 is 12:00:00, not 12:00:01');
same('2026-12-01 12:00:00', af_dt($noon + 0.999 / 86400), '12:00:00.999 too');
same('2026-12-01 12:00:01', af_dt($noon + 0.9996 / 86400), '12:00:00.9996 is rounded to 12:00:01.000');
same('2026-12-01 11:59:59', af_dt($noon - 0.3 / 86400), '11:59:59.700');
same('2026-12-02 00:00:00', af_dt(aft_td('2026-12-01 23:59:59') + 0.9999 / 86400), 'the rounding crosses midnight');
same(null, af_dt(1.0), '1 is never');
same('1899-12-31 12:00:00', af_dt(1.5), 'just after 1');
same(null, af_dt(2958465.0), '9999-12-31 is never');
same(null, af_dt(NAN), 'NaN');
same(null, af_dt(-INF), '-inf');
same(af_unix('2027-03-28 02:30:00') - af_unix('2027-03-28 01:30:00'), 3600, 'the game clock has no change of time');
same(null, af_unix('2026-12-01'), 'a date without a time is no DATETIME');

// ---- UTF-8 and text
same('a?b', af_clean_utf8("a\xC3b"), 'a cut sequence');
same('??', af_clean_utf8("\xC1\x8A"), 'an overlong J');
same('???', af_clean_utf8("\xED\xA0\x80"), 'a surrogate');
same("\xF0\x9F\x98\x80", af_clean_utf8("\xF0\x9F\x98\x80"), 'a four-byte letter stays');
same('????', af_clean_utf8("\xF4\x90\x80\x80"), 'past U+10FFFF');
same('ab', af_utf8_left('abc', 2), 'Utf8Left');
same('żó', af_utf8_left('żół', 2), 'Utf8Left counts letters');
same('x x', af_shown("x\u{0081}x"), 'C1 controls are a space where text is only shown');
same('a b c', af_shown("a\nb\tc"), 'every control, the tab too');
same("x\u{0081}x", af_db_text("x\x81x", 1250, 64), 'keys keep the exact text');
same('??', af_utf8_to_cp("\xE2\x82", 1250), 'Utf8ToCodepage: each byte of a cut sequence is ?');
same("\x80", af_utf8_to_cp("\xE2\x82\xAC", 1250), 'the euro sign');

// ---- Steam forms, networks, the demo recorder
same(['S1885850061', '76561199846115789'], af_steam_forms('S1885850061'), 'the S form');
same(['S1885850061', '76561199846115789'], af_steam_forms('76561199846115789'), 'the 64-bit form');
same([], af_steam_forms('S0'), 'S0 is no Steam account');
same([], af_steam_forms(''), 'nothing');
same([], af_steam_forms('S12x'), 'not a number');
same([], af_steam_forms('99999999999999999999'), 'past Int64');
same('83.24.17.', af_net24('83.24.17.9'), 'Net24Of');
same('2001:db8::1', af_net24('2001:db8::1'), 'IPv6 stays whole');
$demo = static fn(array $extra): array => af_unpack_profile(aft_record(array_replace(['name' => 'DEMO', 'ip' => '0.0.0.0',
    'time_spectator' => 7200, 'names' => [['text' => 'DEMO']], 'steams' => [['text' => 'S90000001']],
    'ips' => [['text' => '0.0.0.0']], 'visits' => [aft_visit('2026-12-01 10:00:00', 7200, '0.0.0.0', '')]], $extra)));
check(af_is_technical($demo([])), 'the demo recorder');
check(af_is_technical($demo(['ip' => ''])), 'with no address in use');
check(af_is_technical($demo(['visits' => []])), 'without visits');
check(!af_is_technical($demo(['time_played' => 1])), 'time played: a player');
check(!af_is_technical($demo(['hwid' => 'ABCD'])), 'a computer in use');
check(!af_is_technical($demo(['hwids' => [['text' => 'ABCD']]])), 'a computer in the list');
check(!af_is_technical($demo(['ips' => []])), 'no address at all');
check(!af_is_technical($demo(['ips' => [['text' => '0.0.0.0'], ['text' => '192.0.2.1']]])), 'a second, real address');
check(!af_is_technical($demo(['ip' => '192.0.2.1'])), 'a real address in use');
check(!af_is_technical($demo(['visits' => [aft_visit('2026-12-01 10:00:00', 60, '192.0.2.1', '')]])), 'a visit from a real address');
check(!af_is_technical($demo(['visits' => [aft_visit('2026-12-01 10:00:00', 60, '0.0.0.0', 'ABCD')]])), 'a visit with a computer');

echo "antifake codec: $profiles accounts and $places places field by field, code pages, KeptToConsole, SanitizeString, similarity, links and dates match AntiFake\n";
