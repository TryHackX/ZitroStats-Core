<?php
// php tests/website/lost_accounts.php: the accounts of the game somebody lost (/stolen; lib/account_reports.php). What the player
// tells is compared with what the server knows: the owner on the old network, somebody with a copy of the computer's ID, an
// owner who moved, somebody who asks for an account that was given back already. The page of the player and the page of
// the panel, the decision and the answers of the game, and the tables of the website as the library makes them.
declare(strict_types=1);
require __DIR__ . '/whole_site.inc';

const NOW = 1798000000;      // 2026-12-23
const DAY = 86400;

if (isset($argv[1])) {
    try {
        whole_site($argv[1], [1 => ['Climb', 'climb'], 2 => ['RSCS', 'rscs']]);
        require_once ZS_ROOT . '/lib/account_reports.php';
        require_once ZS_ROOT . '/lib/countries.php';
        foreach (['created_at TEXT', 'reason TEXT', 'result TEXT'] as $column) db()->exec("ALTER TABLE zs_climb_decisions ADD COLUMN $column");
        db()->exec('ALTER TABLE zs_players ADD COLUMN data TEXT');
        db()->exec("CREATE TRIGGER sent AFTER INSERT ON zs_climb_decisions WHEN NEW.created_at IS NULL BEGIN UPDATE zs_climb_decisions SET created_at=datetime('now') WHERE id=NEW.id; END");
        ('test_' . $argv[2])();
        echo $GLOBALS['checks'];
    } catch (Throwable $e) {
        while (ob_get_level() > 0) ob_end_clean();
        echo get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
        exit(1);
    }
    exit;
}
$n = array_sum(whole_site_each(__FILE__, ['guest'], 'compare')) + array_sum(whole_site_each(__FILE__, ['guest'], 'player')) + array_sum(whole_site_each(__FILE__, ['guest'], 'choice'))
    + array_sum(whole_site_each(__FILE__, ['admin'], 'panel'));

// the tables the library makes are those of the website's SQL, column by column
$flat = static fn(string $s): string => strtolower((string) preg_replace(['/\s+/', '/\s*([(),=])\s*/'], [' ', '$1'], trim($s)));
$pas = aft_source(dirname(__DIR__, 2) . '/source_dll/zs_identity.pas');
$sql = aft_source(dirname(__DIR__, 2) . '/website/tools/community.sql');
foreach (['REPORTS_TABLE' => 'zs_web_account_reports', 'PLACES_TABLE' => 'zs_account_places'] as $const => $table) {
    check(preg_match("/^  $const = (.*?);\n/ms", $pas, $m) === 1, "zs_identity.pas has $const");
    preg_match_all("/'((?:[^']|'')*)'/", $m[1], $parts);
    check(preg_match("/^(CREATE TABLE IF NOT EXISTS $table \(.*?\n\) ENGINE[^;]*);/ms", $sql, $s) === 1, "community.sql makes $table");
    same($flat($s[1]), $flat(str_replace("''", "'", implode('', $parts[1]))), "$table of the library and of the website");
}
echo 'lost_accounts: ' . ($n + $GLOBALS['checks']) . " checks\n";

// a place as the game or AntiFake keeps it: days before NOW
function place(string $net, int $first, int $last, int $visits = 5, array $more = []): array
{
    return $more + ['net' => $net, 'pc' => 'aa', 'first' => NOW - $first * DAY, 'last' => NOW - $last * DAY, 'visits' => $visits, 'refused' => 0, 'tried' => 0, 'geo' => null, 'af' => false];
}

function report(array $more = []): array
{
    return $more + ['id' => 1, 'server_id' => 1, 'profile_id' => 12, 'net' => '83.1.2', 'created' => NOW - DAY, 'known' => 0, 'pass_set' => NOW - 20 * DAY, 'registered' => NOW - 900 * DAY,
        'last_played' => NOW - 3 * DAY, 'played' => 90000, 'email' => 0, 'web_net' => ''];
}

