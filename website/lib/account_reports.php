<?php
// An account of the game somebody lost: taken over by another person, or its password is gone (/stolen in the game). The game
// writes the row of the report (zs_web_account_reports: the account, the network and a part of a hash of the ID of the
// computer it came from) and tells the player a code. With that code, without a sign-in, the player chooses the account where
// the game does not know which one is meant - names are free, many accounts may have one - and says on the website
// what only the owner can know (pages/stolen.php). The panel puts it beside what the server knows (pages/account_reports.php):
// the networks the account was played from before and after its password was set (zs_account_places, written by the
// game since 7.26.0), its dates and names, and the addresses AntiFake keeps where the panel reads it. An admin decides,
// the game carries it out (zs_climb_decisions: accountback, accountkeep) and the code becomes the password. A report whose
// player never said more ends after LOST_SILENT_DAYS, here and in the game; the first words sent tell the game to keep it
// (accounttold).
declare(strict_types=1);

const LOST_WHY = ['taken', 'forgot', 'moved', 'other'];
// the short fields of the form and the longest text of each
const LOST_FIELDS = ['place' => 120, 'isp' => 80, 'ips' => 300, 'nicks' => 200, 'friends' => 200, 'contact' => 120];
const LOST_STORY_MIN = 10;
const LOST_STORY_MAX = 800;
const LOST_FIRST_YEAR = 2009;
const LOST_SESSION = 7200;          // the code opens the report for two hours
const LOST_NEW = 86400;             // a network first seen within a day before the password belongs to whoever set it
const LOST_IDLE_DAYS = 14;          // nobody plays on it for so long: whoever took it does not use it
const LOST_SILENT_DAYS = 7;         // as CLAIM_SILENT_DAYS of the library (zs_identity)
const LOST_KNOWN_DAYS = 7;          // an account is played from a network for so long: its password may be new (lost_place_known)
const LOST_TABS = ['open', 'returned', 'rejected'];
const LOST_FOUND = 20;              // accounts a page of the search for the lost one
const LOST_FOUND_READ = 400;        // ... the most it reads
const LOST_OWN_NEW = 7 * 86400;     // as OWN_DAYS of the library: an account so young at the report goes along by itself
const LOST_NO_STEAM = "(site_steam IS NULL OR site_steam IN ('', '0', 'S0'))";

function lost_ready(): bool
{
    return has_table('zs_web_account_reports') && has_table('zs_climb_decisions');
}

// the code as the game told it ('' when it cannot be one): the player's spaces, dashes and small letters do not matter
function lost_code(string $typed): string
{
    $code = strtoupper((string) preg_replace('/[\s-]+/', '', $typed));
    return preg_match('/^[A-HJ-NP-Z2-9]{12}$/D', $code) ? $code : '';
}

function lost_by_code(string $code): ?array
{
    return row('SELECT * FROM zs_web_account_reports WHERE code_hash=UNHEX(?)', [hash('sha256', $code)]);
}

function lost_by_id(int $id): ?array
{
    return row('SELECT * FROM zs_web_account_reports WHERE id=?', [$id]);
}

// ---------------- networks ----------------