// [the verdict, key => weight]; every sentence is written out in both languages (a wrong number of its values throws)
function verdict(array $r, array $places, array $d = [], array $names = [], array $others = []): array
{
    $d += ['why' => 'taken', 'year' => 0, 'month' => 0, 'last' => '', 'place' => '', 'isp' => '', 'ips' => '', 'nicks' => ''];
    foreach (['pl', 'en'] as $lang) {
        $GLOBALS['ZS_LANG'] = $lang;
        $checks = lost_checks($r, $d, lost_networks($places, $r['net'], 'aa'), $names, $others + ['open' => 0, 'many' => 0, 'given' => []], NOW);
        foreach ($checks as [$key, , $text]) check($text !== '' && !str_contains($text, 'lost_c_') && !str_contains($text, '%'), "$lang: the words of $key: $text");
    }
    return [lost_verdict($checks), array_column($checks, 1, 0)];
}

function test_compare(): void
{
    same('ABCDEFGH2345', lost_code(' abcd-efgh 2345 '), 'a code with small letters, spaces and dashes');
    same(['', '', ''], [lost_code('ABCDEFGH234'), lost_code('ABCDEFGH2340'), lost_code('ABCDEFGHI345')], 'too short, or with a sign no code has');
    same(['83.1.2', '2001:db8:1:2', '83.1.2', ''], [lost_net('83.1.2.77'), lost_net('2001:db8:1:2:3::1'), lost_net('::ffff:83.1.2.77'), lost_net('nonsense')], 'the network as the library keeps it');
    same(['83.1.2', '89.4.5', '91.6.7'], lost_nets_in("83.1.2.77, 89.4.5.*\n(91.6.7) 192.168.1.10 10.0.0.1 999.1.2.3 83.1.2.9 text"), 'the addresses in a text, without those of a home network');

    // somebody with a copy of the computer's ID set a password three weeks ago; the owner asks from the old network
    $stolen = [place('83.1.2', 800, 20, 300, ['refused' => 2, 'tried' => NOW - DAY]), place('95.9.9', 20, 3, 40)];
    [$v, $w] = verdict(report(), $stolen, ['last' => date('Y-m-d', NOW - 21 * DAY), 'ips' => '89.4.5.6']);
    same('yes', $v, 'the owner on the old network');
    same([2, 2, 1, 0], [$w['net'], $w['taker'], $w['last'], $w['ips']], 'the network, who plays since the password, the last game; an unknown address says nothing');
    // whoever took it plays no more
    same([1, 'yes'], [verdict(report(), [place('83.1.2', 800, 20), place('95.9.9', 20, 18)])[1]['idle'] ?? null, verdict(report(), [place('83.1.2', 800, 20), place('95.9.9', 20, 18)])[0]], 'nobody has played for more than two weeks');

    // a password from before the networks were kept: somebody has played since, from where is not known
    $older = ['pass_set' => NOW - 60 * DAY];
    same([1, 0, 1], array_map(static fn(int $last): ?int => verdict(report($older + ['last_played' => $last]), [])[1]['taker'] ?? null, [0, NOW - 5 * DAY, NOW - 60 * DAY + 3600]),
        'played after the password, though no network tells it; the rest of the visit it was set in is none');

    // the thief of the ID asks for an account its owner protected: another network, while the owner plays on the old one
    [$v, $w] = verdict(report(['net' => '95.9.9', 'known' => 1]), [place('83.1.2', 800, 2, 300), place('95.9.9', 5, 5, 0, ['refused' => 3, 'tried' => NOW - DAY])]);
    same(['no', -1, 1, -2], [$v, $w['net'], $w['pc'], $w['taker']], 'a copied ID from a network the account never had, while the old one plays on');
    // a join the password stopped is no game: it does not make the network one of the account
    same(-1, verdict(report(['net' => '95.9.9']), [place('83.1.2', 800, 20), place('95.9.9', 300, 300, 0, ['refused' => 9])])[1]['net'], 'a stopped join is no visit');
    // the account went back to its owner already, and the other one asks for it
    $back = [place('83.1.2', 800, 2, 300), place('95.9.9', 60, 40, 80)];
    [$v, $w] = verdict(report(['net' => '95.9.9', 'pass_set' => NOW - 30 * DAY]), $back, [], [], ['given' => [['83.1.2', NOW - 30 * DAY]]]);
    same(['no', -3], [$v, $w['given']], 'given back to somebody else before');
    same(0, verdict(report(['pass_set' => NOW - 30 * DAY]), $back, [], [], ['given' => [['83.1.2', NOW - 30 * DAY]]])[1]['given'], 'or to the same player');

    // an owner who moved: a new network and computer, the old address and the town known; AntiFake tells the places
    $geo = static fn(string $city, string $isp): array => ['af' => true, 'pc' => '', 'geo' => ['cc' => 'PL', 'city' => $city, 'isp' => $isp, 'proxy' => false]];
    $moved = [place('83.1.2', 0, 0, 1, $geo('Gdansk', 'Orange Polska')), place('89.4.5', 900, 25, 200, $geo('Krakow', 'UPC Polska'))];
    [$v, $w] = verdict(report(), $moved, ['why' => 'moved', 'ips' => '89.4.5.6', 'place' => 'Kraków, teraz Gdańsk', 'isp' => 'dawniej UPC', 'year' => 2024, 'month' => 7, 'nicks' => 'Zenek, Kto'], ['zenek']);
    same(['yes', 2, 1, 1, 0], [$v, $w['ips'], $w['place'], $w['isp'], $w['nicks']], 'an old address, the town and the provider');
    same([0, 0], [verdict(report(), $moved, ['place' => 'Berlin', 'isp' => 'Vodafone'])[1]['place'], verdict(report(), $moved, ['place' => 'Berlin', 'isp' => 'Vodafone'])[1]['isp']], 'other ones say nothing by themselves');
    same(1, verdict(report(), [place('83.1.2', 0, 0, 1, $geo('Krakow', 'UPC Polska')), $moved[1]])[1]['net'], 'another network of the same town and provider');
    same([-1, 0, -1], [verdict(report(), $moved, ['year' => 2019])[1]['since'], verdict(report(), $moved, ['year' => 2024])[1]['since'], verdict(report(), $moved, ['nicks' => 'Obcy'], ['zenek'])[1]['nicks']],
        'years off, the right year without its month, a nick nobody saw');

    // nothing known: nothing decided
    [$v, $w] = verdict(report(['pass_set' => NOW - 3 * DAY]), []);
    same(['unsure', 0, 0], [$v, $w['net'], $w['taker']], 'no data');
    // an account without a password (a new computer) and one with a confirmed e-mail
    same(['unsure', true], [($r = verdict(report(['pass_set' => 0, 'email' => 1]), [place('83.1.2', 800, 2)]))[0], isset($r[1]['mail']) && !isset($r[1]['taker'])], 'without a password nobody took it');

    // the networks: the joins of the game and of AntiFake are not added up, one row a network
    $n = lost_networks([place('83.1.2', 100, 4, 7), place('83.1.2', 50, 2, 3, ['pc' => 'bb']), place('83.1.2', 400, 1, 9, $geo('Gdansk', 'Orange')), place('1.2.3', 9, 9)], '83.1.2', 'aa');
    same([['83.1.2', 10, 400, 1, true, true, 1, 'Gdansk'], ['1.2.3', 5, 9, 9, false, true, 0, null]], array_map(static fn(array $x): array => [$x['net'], $x['visits'], intdiv(NOW - $x['first'], DAY),
        intdiv(NOW - $x['last'], DAY), $x['mine'], $x['pc'], $x['pcs'], $x['geo']['city'] ?? null], $n), 'a row a network');
}

// a report the game wrote, with the details when they are given
function made(int $sid, int $pid, string $code, array $more = []): int
{
    $r = $more + ['server_id' => $sid, 'profile_id' => $pid, 'claim' => substr(hash('sha256', $code), 0, 16), 'code_hash' => hash('sha256', $code, true), 'created' => time() - 100, 'account_name' => 'Zenek',
        'nick' => 'Zenek2', 'net' => '83.1.2', 'computer' => hex2bin('aaaaaaaaaaaaaaaa'), 'pass_set' => time() - 20 * DAY, 'registered' => time() - 900 * DAY];
    q('INSERT INTO zs_web_account_reports (' . implode(', ', array_keys($r)) . ') VALUES (' . implode(', ', array_fill(0, count($r), '?')) . ')', array_values($r));
    return (int) db()->lastInsertId();
}

function page(callable $draw): string
{
    ob_start();
    $draw();
    return (string) ob_get_clean();
}

function test_player(): void
{
    require_once ZS_ROOT . '/pages/stolen.php';
    foreach (['pl', 'en'] as $lang) {
        $GLOBALS['ZS_LANG'] = $lang;
        $html = page('page_stolen');
        check(substr_count($html, '<li class="card">') === 3 && str_contains($html, 'name="code"') && !str_contains($html, 'name="story"') && !str_contains($html, 'lost_'), "$lang: three steps and the field of the code");
    }
    $id = made(1, 12, 'ABCDEFGH2345');
    same(null, lost_by_code('ABCDEFGH2346'), 'another code opens nothing');
    $_SESSION['lost'] = ['id' => $id, 'code' => hash('sha256', 'ABCDEFGH2345'), 'until' => time() + 60];
    $html = page('page_stolen');
    check(str_contains($html, 'Zenek') && str_contains($html, 'name="story"') && str_contains($html, '83.1.2.*') && str_contains($html, '203.0.113.*'), 'the report: the form with both networks');
    check(!str_contains($html, '203.0.113.5') && !str_contains($html, 'ABCDEFGH2345'), 'neither the whole address nor the code');
    foreach (LOST_WHY as $why) check(str_contains($html, 'value="' . $why . '"'), "the reason $why");

    // the form as it is sent
    $_POST = ['why' => 'taken', 'story' => "too\r\nshort", 'year' => '1990', 'month' => '13', 'last' => '2026-02-30', 'place' => " Gdańsk \t PL "];
    [$d, $error] = lost_details_post(time());
    same(['lost_need_story', 0, 0, '', 'Gdańsk PL'], [$error, $d['year'], $d['month'], $d['last'], $d['place']], 'too short; dates that are none are left out');
    $_POST = ['why' => 'x', 'story' => str_repeat('ż', 800), 'year' => '2019', 'month' => '5', 'last' => '2026-02-28'];
    same(['lost_need_why', 2019, 5, '2026-02-28'], [($p = lost_details_post(time()))[1], $p[0]['year'], $p[0]['month'], $p[0]['last']], 'a reason has to be chosen');
    $_POST['why'] = 'forgot';
    [$d, $error] = lost_details_post(time());
    same('', $error, '800 letters are not too many');
    check(lost_details_save(lost_by_id($id), ['story' => '<b>moje</b>'] + $d, time()), 'the details are taken');
    $r = lost_by_id($id);
    same(['forgot', 2019, '203.0.113'], [lost_details($r)['why'], lost_details($r)['year'], $r['web_net']], 'and kept with the network they came from');
    $told = static fn(): array => array_map('array_values', rows("SELECT server_id, admin, value FROM zs_climb_decisions WHERE action='accounttold'"));
    same([[1, 'website', '12:' . $r['claim']]], $told(), 'the game hears that somebody told more: it forgets a silent report');
    check(lost_details_save($r, ['story' => '<b>moje</b>'] + $d, time()) && count($told()) === 1, 'once, a change of them is the website’s own');
    $html = page('page_stolen');
    check(str_contains($html, '&lt;b&gt;moje') && !str_contains($html, '<b>moje') && str_contains($html, '<option selected>2019</option>'), 'they can be changed until the decision');

    // what was decided; a new code (/stolen again) ends the old one
    foreach (['giving' => 0, 'returned' => 0, 'rejected' => 0, 'closed' => 0] as $state => $_) {
        q('UPDATE zs_web_account_reports SET state=?, answer=? WHERE id=?', [$state, $state === 'rejected' ? 'Podaj <miasto>' : '', $id]);
        if ($state === 'giving') q("INSERT INTO zs_climb_decisions (server_id, run_id, action, value, created_at) VALUES (1, 0, 'accountback', ?, datetime('now'))", [lost_order($r)]);
        $html = page('page_stolen');
        check(!str_contains($html, 'name="story"') && str_contains($html, h(t('lost_state_' . $state))), "decided: $state");
        check($state !== 'rejected' || str_contains($html, 'Podaj &lt;miasto&gt;'), 'with the answer of the admin');
    }
    check(!lost_details_save(lost_by_id($id), $d, time()), 'nothing can be changed then');
    q('UPDATE zs_web_account_reports SET code_hash=UNHEX(?) WHERE id=?', [hash('sha256', 'ZZZZZZZZ2222'), $id]);
    same(null, lost_current(), 'the old code opens nothing any more');

    // a report nobody said more about ends after a week, one with details waits for the admins
    $old = made(1, 13, 'EEEEEEEE2222', ['created' => time() - LOST_SILENT_DAYS * DAY - 60]);
    $_SESSION['lost'] = ['id' => $old, 'code' => hash('sha256', 'EEEEEEEE2222'), 'until' => time() + 60];
    $html = page('page_stolen');
    check(str_contains($html, h(t('lost_state_closed'))) && !str_contains($html, 'name="story"') && !lost_details_save(lost_by_id($old), $d, time()) && count($told()) === 1, 'silent for a week: over');
    same([false, false], [lost_waits(1, 13, 0), lost_waits(1, 12, 0)], 'neither it nor a closed one holds a move of the account back');
    q('UPDATE zs_web_account_reports SET created=? WHERE id=?', [time() - LOST_SILENT_DAYS * DAY + 3600, $old]);
    $html = page('page_stolen');
    check(str_contains($html, h(t('lost_state_tell', community_date(time() + 3600)))) && str_contains($html, 'name="story"') && lost_waits(1, 13, 0), 'an hour before it says which day it ends');
    check(str_contains($html, '<a href="' . h(url(['s' => 1, 'p' => 'player', 'id' => 13])) . '">Zenek</a>') && !str_contains($html, '#13'), 'which account it is about: its page, no number');
    q('UPDATE zs_web_account_reports SET created=?, details=?, details_at=? WHERE id=?', [time() - 30 * DAY, '{}', time() - 29 * DAY, $old]);
    check(lost_waits(1, 13, 0) && !str_contains(page('page_stolen'), h(t('lost_state_closed'))), 'with details it waits on');

    // the network the account has been played from: a new password on it is its player's own (a move to Steam)
    foreach ([[12, '203.0.113', LOST_KNOWN_DAYS + 1, 5], [13, '203.0.113', LOST_KNOWN_DAYS - 1, 5], [14, '203.0.113', 90, 0], [15, '7.7.7', 90, 5]] as [$pid, $net, $days, $visits])
        q('INSERT INTO zs_account_places VALUES (1, ?, ?, ?, ?, ?, ?, 0, 0)', [$pid, $net, hex2bin('aaaaaaaaaaaaaaaa'), time() - $days * DAY, time(), $visits]);
    same([true, false, false, false, false], array_map(static fn(int $pid): bool => lost_place_known(1, $pid), [12, 13, 14, 15, 16]), 'for a week, let in, from there');
}