// the network of an address as the game keeps it (IpPrefix of the library): three numbers of an IPv4 address, four groups of
// an IPv6 one; '' for what is no address
function lost_net(string $address): string
{
    $bin = @inet_pton(trim($address));
    if ($bin === false) return '';
    if (strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") $bin = substr($bin, 12);
    if (strlen($bin) === 4) return implode('.', array_slice(explode('.', (string) inet_ntop($bin)), 0, 3));
    return implode(':', array_map(static fn(string $part): string => dechex((int) hexdec(bin2hex($part))), str_split(substr($bin, 0, 8), 2)));
}

function lost_net_text(string $net): string
{
    return $net === '' ? '–' : $net . (str_contains($net, ':') ? '::*' : '.*');
}

// A network of an account in the words of the panel. One only AntiFake knows shows as AntiFake's own pages show an address without
// the full view: its first two numbers.
function lost_net_shown(array $n): string
{
    if ($n['game'] || $n['mine']) return lost_net_text($n['net']);
    return str_contains($n['net'], ':') ? '*' : implode('.', array_slice(explode('.', $n['net']), 0, 2)) . '.*.*';
}

// The networks of the addresses a player typed: whole ones (83.12.34.56) and networks (83.12.34, 83.12.34.*). The addresses
// of a home network (192.168.x.x) say nothing and are left out.
function lost_nets_in(string $text): array
{
    $out = [];
    foreach (preg_split('/[\s,;]+/', $text) ?: [] as $word) {
        $word = trim($word, '()[].');
        if (preg_match('/^(\d{1,3}\.\d{1,3}\.\d{1,3})(?:\.(?:\d{1,3}|\*|x+))?$/Di', $word, $m)) {
            if (filter_var($m[1] . '.1', FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) $out[] = $m[1];
        } elseif (str_contains($word, ':') && ($net = lost_net($word)) !== '') $out[] = $net;
    }
    return array_values(array_unique($out));
}

// ---------------- what the player tells ----------------

// The form as it was sent: [what the player tells, why it cannot go ('' when it can)]
function lost_details_post(int $now): array
{
    $why = post_str('why', 8);
    $d = ['why' => in_array($why, LOST_WHY, true) ? $why : ''];
    foreach (LOST_FIELDS as $k => $max) $d[$k] = trim((string) preg_replace('/\s+/u', ' ', post_str($k, $max)));
    $year = (int) post_str('year', 4);
    $month = (int) post_str('month', 2);
    $d['year'] = $year >= LOST_FIRST_YEAR && $year <= (int) date('Y', $now) ? $year : 0;
    $d['month'] = $d['year'] > 0 && $month >= 1 && $month <= 12 ? $month : 0;
    $last = post_str('last', 10);
    $d['last'] = preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $last, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
        && $last <= date('Y-m-d', $now + 86400) ? $last : '';
    // a line break counts for one character, as the field in the browser counts it
    $d['story'] = trim(str_replace(["\r\n", "\r"], "\n", post_str('story', 2 * LOST_STORY_MAX)));
    $length = mb_strlen($d['story']);
    return [$d, $d['why'] === '' ? 'lost_need_why' : ($length < LOST_STORY_MIN || $length > LOST_STORY_MAX ? 'lost_need_story' : '')];
}

function lost_details(array $r): array
{
    $d = json_decode((string) ($r['details'] ?? ''), true);
    return is_array($d) ? array_map(static fn($v) => is_int($v) ? $v : (is_string($v) ? $v : ''), $d) : [];
}

// an open report whose player got the code and never said more: over after LOST_SILENT_DAYS
function lost_silent_over(array $r, int $now): bool
{
    return $r['state'] === 'open' && $r['details'] === null && (int) $r['created'] < $now - LOST_SILENT_DAYS * 86400;
}

// What the player told is kept, with the account they chose ($pick, 0 = the one the report has). The game hears of the first
// words and of every other choice (accounttold): it forgets a silent report, and it says whether the account can be the one.
function lost_details_save(array $r, array $d, int $now, int $pick = 0): bool
{
    $other = $pick > 0 && $pick !== (int) $r['profile_id'];
    if (!$other && (int) $r['profile_id'] <= 0) return false;
    if (($own = lost_own($r)) > 0) $d['own'] = $own;
    $set = ['details' => json_encode($d, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'details_at' => $now, 'web_net' => mb_substr(lost_net(client_network()), 0, 48)];
    // what the server knows of the account comes from the game; registered=0 says that it has not looked at it yet
    if ($other) $set += ['profile_id' => $pick, 'account_name' => mb_substr((string) (lost_account((int) $r['server_id'], $pick)['name'] ?? ''), 0, 64),
        'known' => 0, 'pass_set' => 0, 'registered' => 0, 'last_played' => 0, 'played' => 0, 'email' => 0, 'answer' => ''];
    db()->beginTransaction();
    try {
        $st = q('UPDATE zs_web_account_reports SET ' . implode('=?, ', array_keys($set)) . "=? WHERE id=? AND state='open' AND (details IS NOT NULL OR created>=?)",
            [...array_values($set), (int) $r['id'], $now - LOST_SILENT_DAYS * 86400]);
        if ($st->rowCount() < 1) {
            db()->rollBack();
            return false;
        }
        if ($r['details'] === null || $other || (int) ($d['mine'] ?? 0) !== (int) (lost_details($r)['mine'] ?? 0)) lost_tell_game($set + $r);
        db()->commit();
        return true;
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
}

// ---------------- which account ----------------

// The account the report was sent from while the game did not know the lost one (its row has that number below zero until the
// player chooses): on a new computer a new one, often of the same name. 0 = the game knew the account.
function lost_own(array $r): int
{
    $pid = (int) $r['profile_id'];
    return $pid < 0 ? -$pid : (int) (lost_details($r)['own'] ?? 0);
}

function lost_account(int $sid, int $pid): ?array
{
    if ($pid <= 0 || !has_table('zs_players')) return null;
    $data = has_column('zs_players', 'data');
    $p = row('SELECT * FROM zs_players WHERE server_id=? AND profile_id=?', [$sid, $pid]);
    if ($p === null) return null;
    $d = $data ? json_decode((string) $p['data'], true) : [];
    return ['id' => $pid, 'name' => (string) $p['name'], 'steam' => !in_array((string) ($p['site_steam'] ?? ''), ['', '0', 'S0'], true), 'pass' => !empty($d['registered']),
        'since' => (int) strtotime((string) ($d['first_seen'] ?? '')), 'time' => max((int) ($p['playtime_sec'] ?? 0), (int) ($d['climb_sec'] ?? 0))];
}

// an account of the reporter from long before the report joins the lost one only when they say so ([its name, its time]; null:
// there is nothing to ask)
function lost_own_older(array $r): ?array
{
    $own = lost_account((int) $r['server_id'], lost_own($r));
    return $own === null || $own['steam'] || $own['pass'] || $own['since'] <= 0 || $own['since'] > (int) $r['created'] - LOST_OWN_NEW ? null : $own;
}

// The accounts of a server that may be the lost one, for its player to choose from: without Steam, not the one the report came
// from. $find: the beginning of a name, also of one played under before - whoever took the account plays under their own - or
// a part of the name of now, or a number. First those called exactly so, among them the ones played from the network or the
// computer of the report, then by the time played.
function lost_candidates(array $r, string $find): array
{
    if ($find === '' || !has_table('zs_players')) return [];
    $sid = (int) $r['server_id'];
    $data = has_column('zs_players', 'data');
    $number = preg_match('/^#?(\d{1,9})$/D', $find, $m) ? (int) $m[1] : 0;
    $where = 'name LIKE ? OR profile_id=?';
    $args = [$sid, lost_own($r), like($find), $number];
    if ($data) {
        // as JsonStr of the library writes a name
        $where .= ' OR data LIKE ?';
        $args[] = like('"name": "' . substr((string) json_encode($find, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE), 1, -1));
    }
    $near = has_table('zs_account_places') ? array_flip(array_map('intval', array_column(rows('SELECT DISTINCT profile_id FROM zs_account_places
        WHERE server_id=? AND (net=? OR computer=?) AND visits>0', [$sid, (string) $r['net'], (string) $r['computer']]), 'profile_id'))) : [];
    $lower = static fn(string $s): string => mb_strtolower($s, 'UTF-8');
    $want = $lower($find);
    $kills = has_column('zs_players', 'kills') ? 'kills' : '0 AS kills';
    $time = has_column('zs_players', 'playtime_sec') ? 'playtime_sec' : '0 AS playtime_sec';
    $names = $data ? "JSON_EXTRACT(data,'$.names') AS names, JSON_EXTRACT(data,'$.climb_sec') AS climb_sec" : "'' AS names, 0 AS climb_sec";
    $out = [];
    foreach (rows("SELECT profile_id, name, last_seen, $kills, $time, $names FROM zs_players WHERE server_id=? AND profile_id<>? AND " . LOST_NO_STEAM . " AND ($where)
        ORDER BY (name=?) DESC, playtime_sec DESC LIMIT " . LOST_FOUND_READ, [...$args, $find]) as $p) {
        $name = $lower((string) $p['name']);
        $was = '';
        $fit = $name === $want || $number === (int) $p['profile_id'] ? 4 : (str_contains($name, $want) ? 2 : 0);
        // the words of the data are not only names of the player: what fits is looked at again
        if ($fit < 4) foreach ((array) json_decode((string) $p['names'], true) as $x) {
            $old = is_array($x) && is_string($x['name'] ?? null) ? $x['name'] : '';
            $k = $lower($old) === $want ? 3 : (str_starts_with($lower($old), $want) ? 1 : 0);
            if ($old !== '' && $k > $fit) [$fit, $was] = [$k, $old];
        }
        if ($fit === 0) continue;
        $out[] = ['id' => (int) $p['profile_id'], 'name' => (string) $p['name'], 'was' => $was, 'seen' => (string) $p['last_seen'], 'kills' => (int) $p['kills'],
            'time' => max((int) $p['playtime_sec'], (int) $p['climb_sec']), 'fit' => $fit, 'near' => isset($near[(int) $p['profile_id']])];
    }
    usort($out, static fn(array $a, array $b): int => [$b['fit'] >= 3, $b['near'], $b['fit'], $b['time'], $b['seen'], $b['id']] <=> [$a['fit'] >= 3, $a['near'], $a['fit'], $a['time'], $a['seen'], $a['id']]);
    return $out;
}

// The order that tells the game which account the report is about; ':own' - the account it came from is the player's too
function lost_told_order(array $r): string
{
    return lost_order($r) . ((int) (lost_details($r)['mine'] ?? 0) === 1 ? ':own' : '');
}

function lost_tell_game(array $r): void
{
    q('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin, map_name, value) VALUES (?, 0, ?, NULL, ?, NULL, ?)',
        [(int) $r['server_id'], 'accounttold', 'website', lost_told_order($r)]);
}

// Can the account the player chose on the website be the lost one? The game looks at it when it takes the order (accounttold)
// and writes into the row what it knows of it. ['ok', ''], ['wait', ''] or ['no', why].
function lost_choice(array $r): array
{
    if ($r['state'] !== 'open' || $r['details'] === null || (int) $r['profile_id'] <= 0 || (int) $r['registered'] > 0) return ['ok', ''];
    [$d, $a] = lost_answer($r, 'accounttold', lost_told_order($r));
    if ($d === null || $a['open']) return ['wait', ''];
    // the facts follow the answer at once; a database that does not take them holds no decision back
    if ($a['state'] === 'done') return [server_op_since($d, 'applied_at') > 120 ? 'ok' : 'wait', ''];
    return ['no', $a['detail'] !== '' ? $a['detail'] : $a['text']];
}

// ---------------- the decision ----------------

function lost_order(array $r): string
{
    return (int) $r['profile_id'] . ':' . $r['claim'];
}

// the last order of this kind for the game about a report, and its answer: [the row or null, admin_op_answer()]
function lost_answer(array $r, string $action, string $value): array
{
    $d = row("SELECT action, result, created_at, applied_at, " . server_op_ages_sql() . " FROM zs_climb_decisions WHERE server_id=? AND run_id=0
        AND action=? AND value=? ORDER BY id DESC LIMIT 1", [(int) $r['server_id'], $action, $value]);
    return [$d, $d === null ? ['state' => 'unknown', 'open' => false, 'detail' => '', 'text' => ''] : admin_op_answer($d)];
}

// The answers of the game to what was decided: a report it gave back ends (and the others about that account with it), one it
// refused or never took waits again, with the reason. Returns the reports as they are now.
function lost_sync(array $reports): array
{
    foreach ($reports as &$r) {
        // the game was off for longer than an order waits, or the player got a new code meanwhile: it is told again
        if ($r['state'] === 'open' && $r['details'] !== null && (int) $r['profile_id'] > 0) {
            [$d, $a] = lost_answer($r, 'accounttold', lost_told_order($r));
            if ($d === null || in_array($a['state'], ['expired', 'unknown'], true)) lost_tell_game($r);
        }
        if ($r['state'] !== 'giving') continue;
        [, $a] = lost_answer($r, 'accountback', lost_order($r));
        if ($a['open']) continue;
        if ($a['state'] === 'done') {
            $r['state'] = 'returned';
            q("UPDATE zs_web_account_reports SET state='returned', answer='' WHERE id=? AND state='giving'", [(int) $r['id']]);
            q("UPDATE zs_web_account_reports SET state='closed' WHERE server_id=? AND profile_id=? AND state='open' AND created<=?",
                [(int) $r['server_id'], (int) $r['profile_id'], (int) $r['decided']]);
        } else {
            $r['state'] = 'open';
            $r['answer'] = mb_substr($a['detail'] !== '' ? $a['detail'] : $a['text'], 0, 500);
            q("UPDATE zs_web_account_reports SET state='open', answer=? WHERE id=? AND state='giving'", [$r['answer'], (int) $r['id']]);
        }
    }
    unset($r);
    return $reports;
}

// An admin's decision: the state of the report first (two admins at once: one of them decides), then the order for the game
function lost_decide(array $r, bool $give, string $note, string $admin, int $now): bool
{
    db()->beginTransaction();
    try {
        $st = q("UPDATE zs_web_account_reports SET state=?, decided=?, decided_by=?, answer=? WHERE id=? AND state='open'",
            [$give ? 'giving' : 'rejected', $now, $admin, $give ? '' : $note, (int) $r['id']]);
        if ($st->rowCount() < 1) {
            db()->rollBack();
            return false;
        }
        q('INSERT INTO zs_climb_decisions (server_id, run_id, action, reason, admin, map_name, value) VALUES (?, 0, ?, NULL, ?, NULL, ?)',
            [(int) $r['server_id'], $give ? 'accountback' : 'accountkeep', $admin, lost_order($r)]);
        db()->commit();
        return true;
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
}

// ---------------- an account on its way to Steam (lib/profile_links.php) ----------------

// Somebody says that this account is theirs and no admin decided yet. $aid: the account of the website, its password is one for
// its profiles on every server.
function lost_waits(int $sid, int $pid, int $aid): bool
{
    if (!lost_ready()) return false;
    $open = "(state='giving' OR (state='open' AND (details IS NOT NULL OR created>=" . (time() - LOST_SILENT_DAYS * 86400) . ')))';
    if (val("SELECT 1 FROM zs_web_account_reports WHERE server_id=? AND profile_id=? AND $open LIMIT 1", [$sid, $pid])) return true;
    return $aid > 0 && has_table('zs_web_login_directory') && (bool) val("SELECT 1 FROM zs_web_login_directory d JOIN zs_web_account_reports r
        ON r.server_id=d.server_id AND r.profile_id=d.profile_id WHERE d.account_id=? AND $open LIMIT 1", [$aid]);
}

// the account has been played from the network of whoever asks now for LOST_KNOWN_DAYS: a new password on it is their own
function lost_place_known(int $sid, int $pid): bool
{
    $net = lost_net(client_network());
    return $net !== '' && has_table('zs_account_places') && (bool) val('SELECT 1 FROM zs_account_places WHERE server_id=? AND profile_id=? AND net=?
        AND visits>0 AND first_seen<? LIMIT 1', [$sid, $pid, $net, time() - LOST_KNOWN_DAYS * 86400]);
}

// ---------------- what the server knows ----------------

// The places an account was played from, as the game wrote them: a network with a computer a row, the first and the last join
// let in, the joins the password stopped and the last of those ('tried')
function lost_places(int $sid, int $pid): array
{
    if (!has_table('zs_account_places')) return [];
    return array_map(static fn(array $p): array => ['net' => (string) $p['net'], 'pc' => strtolower((string) $p['pc']), 'first' => (int) $p['first_seen'],
        'last' => (int) $p['last_seen'], 'visits' => (int) $p['visits'], 'refused' => (int) $p['refused'], 'tried' => (int) $p['last_refused'], 'geo' => null, 'af' => false],
        rows('SELECT net, HEX(computer) AS pc, first_seen, last_seen, visits, refused, last_refused FROM zs_account_places WHERE server_id=? AND profile_id=?
            ORDER BY last_seen DESC LIMIT 300', [$sid, $pid]));
}

// The addresses AntiFake keeps for the computers the account was played on (from long before 7.26.0), with the country, the town
// and the provider; null while the panel does not read AntiFake. The computers meet by the same part of the hash of their ID the
// game writes, never by a name, which may be anybody's. Admins only (af_guard).
function lost_antifake(array $r, array $places): ?array
{
    if ((string) cfg('antifake_file', '') === '') return null;
    require_once __DIR__ . '/antifake_query.php';
    require_once __DIR__ . '/countries.php';
    try {
        if (empty(af_state()['features']['read'])) return null;
        $computers = array_column(array_filter($places, static fn(array $p): bool => $p['visits'] > 0), 'pc');
        if ((int) $r['known'] & 1) $computers[] = bin2hex((string) $r['computer']);
        $computers = array_values(array_unique($computers));
        if (!$computers) return [];
        $shift = time() - af_game_now();
        $out = [];
        foreach (afq_rows('SELECT DISTINCT account_id FROM afx_entries WHERE kind = ' . AF_KIND_COMPUTER . ' AND LEFT(LOWER(SHA2(UPPER(value), 256)), 16) IN (' . afq_in($computers)
            . ') ORDER BY account_id LIMIT 10', $computers) as $a) {
            foreach (af_account_entries((int) $a['account_id'], AF_KIND_ADDRESS) as $e) {
                $net = lost_net((string) $e['value']);
                $first = af_unix((string) $e['first_used']);
                $last = af_unix((string) $e['last_used']);
                if ($net === '' || $last === null) continue;
                $g = $e['geo'];
                $out[] = ['net' => $net, 'pc' => '', 'first' => ($first ?? $last) + $shift, 'last' => $last + $shift, 'visits' => max(1, (int) $e['logins']),
                    'refused' => 0, 'tried' => 0, 'af' => true, 'geo' => $g === null ? null : ['cc' => strtoupper((string) $g['country_code']), 'city' => (string) $g['city'],
                        'isp' => (string) $g['isp'], 'proxy' => (int) $g['proxy'] || (int) $g['hosting']]];
            }
        }
        return $out;
    } catch (Throwable $e) {
        error_log('ZitroStats website: AntiFake for a report of an account: ' . $e->getMessage());
        return null;
    }
}

// One row a network: first and last seen, the joins let in and the ones the password stopped, when the account was played from it
// last ('played': by the game; AntiFake sees every join on the server, also one the password stopped - 'seen'), whether it is
// the reporter's network ('mine') and computer ('pc'), the number of the other computers there and where it is
function lost_networks(array $places, string $net, string $computer): array
{
    $out = [];
    foreach ($places as $p) {
        $n = &$out[$p['net']];
        $n ??= ['net' => $p['net'], 'first' => $p['first'], 'last' => 0, 'visits' => 0, 'refused' => 0, 'played' => 0, 'seen' => 0, 'mine' => $p['net'] === $net,
            'game' => false, 'pc' => false, 'pcs' => [], 'geo' => null, 'geo_at' => 0, 'af' => 0];
        $n['first'] = min($n['first'], $p['first']);
        $n['last'] = max($n['last'], $p['last'], $p['tried']);
        // both the game and AntiFake count the joins since 7.26.0: the greater number, not the sum
        if ($p['af']) {
            $n['af'] += $p['visits'];
            $n['seen'] = max($n['seen'], $p['last']);
        } else {
            $n['game'] = true;
            $n['visits'] += $p['visits'];
            $n['refused'] += $p['refused'];
            if ($p['visits'] > 0) $n['played'] = max($n['played'], $p['last']);
        }
        if ($p['pc'] !== '' && $p['pc'] === $computer) $n['pc'] = true;
        elseif ($p['pc'] !== '') $n['pcs'][$p['pc']] = true;
        if ($p['geo'] !== null && $p['last'] >= $n['geo_at']) [$n['geo'], $n['geo_at']] = [$p['geo'], $p['last']];
        unset($n);
    }
    foreach ($out as &$n) {
        $n['visits'] = max($n['visits'], $n['af']);
        $n['pcs'] = count($n['pcs']);
    }
    unset($n);
    usort($out, static fn(array $a, array $b): int => $b['last'] <=> $a['last']);
    return $out;
}

// does a place or a provider the player typed name one of a network (the words of three letters and more, the country in
// Polish and English)
function lost_place_match(string $typed, ?array $geo, string $what): bool
{
    if ($geo === null || trim($typed) === '') return false;
    $fold = static fn(string $s): string => ' ' . trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower(strtr(mb_strtolower($s, 'UTF-8'),
        ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ż' => 'z', 'ź' => 'z', 'ü' => 'u', 'ö' => 'o', 'ä' => 'a',
            'é' => 'e', 'è' => 'e', 'á' => 'a', 'í' => 'i', 'š' => 's', 'č' => 'c', 'ř' => 'r', 'ž' => 'z', 'ý' => 'y', 'ě' => 'e', 'ů' => 'u', 'ú' => 'u'])))) . ' ';
    $typed = $fold($typed);
    if ($what === 'isp') {
        foreach (explode(' ', trim($fold($geo['isp']))) as $word) {
            if (strlen($word) >= 3 && !in_array($word, ['net', 'the', 'and', 'sp', 'zoo', 'ltd', 'inc', 'llc', 'internet', 'telecom', 'telekom', 'network', 'networks',
                'group', 'polska', 'services', 'company', 'communications'], true) && str_contains($typed, ' ' . $word)) return true;
        }
        return false;
    }
    $names = [$geo['city']];
    if ($geo['cc'] !== '') array_push($names, country_name($geo['cc'], 'pl'), country_name($geo['cc'], 'en'));
    foreach ($names as $name) if (strlen(trim($fold($name))) >= 3 && str_contains($typed, $fold($name))) return true;
    return false;
}

function lost_geo_text(?array $geo): string
{
    return $geo === null ? '' : implode(' · ', array_filter([$geo['cc'] === '' ? '' : country_name($geo['cc']), $geo['city'], $geo['isp']], 'strlen'));
}

// What speaks for the player and what against: [[its key, its weight (above 0 for, below 0 against, 0 says nothing), its words]].
// $r: the row of the report, $d: what the player told, $nets: lost_networks(), $names: the names of the account,
// $others: ['open' => reports about the account from elsewhere that wait, 'many' => reports of this network about other
// accounts, 'given' => [[the network the account was given back to, when], ...]].
function lost_checks(array $r, array $d, array $nets, array $names, array $others, int $now): array
{
    $day = static fn(int $t): string => $t > 0 ? date('Y-m-d', $t) : '–';
    $days = static fn(int $from): int => max(0, intdiv($now - $from, 86400));
    $list = static fn(array $of): string => implode(', ', array_map(static fn(array $n): string => lost_net_shown($n)
        . (($g = lost_geo_text($n['geo'])) !== '' ? ' (' . $g . ')' : ''), array_slice($of, 0, 4)));
    $out = [];
    $set = (int) $r['pass_set'];
    $edge = ($set > 0 ? $set : (int) $r['created']) - LOST_NEW;
    $old = array_filter($nets, static fn(array $n): bool => $n['visits'] > 0 && $n['first'] < $edge);
    $since = $set > 0 ? array_filter($nets, static fn(array $n): bool => max($n['played'], $n['mine'] ? 0 : $n['seen']) > $set) : [];
    $here = current(array_filter($nets, static fn(array $n): bool => $n['mine'])) ?: null;
    $geo = $here['geo'] ?? null;

    // the network the player asked from: the only thing nobody can forge on the way into the game
    if ($here !== null && $here['visits'] > 0 && $here['first'] < $edge) $out[] = ['net', 2, t('lost_c_net_yes', lost_net_text($r['net']), $day($here['first']))];
    elseif (!$old) $out[] = ['net', 0, t('lost_c_net_none')];
    else {
        $near = $geo === null ? [] : array_filter($old, static fn(array $n): bool => $n['geo'] !== null && $n['geo']['isp'] !== '' && $n['geo']['isp'] === $geo['isp']
            && $n['geo']['cc'] === $geo['cc'] && $n['geo']['city'] === $geo['city']);
        $out[] = $near ? ['net', 1, t('lost_c_net_near', lost_net_text($r['net']), $list($near))]
            : ['net', -1, t('lost_c_net_no', lost_net_text($r['net']), $list($old))];
    }
    // the computer: its ID can be copied
    $pc = (int) $r['known'] & 1 || array_filter($nets, static fn(array $n): bool => $n['pc'] && $n['visits'] > 0 && $n['first'] < $edge);
    $out[] = $pc ? ['pc', 1, t('lost_c_pc_yes')] : ['pc', 0, t('lost_c_pc_no')];

    // who plays on it since the password was set
    if ($set > 0) {
        $known = array_filter($since, static fn(array $n): bool => !$n['mine'] && $n['first'] < $edge);
        $new = array_filter($since, static fn(array $n): bool => !$n['mine'] && $n['first'] >= $edge);
        if ($known) $out[] = ['taker', -2, t('lost_c_taker_old', $list($known))];
        elseif ($new && $old) $out[] = ['taker', 2, t('lost_c_taker_new', $list($new))];
        elseif ($new) $out[] = ['taker', 0, t('lost_c_taker_only', $list($new))];
        elseif (!$since && (int) $r['last_played'] > $set + 43200) $out[] = ['taker', 0, t('lost_c_taker_hidden', $day((int) $r['last_played']))];
        elseif (!$since) $out[] = ['taker', $days($set) >= LOST_IDLE_DAYS ? 1 : 0, t('lost_c_taker_none', $days($set))];
        // the password was known on the reporter's network too
        if ($here !== null && $here['played'] > $set + LOST_NEW) $out[] = ['own', 1, t('lost_c_own', $day($here['played']))];
        if ($since) {
            $quiet = $days(max(array_map(static fn(array $n): int => max($n['played'], $n['mine'] ? 0 : $n['seen']), $since)));
            if ($quiet >= LOST_IDLE_DAYS) $out[] = ['idle', 1, t('lost_c_idle', $quiet)];
        }
    }
    if ($here !== null && $here['refused'] > 0) $out[] = ['refused', 0, t('lost_c_refused', $here['refused'])];
    // given back before: to this network, or to somebody else, who then is the owner
    foreach (array_slice($others['given'], 0, 1) as [$to, $at]) {
        $out[] = $to === $r['net'] ? ['given', 0, t('lost_c_given_same', $day($at))] : ['given', -3, t('lost_c_given_other', $day($at), lost_net_text($to))];
    }

    // what the player told against what is known
    if ((int) ($d['year'] ?? 0) > 0 && (int) $r['registered'] > 1) {
        $told = (int) $d['year'] * 12 + ((int) $d['month'] > 0 ? (int) $d['month'] - 1 : 6);
        $made = (int) date('Y', (int) $r['registered']) * 12 + (int) date('n', (int) $r['registered']) - 1;
        $said = $d['year'] . ((int) $d['month'] > 0 ? sprintf('-%02d', (int) $d['month']) : '');
        $off = (int) $d['month'] > 0 ? abs($told - $made) : ((int) $d['year'] === (int) date('Y', (int) $r['registered']) ? 0 : abs($told - $made));
        $out[] = $off <= 3 ? ['since', 0, t('lost_c_since_yes', $said, $day((int) $r['registered']))]
            : ['since', $off > 12 ? -1 : 0, t('lost_c_since_no', $said, $day((int) $r['registered']))];
    }
    if (($d['last'] ?? '') !== '') {
        // the last join from the player's own network the account let in, else the last one of the networks from before the password
        $own = $here !== null && $here['played'] > 0 ? $here['played'] : max([0, ...array_map(static fn(array $n): int => $set > 0 ? min($n['played'], $set) : $n['played'], $old)]);
        if ($own > 0) {
            $off = abs(intdiv((int) strtotime($d['last'] . ' 12:00') - $own, 86400));
            $out[] = $off <= 7 ? ['last', 1, t('lost_c_last_yes', $d['last'], $day($own))] : ['last', $off > 60 ? -1 : 0, t('lost_c_last_no', $d['last'], $day($own))];
        }
    }
    $typed = array_diff(lost_nets_in((string) ($d['ips'] ?? '')), [$r['net']]);
    if ($typed) {
        $hit = array_intersect($typed, array_column($old, 'net'));
        $out[] = $hit ? ['ips', 2, t('lost_c_ips_yes', implode(', ', array_map('lost_net_text', $hit)))]
            : ['ips', 0, t($old ? 'lost_c_ips_no' : 'lost_c_ips_none', implode(', ', array_map('lost_net_text', $typed)))];
    }
    $located = array_filter($old, static fn(array $n): bool => $n['geo'] !== null);
    foreach (['place', 'isp'] as $what) {
        if (($d[$what] ?? '') === '' || !$located) continue;
        $hit = array_filter($located, static fn(array $n): bool => lost_place_match($d[$what], $n['geo'], $what));
        $out[] = $hit ? [$what, 1, t('lost_c_' . $what . '_yes', $d[$what], $list($hit))] : [$what, 0, t('lost_c_' . $what . '_no', $d[$what], $list($located))];
    }
    $nicks = array_filter(array_map('trim', preg_split('/[,;\n]+/', (string) ($d['nicks'] ?? '')) ?: []), static fn(string $s): bool => $s !== '');
    if ($nicks && $names) {
        $lower = static fn(string $s): string => mb_strtolower($s, 'UTF-8');
        $hit = array_filter($nicks, static fn(string $s): bool => in_array($lower($s), array_map($lower, $names), true));
        $out[] = $hit ? ['nicks', 0, t('lost_c_nicks_yes', implode(', ', $hit))] : ['nicks', -1, t('lost_c_nicks_no', implode(', ', $nicks))];
    }
    if ((int) $r['email'] > 0) $out[] = ['mail', -1, t('lost_c_mail')];
    if ((string) $r['web_net'] !== '' && (string) $r['net'] !== '' && !str_contains((string) $r['web_net'], ':'))
        $out[] = ['web', 0, $r['web_net'] === $r['net'] ? t('lost_c_web_yes') : t('lost_c_web_no', lost_net_text($r['web_net']))];
    if ($others['open'] > 0) $out[] = ['rivals', 0, t('lost_c_rivals', $others['open'])];
    if ($others['many'] > 0) $out[] = ['many', -1, t('lost_c_many', $others['many'])];
    // what counts first
    usort($out, static fn(array $a, array $b): int => abs($b[1]) <=> abs($a[1]) ?: $b[1] <=> $a[1]);
    return $out;
}

// The reports beside one: about the same account from elsewhere, of the same network about other accounts, and the ones it was
// given back with
function lost_others(array $r): array
{
    $about = [(int) $r['server_id'], (int) $r['profile_id']];
    return ['open' => (int) val("SELECT COUNT(*) FROM zs_web_account_reports WHERE server_id=? AND profile_id=? AND id<>? AND state='open'", [...$about, (int) $r['id']]),
        'many' => (int) val('SELECT COUNT(DISTINCT server_id, profile_id) FROM zs_web_account_reports WHERE profile_id>0 AND net=? AND NOT (server_id=? AND profile_id=?)', [$r['net'], ...$about]),
        'given' => array_map(static fn(array $g): array => [(string) $g['net'], (int) $g['decided']],
            rows("SELECT net, decided FROM zs_web_account_reports WHERE server_id=? AND profile_id=? AND id<>? AND state='returned' ORDER BY decided DESC LIMIT 3", [...$about, (int) $r['id']]))];
}

// what the checks say together: 'yes' (it looks like the owner), 'no' (it looks like somebody else) or 'unsure'
function lost_verdict(array $checks): string
{
    $sum = array_sum(array_column($checks, 1));
    $worst = min([0, ...array_column($checks, 1)]);
    return $sum <= -2 ? 'no' : ($sum >= 3 && $worst > -2 ? 'yes' : 'unsure');
}