// names are free: the player of a report the game knows no account for chooses it on the website
function test_choice(): void
{
    require_once ZS_ROOT . '/pages/stolen.php';
    foreach (['playtime_sec', 'kills'] as $column) db()->exec("ALTER TABLE zs_players ADD COLUMN $column INTEGER NOT NULL DEFAULT 0");
    foreach ([[20, 'Major', 5, []], [21, 'Major', 50, ['weapons' => [['name' => 'Barrett']]]], [22, 'major', 1, []], [23, 'Thief', 90, ['names' => [['name' => 'Major'], ['name' => 'Thief']]]],
        [24, 'Major', 300, ['steam' => 'S700']], [25, 'Major Tom', 400, []], [26, 'Barrett', 2, ['names' => [['name' => 'Barrett']]]],
        [30, 'Major', 900, ['first_seen' => date('Y-m-d H:i:s', time() - 90 * DAY)]]] as [$pid, $name, $hours, $data])
        q('INSERT INTO zs_players (server_id, profile_id, name, site_steam, last_seen, playtime_sec, kills, data) VALUES (1, ?, ?, ?, ?, ?, 7, ?)',
            [$pid, $name, $data['steam'] ?? null, '2026-12-09 20:00:00', $hours * 3600, str_replace('":', '": ', (string) json_encode($data + ['names' => [['name' => $name]], 'climb_sec' => 0]))]);
    q('INSERT INTO zs_account_places VALUES (1, 22, ?, ?, ?, ?, 5, 0, 0)', ['83.1.2', hex2bin('bbbbbbbbbbbbbbbb'), time() - 90 * DAY, time() - 20 * DAY]);
    $id = made(1, -30, 'ABCDEFGH2345', ['account_name' => '', 'nick' => 'Major', 'pass_set' => 0, 'registered' => 0]);
    $r = lost_by_id($id);
    $ids = static fn(string $find): array => array_column(lost_candidates($r, $find), 'id');
    same([22, 21, 20, 23, 25], $ids('Major'), 'called so: the one from the network of the report, by the time played, one called so before, a longer name; none of Steam, not the one it was sent from');
    same([[23], [26], [21], [], []], [$ids('thief'), $ids('Barrett'), $ids('#21'), $ids('Nobody'), $ids('')], 'a weapon is no name of a player');
    same(['Major', ''], array_column(lost_candidates($r, 'Major'), 'was', 'id') ? [lost_candidates($r, 'Major')[3]['was'], lost_candidates($r, 'Major')[0]['was']] : [], 'the name it had before is said');

    page('page_stolen');   // the page of the code starts the session
    $_SESSION['lost'] = ['id' => $id, 'code' => hash('sha256', 'ABCDEFGH2345'), 'until' => time() + 60];
    foreach (['pl', 'en'] as $lang) {
        $GLOBALS['ZS_LANG'] = $lang;
        $html = page('page_stolen');
        check(substr_count($html, 'name="id" value="') === 5 && str_contains($html, 'value="Major"') && !str_contains($html, 'name="story"') && !preg_match('/\blost_[a-z]/', (string) preg_replace('/<[^>]*>/', ' ', $html))
            && str_contains($html, h(t('lost_no_account'))), "$lang: which account first, with the name the player had, no form yet");
    }
    $_GET['q'] = 'Nobody';
    check(str_contains(page('page_stolen'), h(t('lost_pick_none', 'Climb'))), 'a name nobody has');
    unset($_GET['q']);
    foreach ([30, 24, 999] as $pid) {
        $_POST = ['id' => (string) $pid];
        same(t('lost_pick_bad'), lost_pick(), "not #$pid: the one the report came from, one of Steam, none");
    }
    $_POST = ['why' => 'moved', 'story' => 'stary komputer'];
    same(t('lost_need_account'), lost_tell()[0], 'no details without an account');
    check(!lost_details_save($r, ['why' => 'moved'], time()), 'nor in any other way');

    // chosen in this browser: the form; the choice goes with the details
    $_SESSION['lost']['pick'] = 23;
    $html = page('page_stolen');
    check(str_contains($html, '>Thief</a>') && str_contains($html, 'name="story"') && str_contains($html, 'pick=1') && str_contains($html, 'name="mine"'), 'chosen: the form, the way to another one, and the older account of the player');
    check((int) lost_by_id($id)['profile_id'] === -30, 'the report does not know it before the details are sent');
    $told = static fn(): array => array_column(rows("SELECT value FROM zs_climb_decisions WHERE action='accounttold' ORDER BY id"), 'value');
    check(lost_details_save($r, ['why' => 'moved', 'story' => 'stary komputer'], time(), 23), 'sent');
    unset($_SESSION['lost']['pick']);
    $r = lost_by_id($id);
    same([23, 'Thief', 30, ['wait', '']], [(int) $r['profile_id'], $r['account_name'], lost_own($r), lost_choice($r)], 'the report is about it; the game has not looked at it yet');
    same(['23:' . $r['claim']], $told(), 'it is asked');
    page('page_stolen');
    same(1, count($told()), 'once');
    db()->exec("UPDATE zs_climb_decisions SET applied_at=datetime('now'), result='refused: other reports about this account wait already'");
    same(['no', t('op_why_lost_many')], lost_choice($r), 'refused, with the reason');
    $html = page('page_stolen');
    check(str_contains($html, h(t('lost_state_refused', t('op_why_lost_many')))) && str_contains($html, 'name="id" value="22"') && !str_contains($html, 'name="story"'), 'the player chooses again');

    // another one; the account they play on now is theirs too
    check(lost_details_save($r, ['mine' => 1] + lost_details($r), time(), 22), 'another one');
    $r = lost_by_id($id);
    same([22, 30, '22:' . $r['claim'] . ':own'], [(int) $r['profile_id'], lost_own($r), $told()[1]], 'the game hears of it, and that both belong together');
    db()->exec("UPDATE zs_climb_decisions SET created_at=datetime('now', '-3 hours') WHERE applied_at IS NULL");
    same(['open', 3], [lost_sync([$r])[0]['state'], count($told())], 'the game was off for hours: it is asked again');
    db()->exec("UPDATE zs_climb_decisions SET applied_at=datetime('now'), result='done: the report waits for an admin' WHERE applied_at IS NULL");
    same(['wait', ''], lost_choice($r), 'its facts are on their way');
    q('UPDATE zs_web_account_reports SET registered=1 WHERE id=?', [$id]);
    $r = lost_by_id($id);
    same([['ok', ''], 3], [lost_choice($r), count(lost_sync([$r])) + 2], 'the game knows it');
    same(3, count($told()), 'and is asked no more');
    check(!array_key_exists('since', array_column(lost_checks($r, ['year' => 2020, 'month' => 0, 'last' => '', 'ips' => '', 'nicks' => ''], [], [], ['open' => 0, 'many' => 0, 'given' => []], time()), 1, 0)), 'an account whose first day nobody knows is not compared');
    $GLOBALS['ZS_LANG'] = 'pl';
    $_GET['pick'] = '1';
    check(str_contains(page('page_stolen'), 'name="id" value="21"'), 'it can be changed until the decision');
    unset($_GET['pick']);
}

function test_panel(): void
{
    require_once ZS_ROOT . '/pages/admin.php';
    require_once ZS_ROOT . '/pages/account_reports.php';
    q("INSERT INTO zs_players (server_id, profile_id, name, data) VALUES (1, 12, 'Zenek', ?)", [json_encode(['names' => [['name' => 'Zenek'], ['name' => 'Stary']]])]);
    $told = json_encode(['why' => 'taken', 'story' => "Pierwsza linia\n<script>", 'nicks' => 'Stary', 'place' => 'Gdańsk', 'year' => 2019, 'month' => 0]);
    $a = made(1, 12, 'ABCDEFGH2345', ['details' => $told, 'details_at' => time() - 50, 'web_net' => '83.1.2']);
    $b = made(1, 12, 'BBBBBBBB2222', ['net' => '95.9.9', 'details' => $told, 'details_at' => time() - 40]);
    $c = made(2, 5, 'CCCCCCCC2222', ['account_name' => 'Cichy']);
    foreach ([['83.1.2', 800, 20, 300, 0], ['95.9.9', 20, 3, 40, 1]] as [$net, $first, $last, $visits, $refused])
        q('INSERT INTO zs_account_places VALUES (1, 12, ?, ?, ?, ?, ?, ?, 0)', [$net, hex2bin('aaaaaaaaaaaaaaaa'), time() - $first * DAY, time() - $last * DAY, $visits, $refused]);

    same([1 => 2], panel_queues()['lost'], 'the ones without details wait for the player');
    foreach (['pl', 'en'] as $lang) {
        $GLOBALS['ZS_LANG'] = $lang;
        $_GET = ['s' => '1', 'p' => 'admin', 'a' => 'lost'];
        $html = page('admin_account_reports');
        check(!preg_match('/\blost_[a-z]/', (string) preg_replace('/<[^>]*>/', ' ', $html)), "$lang: every word is there");
        check(substr_count($html, '<details class="card fold-card lost-card"') === 2 && str_contains($html, 'Cichy') && str_contains($html, '&lt;script&gt;') && !str_contains($html, '<script>'), "$lang: two reports and one without details");
        check(str_contains($html, h(t('lost_verdict_yes'))) && str_contains($html, '83.1.2.*') && !str_contains($html, 'aaaaaaaa') && str_contains($html, 'name="pass"'), "$lang: the comparison, no computer, the password asked again");
    }

    // an account the player chose on the website: no decision before the game has looked at it
    $e = made(1, -30, 'EEEEEEEE2222', ['account_name' => 'Major', 'registered' => 0, 'pass_set' => 0, 'net' => '91.6.7']);
    check(str_contains(page('admin_account_reports'), h(t('lost_no_account')) . ' (Major)'), 'without an account it waits for the player');
    check(lost_details_save(lost_by_id($e), ['why' => 'moved', 'story' => 'nowy komputer'], time(), 12), 'the account of the others');
    $html = page('admin_account_reports');
    same([2, 1], [substr_count($html, 'name="pass"'), substr_count($html, h(t('lost_choice_wait')))], 'nothing to give back yet');
    db()->exec("UPDATE zs_climb_decisions SET applied_at=datetime('now'), result='refused: the account belongs to Steam'");
    $html = page('admin_account_reports');
    check(str_contains($html, h(t('lost_choice_no', t('op_why_lost_steam')))) && substr_count($html, 'name="pass"') === 2, 'refused by the game');
    q('DELETE FROM zs_web_account_reports WHERE id=?', [$e]);
    q('DELETE FROM zs_climb_decisions');

    // turned down: the player reads why, the game forgets the report
    check(lost_decide(lost_by_id($b), false, 'nie ta sieć', 'web:root', time()), 'turned down');
    check(!lost_decide(lost_by_id($b), true, '', 'web:root', time()), 'one decision a report');
    same(['rejected', 'nie ta sieć'], [lost_by_id($b)['state'], lost_by_id($b)['answer']], 'with the words for the player');
    // given back: the game refuses once, then does it; the other reports about the account end with it
    $d = made(1, 12, 'DDDDDDDD2222', ['net' => '7.7.7']);
    check(lost_decide(lost_by_id($a), true, '', 'web:root', time()), 'given back');
    same([['accountkeep', '12:' . lost_by_id($b)['claim']], ['accountback', '12:' . lost_by_id($a)['claim']]], array_map('array_values', rows('SELECT action, value FROM zs_climb_decisions WHERE run_id=0 ORDER BY id')), 'the orders for the game');
    db()->exec("UPDATE zs_climb_decisions SET created_at=datetime('now')");
    same('giving', lost_sync([lost_by_id($a)])[0]['state'], 'the game has not answered yet');
    same(null, server_op_open(1), 'it holds no other operation back');
    db()->exec("UPDATE zs_climb_decisions SET applied_at=datetime('now'), result='refused: the game does not know this report any more'");
    $r = lost_sync([lost_by_id($a)])[0];
    same(['open', t('op_why_lost_gone')], [$r['state'], lost_by_id($a)['answer']], 'refused: it waits again, with the reason');
    check(lost_decide($r, true, '', 'web:root', time()), 'once more');
    db()->exec("UPDATE zs_climb_decisions SET created_at=datetime('now'), applied_at=datetime('now'), result='done: the account #12 Zenek was given back'");
    lost_sync([lost_by_id($a)]);
    same(['returned', 'closed', 'rejected', 'open'], array_map(static fn(int $id): string => lost_by_id($id)['state'], [$a, $d, $b, $c]), 'done: the others about it are closed');
    same([['83.1.2', (int) lost_by_id($a)['decided']]], lost_others(lost_by_id($b))['given'], 'a later report shows whom it was given back to');
    foreach (['returned', 'rejected'] as $state) {
        $_GET['state'] = $state;
        $html = page('admin_account_reports');
        check(substr_count($html, 'lost-card"') === 1 && !str_contains($html, 'name="pass"'), "the list of the $state");
    }
    same(['#12'], array_values(array_unique(array_map(static fn(array $d): string => (string) preg_replace('/^\D*(\d+)$/', '#$1', server_op_target($d)), server_op_rows(1)))), 'the list of the operations names the account');
}
