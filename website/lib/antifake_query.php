<?php
// what the AntiFake panel reads: the index (afx_*)
// and the archive (afa_*) on the panel's own connection af_db(). Every function here asks af_guard() first - only an
// admin - and none of them writes (the journal and the jobs are lib/antifake.php). Account numbers as in the game:
// af_no() and af_id() are the only place of that sum. Plain SQL that SQLite runs too (the tests): no function of one
// engine, the limits of a page as whole numbers in the text, every value of a request as a parameter.
declare(strict_types=1);

require_once __DIR__ . '/antifake.php';

const AF_PER_PAGE = 30;
const AF_SEARCH_KEEP = 20;           // search phrases kept in the session ...
const AF_SEARCH_TTL = 1800;          // ... for 30 minutes
const AF_SEARCH_MAX = 1000;          // accounts one search collects
const AF_SIMILAR_MAX = 200;          // "similar names": the best of what was read ...
const AF_SIMILAR_SECONDS = 2.0;      // ... within 2 seconds
const AF_HINTS_MAX = 200;            // the hints of an account, the same limits
const AF_HINTS_SECONDS = 2.0;
const AF_LIVE_PATTERNS = 50;         // the account page counts the patterns of this many links live, the rest from the index
const AF_STRIP_DAYS = 90;            // the strip of the days of a pair

// ---------------- numbers, the database ----------------

function af_no(int $id): int
{
    return $id - 1;
}

function af_id(int $no): int
{
    return $no + 1;
}

function afq_rows(string $sql, array $args = []): array
{
    af_guard();
    $st = af_db()->prepare($sql);
    $st->execute(array_values($args));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function afq_row(string $sql, array $args = []): ?array
{
    af_guard();
    $r = afq_rows($sql, $args);
    return $r ? $r[0] : null;
}

function afq_val(string $sql, array $args = [])
{
    af_guard();
    $r = afq_rows($sql, $args);
    return $r ? reset($r[0]) : null;
}

function afq_in(array $values): string
{
    return implode(', ', array_fill(0, max(1, count($values)), '?'));
}

// a LIKE pattern of a text: its own % and _ match only themselves
function afq_like(string $s): string
{
    return strtr($s, ['!' => '!!', '%' => '!%', '_' => '!_']);
}

// The game clock now as af_unix() reads its dates: the database's clock and the offset the worker measured between the
// rows of the game and the database (clock_offset). The tests set it.
function af_game_now(?int $set = null): int
{
    af_guard();
    static $now = null;
    if ($set !== null) return $now = $set;
    if ($now !== null) return $now;
    $db = af_db();
    $sqlite = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $clock = (string) $db->query($sqlite ? "SELECT datetime('now')" : 'SELECT NOW()')->fetchColumn();
    $offset = (int) (afq_val("SELECT value FROM afa_state WHERE name = 'clock_offset'") ?? 0);
    return $now = (int) af_unix($clock) + $offset;
}

function af_today(): string
{
    af_guard();
    return gmdate('Y-m-d', af_game_now());
}

function af_day_add(string $day, int $days): string
{
    return gmdate('Y-m-d', (int) af_unix($day . ' 00:00:00') + $days * 86400);
}

// the game clock $days days back as a date and time of the index
function af_ago_dt(int $days): string
{
    af_guard();
    return gmdate('Y-m-d H:i:s', af_game_now() - $days * 86400);
}

// the archive of visits works (afa_state schema, not switched off): the screens read it, else the mirror
function af_archive_on(): bool
{
    af_guard();
    static $on = null;
    if ($on !== null) return $on;
    $rows = [];
    try {
        foreach (afq_rows("SELECT name, value FROM afa_state WHERE name IN ('schema', 'disabled_at')") as $r) $rows[(string) $r['name']] = (int) $r['value'];
    } catch (PDOException $e) {
        return $on = false;
    }
    return $on = ($rows['schema'] ?? 0) > 0 && ($rows['disabled_at'] ?? 0) === 0;
}

// the settings the servers publish (AntiFake 2.2.0), one array a server that is in the database
function af_settings_list(): array
{
    af_guard();
    $out = [];
    foreach (af_servers() as $s) {
        if (!$s['retired'] && $s['settings']) $out[] = $s['settings'];
    }
    return $out;
}

function af_rules(): array
{
    af_guard();
    static $r = null;
    return $r ?? ($r = af_link_rules(af_settings_list()));
}

// ---------------- search phrases (never in an address) ----------------

// $entry: the value comes from the card of an account ("who else"), not from the admin - it is looked for exactly as the
// index holds it, and the page shows it whole only in the full view (af_search_field)
function af_search_put(string $q, string $in, int $sim = 75, bool $entry = false): string
{
    af_guard();
    // a phrase is at most 64 characters; the fields of a place (in 'geo') go as one JSON text
    if (!$entry) $q = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $q)), 0, $in === 'geo' ? 600 : 64);
    $now = time();
    $kept = [];
    foreach ((array) ($_SESSION['af_search'] ?? []) as $token => $s) {
        if (is_array($s) && $now - (int) ($s['t'] ?? 0) < AF_SEARCH_TTL) $kept[(string) $token] = $s;
    }
    $token = bin2hex(random_bytes(8));
    $kept[$token] = ['q' => $q, 'in' => $in, 'sim' => max(60, min(100, $sim)), 't' => $now, 'entry' => $entry];
    while (count($kept) > AF_SEARCH_KEEP) array_shift($kept);
    $_SESSION['af_search'] = $kept;
    return $token;
}

// the phrase of a token, or null when the token is unknown or older than 30 minutes
function af_search_get(string $token): ?array
{
    af_guard();
    if (!preg_match('/^[0-9a-f]{16}$/D', $token)) return null;
    $s = $_SESSION['af_search'][$token] ?? null;
    if (!is_array($s) || time() - (int) ($s['t'] ?? 0) >= AF_SEARCH_TTL) return null;
    return $s;
}

// "all": what a phrase is by its shape - #11 a number, S... or 17 digits Steam, four numbers an address, else a name
// (and a computer)
function af_search_kind(string $q): string
{
    if (preg_match('/^#\d{1,9}$/D', $q)) return 'number';
    if (preg_match('/^(?:[Ss]\d{1,19}|7656\d{13})$/D', $q)) return 'steam';
    if (preg_match('/^\d{1,3}(?:\.\d{1,3}){3}$/D', $q)) return 'address';
    return 'name';
}

// The accounts a phrase finds: id => [rank, kind of the match, the value matched]. Names in the order of the game -
// the whole name, its start, the start of a word, a part - and "similar" by the likeness of the game (within 2 s, the
// best 200). $cut: a limit was reached. $entry: the value of an entry (af_search_put), that value alone - not the ones
// that begin with it or are written a little differently ("Jan" and "Jan " are two names).
function af_search_ids(string $q, string $in, int $sim, bool &$cut = false, bool $entry = false): array
{
    af_guard();
    $cut = false;
    if (!$entry) $q = trim($q);
    if ($q === '') return [];
    if ($in === 'all') {
        $kind = af_search_kind($q);
        if ($kind !== 'name') {
            $found = af_search_ids($q, $kind, $sim, $cut);
            // "S4" has the shape of a Steam account and is a name too
            if ($found || $kind === 'number') return $found;
        }
        $found = af_search_ids($q, 'names', $sim, $cut);
        foreach (af_search_ids($q, 'computer', $sim, $cut) as $id => $m) $found[$id] = $found[$id] ?? [5, 'computer', $m[2]];
        return $found;
    }
    $found = [];
    if ($in === 'number') {
        $no = (int) ltrim($q, '#');
        if (preg_match('/^#?\d{1,9}$/D', $q)) $found[af_id($no)] = [0, 'number', '#' . $no];
        return $found;
    }
    if ($in === 'steam') {
        $forms = af_steam_forms($q);
        if (!$forms) return [];
        foreach (afq_rows('SELECT account_id, value FROM afx_entries WHERE kind = ? AND value IN (' . afq_in($forms) . ')', array_merge([AF_KIND_STEAM], $forms)) as $r) {
            $found[(int) $r['account_id']] = [0, 'steam', (string) $r['value']];
        }
        return $found;
    }
    if ($entry || $in === 'address' || $in === 'computer') {
        $kind = ['names' => AF_KIND_NAME, 'computer' => AF_KIND_COMPUTER, 'address' => AF_KIND_ADDRESS][$in];
        // a whole address is that address, not the longer ones that begin with it; a part of one finds them all
        $whole = $entry || ($in === 'address' && af_search_kind($q) === 'address');
        $rows = afq_rows('SELECT account_id, value, is_current FROM afx_entries WHERE kind = ? AND value ' . ($whole ? '= ?' : "LIKE ? ESCAPE '!'")
            . ' ORDER BY last_used DESC LIMIT ' . (AF_SEARCH_MAX + 1), [$kind, $whole ? $q : afq_like($q) . '%']);
        if (count($rows) > AF_SEARCH_MAX) $cut = true;
        foreach (array_slice($rows, 0, AF_SEARCH_MAX) as $r) {
            $id = (int) $r['account_id'];
            $rank = strcasecmp((string) $r['value'], $q) === 0 ? 0 : 1;
            $what = $in !== 'names' ? $in : ((int) $r['is_current'] === 1 ? 'name' : 'old_name');
            if (!isset($found[$id]) || $found[$id][0] > $rank) $found[$id] = [$rank, $what, (string) $r['value']];
        }
        return $found;
    }
    $plain = af_name_plain($q);
    if ($in === 'similar') {
        if ($plain === '') return [];
        $t0 = microtime(true);
        $best = [];
        $st = af_db()->prepare('SELECT account_id, value, plain FROM afx_entries WHERE kind = ?');
        $st->execute([AF_KIND_NAME]);
        $n = 0;
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            if (++$n % 500 === 0 && microtime(true) - $t0 > AF_SIMILAR_SECONDS) {
                $cut = true;
                break;
            }
            $s = af_similarity_plain($plain, (string) $r['plain']);
            if ($s < $sim) continue;
            $id = (int) $r['account_id'];
            if (!isset($best[$id]) || $best[$id][0] < $s) $best[$id] = [$s, (string) $r['value']];
        }
        $st->closeCursor();
        uasort($best, static fn(array $x, array $y): int => $y[0] <=> $x[0]);
        if (count($best) > AF_SIMILAR_MAX) $cut = true;
        foreach (array_slice($best, 0, AF_SIMILAR_MAX, true) as $id => [$s, $value]) $found[(int) $id] = [100 - $s, 'similar:' . $s, $value];
        return $found;
    }
    // the plain form leaves out signs and the letters it does not know ("-_-" and a name in Cyrillic are nothing in it):
    // such a phrase is looked for as it was typed too
    $looks = $plain === '' ? [] : [['plain LIKE ?', $plain]];
    if ($plain === '' || !mb_check_encoding($q, 'ASCII')) $looks[] = ['LOWER(value) LIKE LOWER(?)', mb_strtolower($q, 'UTF-8')];
    foreach ($looks as [$like, $phrase]) {
        $rows = afq_rows('SELECT account_id, value, plain, is_current FROM afx_entries WHERE kind = ? AND ' . $like . ' ESCAPE \'!\' LIMIT ' . (AF_SEARCH_MAX * 4 + 1),
            [AF_KIND_NAME, '%' . afq_like($phrase) . '%']);
        if (count($rows) > AF_SEARCH_MAX * 4) $cut = true;
        foreach ($rows as $r) {
            $p = $phrase === $plain ? (string) $r['plain'] : mb_strtolower((string) $r['value'], 'UTF-8');
            $rank = $p === $phrase ? 0 : (str_starts_with($p, $phrase) ? 1 : (str_contains(' ' . $p, ' ' . $phrase) ? 2 : 3));
            $id = (int) $r['account_id'];
            $what = (int) $r['is_current'] === 1 ? 'name' : 'old_name';
            if (!isset($found[$id]) || $found[$id][0] > $rank || ($found[$id][0] === $rank && $what === 'name')) $found[$id] = [$rank, $what, (string) $r['value']];
        }
    }
    if (count($found) > AF_SEARCH_MAX) {
        $cut = true;
        uasort($found, static fn(array $x, array $y): int => $x[0] <=> $y[0]);
        $found = array_slice($found, 0, AF_SEARCH_MAX, true);
    }
    return $found;
}

// ---------------- players ----------------

const AF_PLAYER_ORDER = ['no' => 'a.id', 'name' => 'a.name_plain', 'time' => 'a.time_played', 'logins' => 'a.logins', 'last' => 'a.last_played',
    'names' => 'a.names', 'addresses' => 'a.addresses', 'computers' => 'a.computers'];

// The list of Players: filters (country, last, steam, bans, link, links), a phrase (q, in, sim, entry), a page. Rows of
// afx_accounts with 'match' (what the phrase found) and 'links' / 'top' (linked accounts and the strongest link).
function af_find_accounts(array $f, array $order, int $page, int $per = AF_PER_PAGE): array
{
    af_guard();
    $where = [];
    $args = [];
    $match = null;
    $cut = false;
    if (($f['q'] ?? '') !== '') {
        $match = af_search_ids((string) $f['q'], (string) ($f['in'] ?? 'all'), (int) ($f['sim'] ?? 75), $cut, !empty($f['entry']));
        if (!$match) return ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'cut' => $cut, 'per' => $per];
        $where[] = 'a.id IN (' . afq_in(array_keys($match)) . ')';
        $args = array_merge($args, array_keys($match));
        // a number finds an account of any state (its page says what it is); the rest only readable ones
        if (($f['in'] ?? '') !== 'number' && af_search_kind((string) $f['q']) !== 'number') $where[] = 'a.state = 0';
    } else {
        $where[] = 'a.state = 0';
    }
    if (($f['country'] ?? '') !== '') {
        $where[] = 'a.last_country = ?';
        $args[] = (string) $f['country'];
    }
    if ((int) ($f['last'] ?? 0) > 0) {
        $where[] = 'a.last_played >= ?';
        $args[] = af_ago_dt((int) $f['last']);
    }
    $steam = (string) ($f['steam'] ?? '');
    if ($steam === 'yes') $where[] = "(a.steam IS NOT NULL AND a.steam <> '')";
    if ($steam === 'no') $where[] = "(a.steam IS NULL OR a.steam = '')";
    $bans = (string) ($f['bans'] ?? '');
    if ($bans === 'vac') $where[] = 'a.vac_bans > 0';
    if ($bans === 'game') $where[] = 'a.game_bans > 0';
    if ($bans === 'any') $where[] = '(a.vac_bans > 0 OR a.game_bans > 0 OR a.community_ban = 1)';
    $link = ['proxy' => 1, 'hosting' => 2, 'mobile' => 4][(string) ($f['link'] ?? '')] ?? 0;
    if ($link) $where[] = '(a.visit_flags & ' . $link . ') <> 0';
    if ((int) ($f['links'] ?? 0) > 0) {
        $where[] = 'a.id IN (SELECT x FROM (SELECT a AS x FROM afx_links UNION ALL SELECT b AS x FROM afx_links) t GROUP BY x HAVING COUNT(*) >= ?)';
        $args[] = (int) $f['links'];
    }
    $sql = ' FROM afx_accounts a WHERE ' . implode(' AND ', $where);
    $total = (int) afq_val('SELECT COUNT(*)' . $sql, $args);
    [$off, $pages, $page, $per] = paging($total, $page, $per);
    $cols = 'a.id, a.state, a.name, a.name_plain, a.steam, a.registered, a.last_played, a.time_played, a.time_spectator, a.logins, a.names, a.steams, '
        . 'a.computer, a.computers, a.addresses, a.last_country, a.visit_flags, a.vac_bans, a.game_bans';
    if ($match !== null && !$order) {
        // the order of the game: how well the phrase fits, then the last seen
        $rows = afq_rows('SELECT ' . $cols . $sql, $args);
        usort($rows, static fn(array $x, array $y): int => $match[(int) $x['id']][0] <=> $match[(int) $y['id']][0]
            ?: strcmp((string) $y['last_played'], (string) $x['last_played']));
        $rows = array_slice($rows, $off, $per);
    } else {
        $rows = afq_rows('SELECT ' . $cols . $sql . ' ORDER BY ' . table_order_sql($order, AF_PLAYER_ORDER, 'a.last_played DESC, a.id ASC')
            . ' LIMIT ' . (int) $per . ' OFFSET ' . (int) $off, $args);
    }
    $ids = array_map(static fn(array $r): int => (int) $r['id'], $rows);
    $links = af_link_counts($ids);
    foreach ($rows as &$r) {
        $id = (int) $r['id'];
        $r['match'] = $match[$id] ?? null;
        $r['links'] = $links[$id]['n'] ?? 0;
        $r['top'] = $links[$id]['top'] ?? 0;
    }
    unset($r);
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'cut' => $cut, 'per' => $per];
}

// linked accounts and the strongest link of some accounts (afx_links)
function af_link_counts(array $ids): array
{
    af_guard();
    if (!$ids) return [];
    $out = [];
    foreach (afq_rows('SELECT a, b, score FROM afx_links WHERE a IN (' . afq_in($ids) . ') OR b IN (' . afq_in($ids) . ')', array_merge($ids, $ids)) as $r) {
        foreach (['a', 'b'] as $side) {
            $id = (int) $r[$side];
            if (!in_array($id, $ids, true)) continue;
            $out[$id]['n'] = ($out[$id]['n'] ?? 0) + 1;
            $out[$id]['top'] = max($out[$id]['top'] ?? 0, (int) $r['score']);
        }
    }
    return $out;
}

// ---------------- one account ----------------

// the row of the index and of the archive (first visit, hold), null when there is no such account
function af_account(int $id): ?array
{
    af_guard();
    $a = afq_row('SELECT * FROM afx_accounts WHERE id = ?', [$id]);
    if ($a === null) return null;
    $a['arch'] = af_archive_on() || afq_val('SELECT 1 FROM afa_accounts WHERE account_id = ?', [$id])
        ? afq_row('SELECT * FROM afa_accounts WHERE account_id = ?', [$id]) : null;
    return $a;
}

// the profiles of ZitroStats an account is tied to (afx_profiles: how 1 Steam, 2 computer, 3 name)
function af_account_profiles(int $id): array
{
    af_guard();
    return afq_rows('SELECT server_id, profile_id, how FROM afx_profiles WHERE account_id = ? ORDER BY server_id, how, profile_id', [$id]);
}

// the accounts a profile of ZitroStats is tied to, the surest tie first
function af_profile_accounts(int $sid, int $pid): array
{
    af_guard();
    return afq_rows('SELECT a.id, a.name, p.how FROM afx_profiles p JOIN afx_accounts a ON a.id = p.account_id '
        . 'WHERE p.server_id = ? AND p.profile_id = ? ORDER BY p.how, a.id LIMIT 50', [$sid, $pid]);
}

// One list of an account (names, Steam accounts, computers, addresses): the entries, newest first, with 'others' (how
// many other accounts have the value) and for addresses the place (afx_geo).
function af_account_entries(int $id, int $kind): array
{
    af_guard();
    $rows = afq_rows('SELECT value, plain, logins, time_played, time_spectator, first_used, last_used, is_current FROM afx_entries '
        . 'WHERE account_id = ? AND kind = ? ORDER BY last_used DESC, value ASC LIMIT 2000', [$id, $kind]);
    if (!$rows) return [];
    $values = array_map(static fn(array $r): string => (string) $r['value'], $rows);
    $others = [];
    foreach (array_chunk($values, 500) as $chunk) {
        foreach (afq_rows('SELECT value, COUNT(*) AS n FROM afx_entries WHERE kind = ? AND value IN (' . afq_in($chunk) . ') GROUP BY value',
            array_merge([$kind], $chunk)) as $r) $others[(string) $r['value']] = (int) $r['n'] - 1;
    }
    $geo = [];
    if ($kind === AF_KIND_ADDRESS) {
        foreach (array_chunk($values, 500) as $chunk) {
            foreach (afq_rows('SELECT * FROM afx_geo WHERE address IN (' . afq_in($chunk) . ')', $chunk) as $g) $geo[(string) $g['address']] = $g;
        }
    }
    foreach ($rows as &$r) {
        $r['others'] = $others[(string) $r['value']] ?? 0;
        $r['geo'] = $geo[(string) $r['value']] ?? null;
    }
    unset($r);
    return $rows;
}

// ---------------- visits: one source for every screen ----------------

const AF_VISIT_ORDER = ['when' => 'v.started', 'length' => 'v.seconds', 'account' => 'v.account_id'];

// The visits the screens show: the archive (afa_visits; live = 0 is "only in the website's archive") or, while the
// archive is off, the mirror (afx_visits). Never of a technical account (state 4) nor of a held one. Filters: account,
// day (the day the visit started, as the days of the archive count it), from (date and time), country, net ('vpn':
// proxy or server room, 'novpn'), server (a bit of the mask).
function af_visit_rows(array $f, array $order, int $page, int $per = AF_PER_PAGE): array
{
    af_guard();
    $arch = af_archive_on();
    $from = $arch ? 'afa_visits v JOIN afx_accounts a ON a.id = v.account_id LEFT JOIN afa_accounts h ON h.account_id = v.account_id'
        : 'afx_visits v JOIN afx_accounts a ON a.id = v.account_id';
    $where = ['a.state <> 4'];
    if ($arch) $where[] = '(h.hold IS NULL OR h.hold = 0)';
    $args = [];
    if ((int) ($f['account'] ?? 0) > 0) {
        $where[] = 'v.account_id = ?';
        $args[] = (int) $f['account'];
    }
    if (preg_match('/^\d{4}-\d\d-\d\d$/D', (string) ($f['day'] ?? ''))) {
        $where[] = 'v.started >= ? AND v.started < ?';
        array_push($args, $f['day'] . ' 00:00:00', af_day_add((string) $f['day'], 1) . ' 00:00:00');
    }
    foreach (['from' => '>=', 'to' => '<'] as $k => $is) {
        if (!preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', (string) ($f[$k] ?? ''))) continue;
        $where[] = 'v.started ' . $is . ' ?';
        $args[] = (string) $f[$k];
    }
    if (($f['country'] ?? '') !== '') {
        $where[] = 'v.country = ?';
        $args[] = (string) $f['country'];
    }
    if (($f['net'] ?? '') === 'vpn') $where[] = '(v.flags & 3) <> 0';
    if (($f['net'] ?? '') === 'novpn') $where[] = '(v.flags & 3) = 0';
    if ((int) ($f['server'] ?? 0) > 0) $where[] = '(v.servers & ' . (1 << (min(16, (int) $f['server']) - 1)) . ') <> 0';
    $sql = ' FROM ' . $from . ' WHERE ' . implode(' AND ', $where);
    $total = (int) afq_val('SELECT COUNT(*)' . $sql, $args);
    [$off, $pages, $page, $per] = paging($total, $page, $per);
    $rows = afq_rows('SELECT v.account_id, v.started, v.seconds, v.name, v.address, v.computer, v.country, v.confidence, v.flags, v.servers, '
        . ($arch ? 'v.live, v.last_seen' : '1 AS live, NULL AS last_seen') . ', a.name AS account_name' . $sql
        . ' ORDER BY ' . table_order_sql($order, AF_VISIT_ORDER, 'v.started DESC, v.account_id ASC') . ' LIMIT ' . (int) $per . ' OFFSET ' . (int) $off, $args);
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per' => $per, 'archive' => $arch];
}

// the places of the visits (afx_geo) of some rows of af_visit_rows()
function af_geo_of(array $addresses): array
{
    af_guard();
    $addresses = array_values(array_unique(array_filter(array_map('strval', $addresses))));
    $out = [];
    foreach (array_chunk($addresses, 500) as $chunk) {
        foreach (afq_rows('SELECT * FROM afx_geo WHERE address IN (' . afq_in($chunk) . ')', $chunk) as $g) $out[(string) $g['address']] = $g;
    }
    return $out;
}

const AF_VISITOR_ORDER = ['when' => 'last_start', 'account' => 'account_id', 'visits' => 'n'];

// Last visitors (/lastvisitors): an account a row - its last visit in the period, the visits and the time of the period
// (from the days of the archive), the place of its last visit
function af_last_visitors(array $f, array $order, int $page, int $per = AF_PER_PAGE): array
{
    af_guard();
    $arch = af_archive_on();
    $table = $arch ? 'afa_visits' : 'afx_visits';
    $where = ['a.state <> 4'];
    $args = [];
    $join = $arch ? ' LEFT JOIN afa_accounts h ON h.account_id = v.account_id' : '';
    if ($arch) $where[] = '(h.hold IS NULL OR h.hold = 0)';
    foreach (['from' => '>=', 'to' => '<'] as $k => $is) {
        if (!preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', (string) ($f[$k] ?? ''))) continue;
        $where[] = 'v.started ' . $is . ' ?';
        $args[] = (string) $f[$k];
    }
    if (preg_match('/^\d{4}-\d\d-\d\d$/D', (string) ($f['day'] ?? ''))) {
        $where[] = 'v.started >= ? AND v.started < ?';
        array_push($args, $f['day'] . ' 00:00:00', af_day_add((string) $f['day'], 1) . ' 00:00:00');
    }
    if (($f['country'] ?? '') !== '') {
        $where[] = 'v.country = ?';
        $args[] = (string) $f['country'];
    }
    if (($f['net'] ?? '') === 'vpn') $where[] = '(v.flags & 3) <> 0';
    if (($f['net'] ?? '') === 'novpn') $where[] = '(v.flags & 3) = 0';
    if ((int) ($f['server'] ?? 0) > 0) $where[] = '(v.servers & ' . (1 << (min(16, (int) $f['server']) - 1)) . ') <> 0';
    $sql = ' FROM ' . $table . ' v JOIN afx_accounts a ON a.id = v.account_id' . $join . ' WHERE ' . implode(' AND ', $where);
    $total = (int) afq_val('SELECT COUNT(DISTINCT v.account_id)' . $sql, $args);
    [$off, $pages, $page, $per] = paging($total, $page, $per);
    $rows = afq_rows('SELECT v.account_id, MAX(v.started) AS last_start, COUNT(*) AS n, SUM(v.seconds) AS seconds, MIN(a.name) AS account_name' . $sql
        . ' GROUP BY v.account_id ORDER BY ' . table_order_sql($order, AF_VISITOR_ORDER, 'last_start DESC, account_id ASC') . ' LIMIT ' . (int) $per
        . ' OFFSET ' . (int) $off, $args);
    // the last visit of every row in one read (not a read a row); of two visits with the same start the longest, then
    // the first address - always the same one
    $last = [];
    if ($rows) {
        $cond = implode(' OR ', array_fill(0, count($rows), '(account_id = ? AND started = ?)'));
        $keys = [];
        foreach ($rows as $r) array_push($keys, (int) $r['account_id'], (string) $r['last_start']);
        foreach (afq_rows('SELECT account_id, started, seconds, name, address, computer, country, confidence, flags, servers FROM ' . $table
            . ' WHERE ' . $cond . ' ORDER BY account_id, seconds DESC, address ASC', $keys) as $v) {
            $last[(int) $v['account_id']] ??= $v;
        }
    }
    foreach ($rows as &$r) {
        $v = $last[(int) $r['account_id']] ?? null;
        if ($v !== null) unset($v['account_id']);
        $r['last'] = $v;
    }
    unset($r);
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per' => $per, 'archive' => $arch];
}

// ---------------- links of one account, live ----------------

// Every account linked to one account, counted now from the index the way CollectLinks does (a key more accounts share
// than the limit says nothing; MultiAccountByAddress = 0 drops addresses and networks), scored like LinkScoreOf:
// other id => bits, score, signals, name_sim, shared_computers, shared_addresses, verdict (afx_verdicts) and the
// patterns the index holds (afx_links; null when the pair is new).
function af_links_of(int $id, ?array $rules = null): array
{
    af_guard();
    $rules = $rules ?? af_rules();
    $me = afq_row('SELECT id, state, name, name_plain FROM afx_accounts WHERE id = ?', [$id]);
    if ($me === null || (int) $me['state'] !== 0) return [];
    $pairs = [];
    $kinds = [AF_KIND_COMPUTER => [AF_LINK_COMPUTER, $rules['shared_pc']], AF_KIND_STEAM => [AF_LINK_STEAM, $rules['shared_pc']]];
    if ($rules['by_address']) $kinds[AF_KIND_ADDRESS] = [AF_LINK_ADDRESS, $rules['shared']];
    foreach ($kinds as $kind => [$bit, $cap]) {
        $mine = array_column(afq_rows('SELECT value FROM afx_entries WHERE account_id = ? AND kind = ?', [$id, $kind]), 'value');
        foreach (array_chunk($mine, 300) as $chunk) {
            $by = [];
            foreach (afq_rows('SELECT value, account_id FROM afx_entries WHERE kind = ? AND value IN (' . afq_in($chunk) . ')', array_merge([$kind], $chunk)) as $r) {
                $by[(string) $r['value']][] = (int) $r['account_id'];
            }
            foreach ($by as $ids) {
                if (count($ids) > $cap) continue;
                foreach ($ids as $other) {
                    if ($other === $id) continue;
                    $pairs[$other] = $pairs[$other] ?? ['bits' => 0, 'pc' => 0, 'ip' => 0];
                    $pairs[$other]['bits'] |= $bit;
                    if ($kind === AF_KIND_COMPUTER) $pairs[$other]['pc']++;
                    if ($kind === AF_KIND_ADDRESS) $pairs[$other]['ip']++;
                }
            }
        }
    }
    if ($rules['by_address']) {
        $nets = array_values(array_unique(array_filter(array_column(afq_rows('SELECT plain FROM afx_entries WHERE account_id = ? AND kind = ?', [$id, AF_KIND_ADDRESS]), 'plain'))));
        foreach (array_chunk($nets, 300) as $chunk) {
            $by = [];
            foreach (afq_rows('SELECT plain, account_id FROM afx_entries WHERE kind = ? AND plain IN (' . afq_in($chunk) . ')', array_merge([AF_KIND_ADDRESS], $chunk)) as $r) {
                $by[(string) $r['plain']][(int) $r['account_id']] = (int) $r['account_id'];   // one, however many addresses it has there
            }
            foreach ($by as $ids) {
                if (count($ids) > $rules['shared']) continue;
                foreach ($ids as $other) {
                    if ($other === $id) continue;
                    $pairs[$other] = $pairs[$other] ?? ['bits' => 0, 'pc' => 0, 'ip' => 0];
                    $pairs[$other]['bits'] |= AF_LINK_NETWORK;
                }
            }
        }
    }
    if (!$pairs) return [];
    $others = [];
    foreach (array_chunk(array_keys($pairs), 500) as $chunk) {
        foreach (afq_rows('SELECT id, name, name_plain, last_played FROM afx_accounts WHERE state = 0 AND id IN (' . afq_in($chunk) . ')', $chunk) as $r) $others[(int) $r['id']] = $r;
    }
    $verdicts = [];
    foreach (afq_rows('SELECT a, b, verdict, decided, decided_by FROM afx_verdicts WHERE a = ? OR b = ?', [$id, $id]) as $v) {
        $verdicts[(int) $v['a'] === $id ? (int) $v['b'] : (int) $v['a']] = $v;
    }
    $stored = [];
    foreach (afq_rows('SELECT * FROM afx_links WHERE a = ? OR b = ?', [$id, $id]) as $l) $stored[(int) $l['a'] === $id ? (int) $l['b'] : (int) $l['a']] = $l;
    $out = [];
    foreach ($pairs as $other => $p) {
        if (!isset($others[$other])) continue;
        $bits = $p['bits'];
        if ($bits & AF_LINK_ADDRESS) $bits &= ~AF_LINK_NETWORK;
        $sim = af_accounts_similarity($me, $others[$other]);
        [$score, $signals] = af_link_score($bits, true, $sim);
        $out[$other] = ['id' => $other, 'name' => (string) $others[$other]['name'], 'last_played' => $others[$other]['last_played'], 'bits' => $bits,
            'score' => $score, 'signals' => $signals, 'name_sim' => $sim, 'shared_computers' => $p['pc'], 'shared_addresses' => $p['ip'],
            'verdict' => isset($verdicts[$other]) ? (int) $verdicts[$other]['verdict'] : 0, 'decided' => $verdicts[$other]['decided'] ?? null,
            'decided_by' => $verdicts[$other]['decided_by'] ?? null, 'patterns' => $stored[$other] ?? null];
    }
    uasort($out, static fn(array $x, array $y): int => $y['score'] <=> $x['score'] ?: $x['id'] <=> $y['id']);
    return $out;
}

// The patterns of one account's links counted now (the account page takes them live), the first 50 of
// them; the rest keep what the index holds. Adds 'live' and 'days' (the strip of the last 90 days) to each link.
function af_links_patterns(int $id, array $links): array
{
    af_guard();
    $arch = af_archive_on();
    $today = af_today();
    $from = af_pattern_from($today);
    $keep = af_visit_keep();
    $mine = af_pattern_account(af_db(), $arch, $id, $from, $keep);
    $n = 0;
    foreach ($links as $other => &$l) {
        if ($n++ >= AF_LIVE_PATTERNS) break;
        $theirs = af_pattern_account(af_db(), $arch, (int) $other, $from, $keep);
        $l['live'] = af_pair_patterns($mine, $theirs, $today, $mine['start'], $theirs['start']);
        $l['strip'] = af_pair_strip($mine['days'], $theirs['days'], $today);
    }
    unset($l);
    return $links;
}

// the days of the last 90 of two accounts: day => 0 none, 1 only the first, 2 only the second, 3 both
function af_pair_strip(array $daysA, array $daysB, string $today, int $days = AF_STRIP_DAYS): array
{
    $out = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $d = af_day_add($today, -$i);
        $out[$d] = (isset($daysA[$d]) ? 1 : 0) | (isset($daysB[$d]) ? 2 : 0);
    }
    return $out;
}

// the visits a list keeps (the strictest VisitKeepCount the servers publish, else the most AntiFake keeps)
function af_visit_keep(): int
{
    af_guard();
    $keep = 0;
    foreach (af_settings_list() as $set) {
        $v = (int) ($set['VisitKeepCount'] ?? 0);
        if ($v > 0) $keep = $keep === 0 ? $v : min($keep, $v);
    }
    return $keep > 0 ? min($keep, AF_MAX_VISITS) : AF_MAX_VISITS;
}

// ---------------- pairs ----------------

const AF_PAIR_ORDER = ['score' => 'l.score', 'handovers' => 'l.handovers', 'overlaps' => 'l.overlaps', 'days' => 'l.days_both',
    'last' => 'x.last_played', 'a' => 'l.a', 'b' => 'l.b'];

// The conditions of a tab and the filters of the pairs: watch (the rule of the report at a join: score and signals
// from the game, no verdict above 0), all, judged (a verdict above 0; undone: taken back), and min score, signal (a
// bit), played within days, text, days=never (a computer or an address in common, never the same day).
function af_pairs_where(string $tab, array $f): array
{
    af_guard();
    $rules = af_rules();
    $where = ['x.state = 0', 'y.state = 0'];
    $args = [];
    if ($tab === 'watch') {
        $where[] = 'l.score >= ? AND l.signals >= ? AND (v.verdict IS NULL OR v.verdict = 0)';
        array_push($args, $rules['report'], $rules['signals']);
    } elseif ($tab === 'judged') {
        $where[] = ($f['undone'] ?? false) ? 'v.verdict = 0 AND v.decided IS NOT NULL' : 'v.verdict > 0';
    }
    if ((int) ($f['min'] ?? 0) > 0) {
        $where[] = 'l.score >= ?';
        $args[] = (int) $f['min'];
    }
    $bit = (int) ($f['signal'] ?? 0);
    if (in_array($bit, [AF_LINK_COMPUTER, AF_LINK_ADDRESS, AF_LINK_STEAM, AF_LINK_NETWORK], true)) $where[] = '(l.bits & ' . $bit . ') <> 0';
    if ((int) ($f['played'] ?? 0) > 0) {
        $where[] = '(x.last_played >= ? OR y.last_played >= ?)';
        $t = af_ago_dt((int) $f['played']);
        array_push($args, $t, $t);
    }
    if (($text = trim((string) ($f['text'] ?? ''))) !== '') {
        // "#11" is the number of an account, "11" may be one or a part of a name
        $any = [];
        if (preg_match('/^#?(\d{1,9})$/D', $text, $m)) {
            $any[] = 'l.a = ? OR l.b = ?';
            array_push($args, af_id((int) $m[1]), af_id((int) $m[1]));
        }
        if (!$any || $text[0] !== '#') {
            // signs alone are nothing in the plain form of a name: they are looked for as they were typed
            $p = af_name_plain($text);
            $any[] = $p !== '' ? "x.name_plain LIKE ? ESCAPE '!' OR y.name_plain LIKE ? ESCAPE '!'"
                : "LOWER(x.name) COLLATE utf8mb4_bin LIKE LOWER(?) ESCAPE '!' OR LOWER(y.name) COLLATE utf8mb4_bin LIKE LOWER(?) ESCAPE '!'";
            $like = '%' . afq_like($p !== '' ? $p : $text) . '%';
            array_push($args, $like, $like);
        }
        $where[] = '(' . implode(' OR ', $any) . ')';
    }
    if (($f['days'] ?? '') === 'never') {
        $where[] = '(l.bits & 3) <> 0 AND l.days_from IS NOT NULL AND l.days_from <= ? AND l.days_both = 0 AND l.days_a >= ? AND l.days_b >= ?';
        array_push($args, af_day_add(af_today(), -(AF_PATTERN_LABEL_DAYS - 1)), AF_PATTERN_LABEL_EACH, AF_PATTERN_LABEL_EACH);
    }
    return [' FROM afx_links l JOIN afx_accounts x ON x.id = l.a JOIN afx_accounts y ON y.id = l.b LEFT JOIN afx_verdicts v ON v.a = l.a AND v.b = l.b WHERE '
        . implode(' AND ', $where), $args];
}

function af_pairs(string $tab, array $f, array $order, int $page, int $per = AF_PER_PAGE): array
{
    af_guard();
    [$sql, $args] = af_pairs_where($tab, $f);
    $total = (int) afq_val('SELECT COUNT(*)' . $sql, $args);
    [$off, $pages, $page, $per] = paging($total, $page, $per);
    $rows = afq_rows('SELECT l.*, x.name AS a_name, y.name AS b_name, x.last_played AS a_last, y.last_played AS b_last, v.verdict, v.decided, v.decided_by'
        . $sql . ' ORDER BY ' . table_order_sql($order, AF_PAIR_ORDER, 'l.score DESC, l.a ASC, l.b ASC') . ' LIMIT ' . (int) $per . ' OFFSET ' . (int) $off, $args);
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per' => $per];
}

function af_pairs_count(string $tab, array $f = []): int
{
    af_guard();
    [$sql, $args] = af_pairs_where($tab, $f);
    return (int) afq_val('SELECT COUNT(*)' . $sql, $args);
}

// the pairs worth a look, counted once a minute (the counter of the menu)
function af_watch_count(): int
{
    af_guard();
    $key = 'zitrostats.af.watch.' . hash('sha256', ZS_ROOT);
    $apcu = function_exists('apcu_enabled') && apcu_enabled();
    if ($apcu) {
        $hit = apcu_fetch($key);
        if (is_int($hit)) return $hit;
    }
    $n = af_pairs_count('watch');
    if ($apcu) apcu_store($key, $n, 60);
    return $n;
}

// The computers or the addresses most accounts share (/multi top, /multi topaddresses): value, accounts, the last use,
// up to 5 names and the count of the rest; 'public' when more accounts share it than the limit of the links.
function af_top_keys(int $kind, int $page, int $per = AF_PER_PAGE): array
{
    af_guard();
    $rules = af_rules();
    $limit = $kind === AF_KIND_ADDRESS ? $rules['shared'] : $rules['shared_pc'];
    $total = (int) afq_val('SELECT COUNT(*) FROM (SELECT value FROM afx_entries WHERE kind = ? GROUP BY value HAVING COUNT(*) > 1) t', [$kind]);
    [$off, $pages, $page, $per] = paging($total, $page, $per);
    $rows = afq_rows('SELECT value, COUNT(*) AS accounts, MAX(last_used) AS last_used FROM afx_entries WHERE kind = ? GROUP BY value HAVING COUNT(*) > 1 '
        . 'ORDER BY accounts DESC, last_used DESC, value ASC LIMIT ' . (int) $per . ' OFFSET ' . (int) $off, [$kind]);
    $geo = $kind === AF_KIND_ADDRESS ? af_geo_of(array_column($rows, 'value')) : [];
    foreach ($rows as &$r) {
        $r['names'] = afq_rows('SELECT a.id, a.name FROM afx_entries e JOIN afx_accounts a ON a.id = e.account_id WHERE e.kind = ? AND e.value = ? '
            . 'ORDER BY e.last_used DESC LIMIT 5', [$kind, (string) $r['value']]);
        $r['public'] = (int) $r['accounts'] > $limit;
        $r['geo'] = $geo[(string) $r['value']] ?? null;
    }
    unset($r);
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per' => $per, 'limit' => $limit];
}

// the numbers of the pairs (/multi stats): all, worth a look, judged by verdict, the spread of the score
function af_pair_stats(): array
{
    af_guard();
    $out = ['all' => (int) afq_val('SELECT COUNT(*) FROM afx_links'), 'watch' => af_pairs_count('watch'), 'verdicts' => [1 => 0, 2 => 0, 3 => 0],
        'undone' => (int) afq_val('SELECT COUNT(*) FROM afx_verdicts WHERE verdict = 0 AND decided IS NOT NULL'), 'scores' => [0, 0, 0, 0]];
    foreach (afq_rows('SELECT verdict, COUNT(*) AS n FROM afx_verdicts WHERE verdict > 0 GROUP BY verdict') as $r) $out['verdicts'][(int) $r['verdict']] = (int) $r['n'];
    foreach (afq_rows('SELECT CASE WHEN score >= 80 THEN 3 WHEN score >= 55 THEN 2 WHEN score >= 25 THEN 1 ELSE 0 END AS band, COUNT(*) AS n FROM afx_links GROUP BY band') as $r) {
        $out['scores'][(int) $r['band']] = (int) $r['n'];
    }
    return $out;
}

// ---------------- candidates by place and hints of an account ----------------

// The places of the period by the accounts that played from them (afx_account_places): place, accounts, the last use;
// 'big' when more accounts than place_group_max share it (listed only).
function af_place_groups(int $days, string $country, int $min, int $page, int $per = AF_PER_PAGE): array
{
    af_guard();
    $where = ['a.state = 0', 'ap.last_used >= ?'];
    $args = [af_ago_dt($days)];
    if ($country !== '') {
        $where[] = 'p.country_code = ?';
        $args[] = $country;
    }
    $sql = ' FROM afx_account_places ap JOIN afx_places p ON p.place_id = ap.place_id JOIN afx_accounts a ON a.id = ap.account_id WHERE '
        . implode(' AND ', $where) . ' GROUP BY p.place_id, p.country_code, p.region, p.city, p.isp HAVING COUNT(DISTINCT ap.account_id) >= ?';
    $args[] = max(2, $min);
    $total = (int) afq_val('SELECT COUNT(*) FROM (SELECT p.place_id' . $sql . ') t', $args);
    [$off, $pages, $page, $per] = paging($total, $page, $per);
    $rows = afq_rows('SELECT p.place_id, p.country_code, p.region, p.city, p.isp, COUNT(DISTINCT ap.account_id) AS accounts, MAX(ap.last_used) AS last_used'
        . $sql . ' ORDER BY accounts DESC, last_used DESC, p.place_id ASC LIMIT ' . (int) $per . ' OFFSET ' . (int) $off, $args);
    $max = (int) af_site_set('place_group_max');
    foreach ($rows as &$r) $r['big'] = (int) $r['accounts'] > $max;
    unset($r);
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per' => $per];
}

// The pairs of one place of the period (at most place_group_max accounts): name likeness, switches of account, time
// played together, the same /24, the days; 'suspect' when the names are alike (60 % or more), or 2 switches or more, or
// the same /24 - played together only lowers the rank. Linked pairs carry 'linked'; judged ones are left out unless
// $judged. null: the place is too big or unknown.
function af_place_pairs(int $place, int $days, bool $judged): ?array
{
    af_guard();
    $p = afq_row('SELECT * FROM afx_places WHERE place_id = ?', [$place]);
    if ($p === null) return null;
    $ids = array_map('intval', array_column(afq_rows('SELECT DISTINCT ap.account_id FROM afx_account_places ap JOIN afx_accounts a ON a.id = ap.account_id '
        . 'WHERE ap.place_id = ? AND ap.last_used >= ? AND a.state = 0 ORDER BY ap.account_id', [$place, af_ago_dt($days)]), 'account_id'));
    if (count($ids) > (int) af_site_set('place_group_max')) return null;
    return ['place' => $p, 'accounts' => count($ids), 'pairs' => af_pairs_among($ids, $judged)];
}

// all pairs of a few accounts with their hints, the suspect ones first
function af_pairs_among(array $ids, bool $judged): array
{
    af_guard();
    if (count($ids) < 2) return [];
    $acc = [];
    foreach (afq_rows('SELECT id, name, name_plain, last_played FROM afx_accounts WHERE id IN (' . afq_in($ids) . ')', $ids) as $r) $acc[(int) $r['id']] = $r;
    $nets = [];
    foreach (afq_rows('SELECT account_id, plain FROM afx_entries WHERE kind = ? AND plain <> \'\' AND account_id IN (' . afq_in($ids) . ')',
        array_merge([AF_KIND_ADDRESS], $ids)) as $r) $nets[(int) $r['account_id']][(string) $r['plain']] = true;
    $linked = [];
    foreach (afq_rows('SELECT a, b, score FROM afx_links WHERE a IN (' . afq_in($ids) . ') AND b IN (' . afq_in($ids) . ')', array_merge($ids, $ids)) as $r) {
        $linked[$r['a'] . ':' . $r['b']] = (int) $r['score'];
    }
    $verdict = [];
    foreach (afq_rows('SELECT a, b, verdict FROM afx_verdicts WHERE a IN (' . afq_in($ids) . ') AND b IN (' . afq_in($ids) . ')', array_merge($ids, $ids)) as $r) {
        $verdict[$r['a'] . ':' . $r['b']] = (int) $r['verdict'];
    }
    $arch = af_archive_on();
    $today = af_today();
    $from = af_pattern_from($today);
    $keep = af_visit_keep();
    $vis = [];
    foreach ($ids as $id) $vis[$id] = af_pattern_account(af_db(), $arch, $id, $from, $keep);
    $out = [];
    sort($ids);
    foreach ($ids as $i => $a) {
        foreach (array_slice($ids, $i + 1) as $b) {
            if (!isset($acc[$a], $acc[$b])) continue;
            $k = $a . ':' . $b;
            $v = $verdict[$k] ?? 0;
            if ($v > 0 && !$judged) continue;
            $sim = af_accounts_similarity($acc[$a], $acc[$b]);
            $same24 = (bool) array_intersect_key($nets[$a] ?? [], $nets[$b] ?? []);
            $pat = af_pair_patterns($vis[$a], $vis[$b], $today, $vis[$a]['start'], $vis[$b]['start']);
            $suspect = $sim >= 60 || $pat['handovers'] >= 2 || $same24;
            $out[] = ['a' => $a, 'b' => $b, 'a_name' => (string) $acc[$a]['name'], 'b_name' => (string) $acc[$b]['name'], 'name_sim' => $sim, 'same24' => $same24,
                'suspect' => $suspect, 'linked' => $linked[$k] ?? null, 'verdict' => $v] + $pat;
        }
    }
    usort($out, static fn(array $x, array $y): int => (int) $y['suspect'] <=> (int) $x['suspect'] ?: (int) ($x['overlaps'] > 0) <=> (int) ($y['overlaps'] > 0)
        ?: $y['handovers'] <=> $x['handovers'] ?: $y['name_sim'] <=> $x['name_sim'] ?: $x['a'] <=> $y['a'] ?: $x['b'] <=> $y['b']);
    return $out;
}

// "Similar accounts - hints of the website": accounts outside the links with the same place, the same /16,
// a similar name (75 % or more), and of those the switches of account and time played together; at most 200 within 2 s.
function af_account_hints(int $id): array
{
    af_guard();
    $t0 = microtime(true);
    $me = afq_row('SELECT id, name, name_plain FROM afx_accounts WHERE id = ? AND state = 0', [$id]);
    if ($me === null) return ['rows' => [], 'cut' => false];
    $skip = af_links_of($id) + [$id => true];
    $cand = [];
    $add = static function (int $other, string $why) use (&$cand, $skip): void {
        if (isset($skip[$other])) return;
        $cand[$other][$why] = true;
    };
    $max = (int) af_site_set('place_group_max');
    foreach (afq_rows('SELECT ap.place_id FROM afx_account_places ap WHERE ap.account_id = ?', [$id]) as $p) {
        $ids = afq_rows('SELECT ap.account_id FROM afx_account_places ap JOIN afx_accounts a ON a.id = ap.account_id WHERE ap.place_id = ? AND a.state = 0 LIMIT ' . ($max + 1),
            [(int) $p['place_id']]);
        if (count($ids) > $max) continue;
        foreach ($ids as $r) $add((int) $r['account_id'], 'place');
    }
    $nets16 = [];
    foreach (afq_rows('SELECT value FROM afx_entries WHERE account_id = ? AND kind = ?', [$id, AF_KIND_ADDRESS]) as $r) {
        if (preg_match('/^(\d{1,3}\.\d{1,3})\.\d{1,3}\.\d{1,3}$/D', (string) $r['value'], $m)) $nets16[$m[1] . '.'] = true;
    }
    $cut = false;
    foreach (array_keys($nets16) as $net) {
        $rows = afq_rows('SELECT DISTINCT e.account_id FROM afx_entries e JOIN afx_accounts a ON a.id = e.account_id WHERE e.kind = ? AND e.value LIKE ? ESCAPE \'!\' AND a.state = 0 LIMIT ' . (AF_HINTS_MAX + 1),
            [AF_KIND_ADDRESS, afq_like($net) . '%']);
        if (count($rows) > AF_HINTS_MAX) $cut = true;
        foreach (array_slice($rows, 0, AF_HINTS_MAX) as $r) $add((int) $r['account_id'], 'net16');
    }
    $plain = (string) $me['name_plain'];
    $sims = [];
    if ($plain !== '') {
        $st = af_db()->prepare('SELECT id, name_plain FROM afx_accounts WHERE state = 0 AND id <> ?');
        $st->execute([$id]);
        $n = 0;
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            if (++$n % 500 === 0 && microtime(true) - $t0 > AF_HINTS_SECONDS) {
                $cut = true;
                break;
            }
            $s = af_similarity_plain($plain, (string) $r['name_plain']);
            if ($s >= 75) {
                $sims[(int) $r['id']] = $s;
                $add((int) $r['id'], 'name');
            }
        }
        $st->closeCursor();
    }
    uksort($cand, static fn(int $x, int $y): int => count($cand[$y]) <=> count($cand[$x]) ?: ($sims[$y] ?? 0) <=> ($sims[$x] ?? 0) ?: $x <=> $y);
    if (count($cand) > AF_HINTS_MAX) {
        $cut = true;
        $cand = array_slice($cand, 0, AF_HINTS_MAX, true);
    }
    $arch = af_archive_on();
    $today = af_today();
    $from = af_pattern_from($today);
    $keep = af_visit_keep();
    $mine = af_pattern_account(af_db(), $arch, $id, $from, $keep);
    $names = [];
    foreach (array_chunk(array_keys($cand), 500) as $chunk) {
        foreach (afq_rows('SELECT id, name, name_plain, last_played FROM afx_accounts WHERE id IN (' . afq_in($chunk) . ')', $chunk) as $r) $names[(int) $r['id']] = $r;
    }
    $out = [];
    foreach ($cand as $other => $why) {
        if (!isset($names[$other])) continue;
        $pat = null;
        if (microtime(true) - $t0 <= AF_HINTS_SECONDS) {
            $theirs = af_pattern_account(af_db(), $arch, $other, $from, $keep);
            $pat = af_pair_patterns($mine, $theirs, $today, $mine['start'], $theirs['start']);
            if ($pat['handovers'] >= 2) $why['handovers'] = true;
        } else {
            $cut = true;
        }
        $out[] = ['id' => $other, 'name' => (string) $names[$other]['name'], 'last_played' => $names[$other]['last_played'], 'why' => array_keys($why),
            'name_sim' => $sims[$other] ?? af_accounts_similarity($me, $names[$other]), 'patterns' => $pat];
    }
    usort($out, static fn(array $x, array $y): int => count($y['why']) <=> count($x['why']) ?: ($y['patterns']['handovers'] ?? 0) <=> ($x['patterns']['handovers'] ?? 0)
        ?: $y['name_sim'] <=> $x['name_sim'] ?: $x['id'] <=> $y['id']);
    return ['rows' => $out, 'cut' => $cut];
}

// ---------------- who is this: a pair, who plays now ----------------

// All the index and the archive say about two accounts together; null: one of them is not there. 'shared': the names, Steam
// accounts, computers and addresses of both with the logins of each and how many accounts have the value in all; 'link': the
// row of af_links_of() with the patterns counted now ('live') and the strip of the last 90 days, also when no rule links
// them; 'gaps': the breaks of the archive, "from to" => whose (0 the first, 1 the second)
function af_pair(int $a, int $b): ?array
{
    af_guard();
    $accounts = [af_account($a), af_account($b)];
    if ($a === $b || $accounts[0] === null || $accounts[1] === null) return null;
    $shared = afq_rows('SELECT x.kind, x.value, x.logins AS logins_a, y.logins AS logins_b, '
        . '(SELECT COUNT(DISTINCT z.account_id) FROM afx_entries z WHERE z.kind = x.kind AND z.value = x.value) AS accounts '
        . 'FROM afx_entries x JOIN afx_entries y ON y.kind = x.kind AND y.value = x.value AND y.account_id = ? WHERE x.account_id = ? ORDER BY x.kind, x.value LIMIT 200', [$b, $a]);
    $places = afq_rows('SELECT p.country_code, p.region, p.city, p.isp, (SELECT COUNT(DISTINCT z.account_id) FROM afx_account_places z JOIN afx_accounts s ON s.id = z.account_id '
        . 'WHERE z.place_id = p.place_id AND s.state = 0) AS accounts FROM afx_account_places x JOIN afx_account_places y ON y.place_id = x.place_id AND y.account_id = ? '
        . 'JOIN afx_places p ON p.place_id = x.place_id WHERE x.account_id = ? ORDER BY accounts, p.place_id LIMIT 3', [$b, $a]);
    $arch = af_archive_on();
    $countries = [];
    foreach (afq_rows('SELECT DISTINCT account_id, country FROM ' . ($arch ? 'afa_visits' : 'afx_visits') . " WHERE account_id IN (?, ?) AND country <> '' ORDER BY country", [$a, $b]) as $r) {
        $countries[(int) $r['account_id']][] = (string) $r['country'];
    }
    $names = [];
    $gaps = [];
    foreach ([$a, $b] as $i => $id) {
        $names[$id] = array_map('strval', array_column(af_account_entries($id, AF_KIND_NAME), 'value'));
        foreach ($arch ? af_account_gaps($id) : [] as $g) {
            if ((int) $g['kind'] === 2) $gaps[substr((string) $g['from_day'], 0, 10) . ' ' . substr((string) $g['to_day'], 0, 10)][] = $i;
        }
    }
    ksort($gaps);
    $link = af_links_of($a)[$b] ?? null;
    if ($link === null) {
        $v = afq_row('SELECT verdict, decided, decided_by FROM afx_verdicts WHERE a = ? AND b = ?', [min($a, $b), max($a, $b)]);
        $link = ['bits' => 0, 'score' => 0, 'name_sim' => af_accounts_similarity($accounts[0], $accounts[1]), 'verdict' => (int) ($v['verdict'] ?? 0),
            'decided' => $v['decided'] ?? null, 'decided_by' => $v['decided_by'] ?? null];
    }
    $link = af_links_patterns($a, [$b => $link])[$b];
    $from = (int) af_unix(substr((string) $link['live']['days_from'], 0, 10) . ' 00:00:00');
    return ['accounts' => $accounts, 'names' => $names, 'shared' => $shared, 'places' => $places, 'countries' => $countries, 'link' => $link, 'gaps' => $gaps, 'archive' => $arch,
        'window' => (int) round(((int) af_unix(af_today() . ' 00:00:00') - $from) / 86400) + 1];
}

// Who is on the servers now, as their samples in the database of the site say (zs_server_live), each with the accounts tied to
// the profile (af_profile_accounts)
function af_now_players(): array
{
    af_guard();
    if (!has_table('zs_server_live')) return [];
    $servers = registered_servers();
    $out = [];
    foreach (rows('SELECT server_id, data FROM zs_server_live WHERE TIMESTAMPDIFF(SECOND, sampled_at, UTC_TIMESTAMP()) BETWEEN 0 AND ttl_seconds ORDER BY server_id') as $r) {
        $sid = (int) $r['server_id'];
        $live = isset($servers[$sid]) ? live_sample($r['data'], $sid) : null;
        foreach ($live['players'] ?? [] as $p) {
            $out[] = ['sid' => $sid, 'server' => (string) $servers[$sid]['name'], 'pid' => (int) $p['id'], 'name' => $p['name'],
                'accounts' => $p['id'] > 0 ? af_profile_accounts($sid, (int) $p['id']) : []];
        }
    }
    return $out;
}

// ---------------- returns, visit length, countries in groups ----------------

const AF_COHORT_WEEKS = 12;         // the weeks of new accounts in the table of returns
const AF_COHORT_MIN = 5;            // a smaller week shows its size, no shares
const AF_COUNTRY_MIN = 10;          // a country of fewer accounts goes to "other"

// the new accounts of the last AF_COHORT_WEEKS weeks by the week of their first day, and how many came back
// within 1, 7 and 30 days. Only accounts with their whole history (no cut before the archive, not held) whose first day is
// on or after the day the archive is full from. A share is null while the week is too young for it. The days are the
// game's, as in the archive
function af_cohorts(string $fullFrom): array
{
    af_guard();
    $today = af_today();
    $from = af_period_first(2, af_day_add($today, -7 * (AF_COHORT_WEEKS - 1)));
    if ($fullFrom !== '' && $fullFrom > $from) $from = $fullFrom;
    $rows = afq_rows('SELECT f.account_id, f.day, MIN(DATEDIFF(x.day, f.day)) AS back FROM afa_days f '
        . 'LEFT JOIN afa_accounts a ON a.account_id = f.account_id '
        . 'LEFT JOIN afa_days x ON x.account_id = f.account_id AND x.day > f.day AND x.day <= f.day + INTERVAL 30 DAY '
        . 'WHERE f.is_first = 1 AND f.day >= ? AND COALESCE(a.hold, 0) = 0 '
        . 'AND NOT EXISTS (SELECT 1 FROM afa_gaps g WHERE g.account_id = f.account_id AND g.kind = 1) GROUP BY f.account_id, f.day', [$from]);
    $weeks = [];
    foreach ($rows as $r) {
        $day = substr((string) $r['day'], 0, 10);
        $w = af_period_first(2, $day);
        $weeks[$w] ??= ['n' => 0, 'last' => $day, 'back' => [1 => 0, 7 => 0, 30 => 0]];
        $weeks[$w]['n']++;
        if ($day > $weeks[$w]['last']) $weeks[$w]['last'] = $day;
        $b = $r['back'] === null ? 0 : (int) $r['back'];
        foreach ([1, 7, 30] as $d) if ($b > 0 && $b <= $d) $weeks[$w]['back'][$d]++;
    }
    krsort($weeks);
    $out = [];
    foreach ($weeks as $w => $c) {
        $share = [];
        // a week counts for D only when its newest first day is D whole days ago (today is not over)
        foreach ([1, 7, 30] as $d) {
            $ripe = af_day_add($c['last'], $d + 1) <= $today;
            $share[$d] = $ripe && $c['n'] >= AF_COHORT_MIN ? $c['back'][$d] / $c['n'] : null;
        }
        $out[] = ['week' => $w, 'n' => $c['n'], 'share' => $share, 'back' => $c['back']];
    }
    return $out;
}

// a quantile of sorted numbers (the nearest rank)
function af_quantile(array $sorted, float $q): int
{
    $n = count($sorted);
    return $n ? (int) $sorted[min($n - 1, max(0, (int) ceil($q * $n) - 1))] : 0;
}

// the visits of the last 12 weeks by week: how many, the quartiles and the average of their length, the time,
// and the change of the time against the week before split into its two parts: more (or fewer) visits at the old
// average, and longer (or shorter) visits: T2 - T1 = (V2 - V1) * A1 + V2 * (A2 - A1). A week that still runs is not
// compared, nor one with no visits in the week right before it. Newest first
function af_visit_weeks(int $weeks = 12): array
{
    af_guard();
    $today = af_today();
    $from = af_period_first(2, af_day_add($today, -7 * $weeks));
    $by = [];
    foreach (afq_rows('SELECT DATE(started) AS day, seconds FROM afa_visits WHERE started >= ? AND seconds > 0 ORDER BY seconds', [$from . ' 00:00:00']) as $r) {
        $by[af_period_first(2, substr((string) $r['day'], 0, 10))][] = (int) $r['seconds'];
    }
    ksort($by);
    $out = [];
    $prev = null;
    foreach ($by as $w => $s) {
        $v = count($s);
        $t = array_sum($s);
        $avg = $t / $v;
        $row = ['week' => $w, 'visits' => $v, 'seconds' => $t, 'avg' => $avg, 'q1' => af_quantile($s, .25), 'med' => af_quantile($s, .5), 'q3' => af_quantile($s, .75),
            'by_count' => null, 'by_length' => null, 'running' => af_period_last(2, $w) >= $today];
        if ($prev !== null && !$row['running'] && $prev['week'] === af_day_add($w, -7)) {
            $row['by_count'] = ($v - $prev['visits']) * $prev['avg'];
            $row['by_length'] = $v * ($avg - $prev['avg']);
        }
        $out[] = $prev = $row;
    }
    return array_reverse($out);
}

// the countries of af_countries() with the small ones together: a country of fewer than $min accounts goes to
// "other" (country '*'), the visits without a place stay apart (country ''); when "other" would still be small, the next
// smallest countries join it, so no single small group can be worked out from the total
function af_country_groups(array $rows, int $min = AF_COUNTRY_MIN): array
{
    $keep = [];
    $other = ['country' => '*', 'accounts' => 0, 'visits' => 0, 'seconds' => 0, 'proxy' => 0, 'hosting' => 0, 'mobile' => 0, 'groups' => 0];
    $unknown = null;
    foreach ($rows as $r) {
        if ((string) $r['country'] === '') $unknown = $r;
        elseif ((int) $r['accounts'] >= $min) $keep[] = $r;
        else {
            foreach (['accounts', 'visits', 'seconds', 'proxy', 'hosting', 'mobile'] as $k) $other[$k] += (int) $r[$k];
            $other['groups']++;
        }
    }
    usort($keep, static fn(array $a, array $b): int => [(int) $a['accounts'], (int) $a['visits']] <=> [(int) $b['accounts'], (int) $b['visits']]);
    while ($other['groups'] > 0 && ($other['groups'] < 2 || $other['accounts'] < $min) && $keep) {
        $r = array_shift($keep);
        foreach (['accounts', 'visits', 'seconds', 'proxy', 'hosting', 'mobile'] as $k) $other[$k] += (int) $r[$k];
        $other['groups']++;
    }
    usort($keep, static fn(array $a, array $b): int => [(int) $b['visits'], (string) $a['country']] <=> [(int) $a['visits'], (string) $b['country']]);
    if ($other['groups'] > 0) $keep[] = $other;
    if ($unknown !== null) $keep[] = $unknown;
    return $keep;
}

// ---------------- places ----------------

// The countries of the visits of the period: accounts, visits, time, proxy/VPN, server rooms, mobile networks
function af_countries(int $days, int $limit = 300): array
{
    af_guard();
    $arch = af_archive_on();
    $table = $arch ? 'afa_visits' : 'afx_visits';
    $where = 'a.state <> 4' . ($days > 0 ? ' AND v.started >= ?' : '');
    return afq_rows('SELECT v.country, COUNT(DISTINCT v.account_id) AS accounts, COUNT(*) AS visits, SUM(v.seconds) AS seconds, '
        . 'SUM(CASE WHEN (v.flags & 1) <> 0 THEN 1 ELSE 0 END) AS proxy, SUM(CASE WHEN (v.flags & 2) <> 0 THEN 1 ELSE 0 END) AS hosting, '
        . 'SUM(CASE WHEN (v.flags & 4) <> 0 THEN 1 ELSE 0 END) AS mobile FROM ' . $table . ' v JOIN afx_accounts a ON a.id = v.account_id WHERE ' . $where
        . ' GROUP BY v.country ORDER BY visits DESC, v.country ASC LIMIT ' . (int) $limit, $days > 0 ? [af_ago_dt($days)] : []);
}

// The providers of the period (the 20 biggest), or the regions and cities of one country: from the places of the
// addresses of the visits (afx_geo)
function af_places(int $days, string $country, string $by, int $limit = 20): array
{
    af_guard();
    $table = af_archive_on() ? 'afa_visits' : 'afx_visits';
    $where = ['a.state <> 4'];
    $args = [];
    if ($days > 0) {
        $where[] = 'v.started >= ?';
        $args[] = af_ago_dt($days);
    }
    if ($country !== '') {
        $where[] = 'g.country_code = ?';
        $args[] = $country;
    }
    $group = $by === 'city' ? 'g.region, g.city' : 'g.isp';
    return afq_rows('SELECT ' . $group . ', COUNT(DISTINCT v.account_id) AS accounts, COUNT(*) AS visits, SUM(v.seconds) AS seconds FROM ' . $table
        . ' v JOIN afx_accounts a ON a.id = v.account_id JOIN afx_geo g ON g.address = v.address WHERE ' . implode(' AND ', $where)
        . ' GROUP BY ' . $group . ' ORDER BY accounts DESC, visits DESC LIMIT ' . (int) $limit, $args);
}

const AF_GEO_FIELDS = ['country' => 'g.country_code', 'region' => 'g.region', 'city' => 'g.city', 'isp' => 'g.isp', 'host' => 'g.reverse_dns',
    'zip' => 'g.zip', 'zone' => 'g.timezone'];

// The accounts that played from a place (/geosearch): the fields of the form (an exact country, the rest a part of
// the text), proxy / hosting / mobile; an account a row with how many of its addresses are there, the last use, the
// provider. At most 200.
const AF_PLACE_ACCOUNTS = 200;       // the page shows so many; one more is read, to say that there are more
function af_accounts_at(array $f): array
{
    af_guard();
    $where = ['e.kind = ' . AF_KIND_ADDRESS, 'a.state = 0'];
    $args = [];
    $any = false;
    foreach (AF_GEO_FIELDS as $k => $col) {
        $v = trim((string) ($f[$k] ?? ''));
        if ($v === '') continue;
        $any = true;
        if ($k === 'country') {
            $where[] = $col . ' = ?';
            $args[] = $v;
        } else {
            $where[] = $col . " LIKE ? ESCAPE '!'";
            $args[] = '%' . afq_like($v) . '%';
        }
    }
    foreach (['proxy', 'hosting', 'mobile'] as $k) {
        if (!empty($f[$k])) {
            $where[] = 'g.' . $k . ' = 1';
            $any = true;
        }
    }
    if (!$any) return [];
    return afq_rows('SELECT e.account_id, MIN(a.name) AS name, COUNT(*) AS addresses, MAX(e.last_used) AS last_used, MIN(g.isp) AS isp, MIN(g.city) AS city, '
        . 'MIN(g.country_code) AS country FROM afx_entries e JOIN afx_geo g ON g.address = e.value JOIN afx_accounts a ON a.id = e.account_id WHERE '
        . implode(' AND ', $where) . ' GROUP BY e.account_id ORDER BY last_used DESC, e.account_id ASC LIMIT ' . (AF_PLACE_ACCOUNTS + 1), $args);
}

// ---------------- the overview ----------------

function af_overview(): array
{
    af_guard();
    $o = [];
    $o['accounts'] = (int) afq_val('SELECT COUNT(*) FROM afx_accounts WHERE state = 0');
    $o['days'] = af_days_tiles();
    $o['new7'] = af_archive_on() ? (int) afq_val('SELECT COUNT(*) FROM afa_days WHERE is_first = 1 AND day >= ?', [af_day_add(af_today(), -6)])
        : (int) afq_val('SELECT COUNT(*) FROM afx_accounts WHERE state = 0 AND registered >= ?', [af_ago_dt(7)]);
    $o['addresses'] = (int) afq_val('SELECT COUNT(DISTINCT value) FROM afx_entries WHERE kind = ?', [AF_KIND_ADDRESS]);
    $o['places'] = (int) afq_val('SELECT COUNT(*) FROM afx_places WHERE accounts > 0');
    $o['watch'] = af_watch_count();
    $o['steam'] = afq_row("SELECT SUM(CASE WHEN steam IS NOT NULL AND steam <> '' THEN 1 ELSE 0 END) AS steam, SUM(CASE WHEN vac_bans > 0 THEN 1 ELSE 0 END) AS vac, "
        . 'SUM(CASE WHEN game_bans > 0 THEN 1 ELSE 0 END) AS game FROM afx_accounts WHERE state = 0') ?? [];
    $table = af_archive_on() ? 'afa_visits' : 'afx_visits';
    $o['vpn'] = afq_row('SELECT COUNT(*) AS n, SUM(CASE WHEN (v.flags & 3) <> 0 THEN 1 ELSE 0 END) AS vpn FROM ' . $table
        . ' v JOIN afx_accounts a ON a.id = v.account_id WHERE a.state <> 4 AND v.started >= ?', [af_ago_dt(30)]) ?? [];
    $o['weeks'] = af_new_weeks(12);
    return $o;
}

// new accounts a week (registered), the last $weeks weeks from Monday, oldest first: [first day => count]
function af_new_weeks(int $weeks): array
{
    af_guard();
    $today = af_today();
    $t = (int) af_unix($today . ' 00:00:00');
    $monday = $t - ((int) gmdate('N', $t) - 1) * 86400;
    $out = [];
    for ($i = $weeks - 1; $i >= 0; $i--) $out[gmdate('Y-m-d', $monday - $i * 7 * 86400)] = 0;
    $first = array_key_first($out);
    // counted by day in the database: one row per account costs tens of milliseconds at 100 000 accounts
    foreach (afq_rows('SELECT DATE(registered) AS d, COUNT(*) AS n FROM afx_accounts WHERE state = 0 AND registered >= ? GROUP BY DATE(registered)',
        [$first . ' 00:00:00']) as $r) {
        $d = (int) af_unix((string) $r['d'] . ' 00:00:00');
        $w = gmdate('Y-m-d', $d - ((int) gmdate('N', $d) - 1) * 86400);
        if (isset($out[$w])) $out[$w] += (int) $r['n'];
    }
    return $out;
}

// ---------------- days ----------------

// Played today, in 7 and in 30 days (unique accounts with a visit, the game's days), with yesterday and the 7 days
// before; from the days of the archive, or from last_played while it is off
function af_days_tiles(): array
{
    af_guard();
    $today = af_today();
    if (!af_archive_on()) {
        $n = static fn(string $from): int => (int) afq_val('SELECT COUNT(*) FROM afx_accounts WHERE state = 0 AND last_played >= ?', [$from . ' 00:00:00']);
        return ['today' => $n($today), 'd7' => $n(af_day_add($today, -6)), 'd30' => $n(af_day_add($today, -29)), 'yesterday' => null, 'prev7' => null, 'archive' => false];
    }
    $n = static fn(string $from, string $to): int => (int) afq_val('SELECT COUNT(DISTINCT account_id) FROM afa_days WHERE day >= ? AND day <= ?', [$from, $to]);
    return ['today' => $n($today, $today), 'd7' => $n(af_day_add($today, -6), $today), 'd30' => $n(af_day_add($today, -29), $today),
        'yesterday' => $n(af_day_add($today, -1), af_day_add($today, -1)), 'prev7' => $n(af_day_add($today, -13), af_day_add($today, -7)), 'archive' => true];
}

// The series of the chart: a day a bar (30 or 90 days) or a week a bar (12 months) from the sums of periods (afa_totals),
// the days without play as zero: [first day => accounts, new, visits, seconds]
function af_days_series(int $span): array
{
    af_guard();
    $today = af_today();
    $kind = $span > 92 ? 2 : 1;
    $first = $kind === 2 ? af_period_first(2, af_day_add($today, -364)) : af_day_add($today, -($span - 1));
    $out = [];
    for ($d = $first; $d <= $today; $d = af_day_add($d, $kind === 2 ? 7 : 1)) $out[$d] = ['accounts' => 0, 'new' => 0, 'visits' => 0, 'seconds' => 0];
    foreach (afq_rows('SELECT first_day, accounts, new_accounts, visits, seconds FROM afa_totals WHERE kind = ? AND first_day >= ? ORDER BY first_day', [$kind, $first]) as $r) {
        $d = substr((string) $r['first_day'], 0, 10);
        if (isset($out[$d])) $out[$d] = ['accounts' => (int) $r['accounts'], 'new' => (int) $r['new_accounts'], 'visits' => (int) $r['visits'], 'seconds' => (int) $r['seconds']];
    }
    return ['kind' => $kind, 'rows' => $out];
}

// the servers the Days tab may show one by one - the mapped servers of AntiFake 2.2.0 that mark the
// visits of the archive (af_state()['features']['masks']): AntiFake number => name
function af_days_servers(): array
{
    af_guard();
    $out = [];
    foreach (af_state()['servers'] as $id => $s) {
        if ($s['joined'] && !$s['retired'] && $s['modern'] && $id >= 1 && $id <= 15) $out[(int) $id] = $s['name'] !== '' ? $s['name'] : '#' . $id;
    }
    return $out;
}

// The chart of one server, live from afa_days (servers: the bit of each server a visit of that day was on): the accounts,
// the new ones, the visits and the time of each day of the last $span days (92 at most), and the first day a visit
// named its server ("since")
function af_days_series_server(int $span, int $server): array
{
    af_guard();
    $span = max(1, min(92, $span));
    $bit = 1 << (max(1, min(15, $server)) - 1);
    $today = af_today();
    $first = af_day_add($today, -($span - 1));
    $out = [];
    for ($d = $first; $d <= $today; $d = af_day_add($d, 1)) $out[$d] = ['accounts' => 0, 'new' => 0, 'visits' => 0, 'seconds' => 0];
    foreach (afq_rows('SELECT day, COUNT(*) AS accounts, SUM(is_first) AS new_accounts, SUM(visits) AS visits, SUM(seconds) AS seconds FROM afa_days '
        . 'WHERE day >= ? AND (servers & ?) <> 0 GROUP BY day', [$first, $bit]) as $r) {
        $d = substr((string) $r['day'], 0, 10);
        if (isset($out[$d])) $out[$d] = ['accounts' => (int) $r['accounts'], 'new' => (int) $r['new_accounts'], 'visits' => (int) $r['visits'], 'seconds' => (int) $r['seconds']];
    }
    $since = afq_val('SELECT MIN(day) FROM afa_days WHERE (servers & ?) <> 0', [$bit]);
    return ['kind' => 1, 'rows' => $out, 'since' => $since === null ? '' : substr((string) $since, 0, 10)];
}

// ---------------- groups ----------------

const AF_GROUP_PAIRS = 20000;   // the pairs worth a look read at most (the newest index; MAX_VERDICTS of the library)
const AF_GROUP_PAGE = 25;

// The groups of accounts: the connected parts of the graph of the pairs worth a look (the tab "Worth a look": the rules
// of the report, no decision "ignore" or "family"), the biggest first: [rows => [[accounts => [id => name], pairs,
// score (the highest)], ...], page, pages, cut (more pairs than were read)]
function af_groups(int $page = 1): array
{
    af_guard();
    $parent = [];
    $find = static function (int $x) use (&$parent): int {
        while ($parent[$x] !== $x) {
            $parent[$x] = $parent[$parent[$x]];
            $x = $parent[$x];
        }
        return $x;
    };
    [$sql, $args] = af_pairs_where('watch', []);
    $pairs = afq_rows('SELECT l.a, l.b, l.score' . $sql . ' ORDER BY l.score DESC LIMIT ' . (AF_GROUP_PAIRS + 1), $args);
    $cut = count($pairs) > AF_GROUP_PAIRS;
    $pairs = array_slice($pairs, 0, AF_GROUP_PAIRS);
    foreach ($pairs as $p) {
        foreach ([(int) $p['a'], (int) $p['b']] as $x) $parent[$x] ??= $x;
        $ra = $find((int) $p['a']);
        $rb = $find((int) $p['b']);
        if ($ra !== $rb) $parent[max($ra, $rb)] = min($ra, $rb);
    }
    $groups = [];
    foreach ($pairs as $p) {
        $r = $find((int) $p['a']);
        $groups[$r] ??= ['ids' => [], 'pairs' => 0, 'score' => 0];
        $groups[$r]['ids'][(int) $p['a']] = true;
        $groups[$r]['ids'][(int) $p['b']] = true;
        $groups[$r]['pairs']++;
        $groups[$r]['score'] = max($groups[$r]['score'], (int) $p['score']);
    }
    $groups = array_values(array_filter($groups, static fn(array $g): bool => count($g['ids']) >= 3));
    usort($groups, static fn(array $x, array $y): int => [count($y['ids']), $y['score']] <=> [count($x['ids']), $x['score']]);
    [$off, $pages, $page, $per] = paging(count($groups), $page, AF_GROUP_PAGE);
    $rows = array_slice($groups, $off, $per);
    $ids = [];
    foreach ($rows as $g) $ids = array_merge($ids, array_keys($g['ids']));
    $names = [];
    if ($ids) {
        foreach (afq_rows('SELECT id, name FROM afx_accounts WHERE id IN (' . afq_in($ids) . ')', $ids) as $r) $names[(int) $r['id']] = (string) $r['name'];
    }
    foreach ($rows as &$g) {
        $acc = [];
        foreach (array_keys($g['ids']) as $id) $acc[$id] = $names[$id] ?? '';
        ksort($acc);
        $g = ['accounts' => $acc, 'pairs' => $g['pairs'], 'score' => $g['score']];
    }
    unset($g);
    return ['rows' => $rows, 'page' => $page, 'pages' => $pages, 'cut' => $cut];
}

const AF_PERIOD_ORDER = ['period' => 'first_day', 'accounts' => 'accounts', 'new' => 'new_accounts', 'back' => 'back', 'visits' => 'visits', 'seconds' => 'seconds'];

// The table of periods (months, weeks, days) from afa_totals, newest first, 24 a page. avg: the accounts of a day of the
// period on average, from the sums of its days (an account that plays every day is one account of a month) - over the
// days the archive saw: of the period that runs up to today, of the first one from its first day.
function af_days_periods(int $kind, array $order, int $page): array
{
    af_guard();
    $total = (int) afq_val('SELECT COUNT(*) FROM afa_totals WHERE kind = ?', [$kind]);
    [$off, $pages, $page, $per] = paging($total, $page, 24);
    $rows = afq_rows('SELECT first_day, accounts, new_accounts, accounts - new_accounts AS back, visits, seconds, stale FROM afa_totals WHERE kind = ? ORDER BY '
        . table_order_sql($order, AF_PERIOD_ORDER, 'first_day DESC') . ' LIMIT ' . (int) $per . ' OFFSET ' . (int) $off, [$kind]);
    if ($kind === 1 || !$rows) return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    $days = $sum = [];
    foreach ($rows as $r) $days[] = substr((string) $r['first_day'], 0, 10);
    foreach (afq_rows('SELECT first_day, accounts FROM afa_totals WHERE kind = 1 AND first_day >= ? AND first_day <= ?', [min($days), af_period_last($kind, max($days))]) as $d) {
        $first = af_period_first($kind, substr((string) $d['first_day'], 0, 10));
        $sum[$first] = ($sum[$first] ?? 0) + (int) $d['accounts'];
    }
    $since = substr((string) afq_val('SELECT MIN(first_day) FROM afa_totals WHERE kind = 1'), 0, 10);
    foreach ($rows as $i => $r) {
        $first = $days[$i];
        $seen = (int) af_unix(min(af_period_last($kind, $first), af_today()) . ' 00:00:00') - (int) af_unix(max($first, $since) . ' 00:00:00');
        $rows[$i]['avg'] = ($sum[$first] ?? 0) / max(1, $seen / 86400 + 1);
    }
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
}

// Since when the data is there: the oldest day, the day from which no account has a gap of history cut before the
// archive (full_from), the accounts with such a gap, and the gaps of the worker's breaks (kind 2)
function af_days_meta(): array
{
    af_guard();
    $a = [];
    foreach (afq_rows('SELECT name, value, note FROM afa_state') as $r) $a[(string) $r['name']] = $r;
    $gap2 = afq_row('SELECT COUNT(DISTINCT account_id) AS accounts, MIN(from_day) AS from_day, MAX(to_day) AS to_day FROM afa_gaps WHERE kind = 2') ?? [];
    return ['since' => (string) (afq_val('SELECT MIN(day) FROM afa_days') ?? ''), 'full_from' => (string) ($a['full_from']['note'] ?? ''),
        'cut' => (int) ($a['cut_accounts']['value'] ?? 0), 'gap2' => $gap2, 'state' => $a];
}

// one account's days between two days: day => seconds, visits, servers
function af_account_days(int $id, string $from, string $to): array
{
    af_guard();
    $out = [];
    foreach (afq_rows('SELECT day, seconds, visits, servers FROM afa_days WHERE account_id = ? AND day >= ? AND day <= ? ORDER BY day', [$id, $from, $to]) as $r) {
        $out[substr((string) $r['day'], 0, 10)] = ['seconds' => (int) $r['seconds'], 'visits' => (int) $r['visits'], 'servers' => (int) $r['servers']];
    }
    return $out;
}

// the gaps of an account: kind 1 (history cut before the archive), kind 2 (a break of the worker)
function af_account_gaps(int $id): array
{
    af_guard();
    return afq_rows('SELECT kind, from_day, to_day FROM afa_gaps WHERE account_id = ? ORDER BY from_day', [$id]);
}

// Active days of the last 7, 30 and 365, the visits and the average visit of 12 months, the longest run of days, the
// first and the last day, and the day the data begins when it is less than a year (or after a gap)
function af_account_day_stats(int $id): array
{
    af_guard();
    $today = af_today();
    $days = array_keys(af_account_days($id, '0000-01-01', $today));
    $count = static fn(int $n): int => count(array_filter($days, static fn(string $d): bool => $d >= af_day_add($today, -($n - 1))));
    $run = 0;
    $best = 0;
    $prev = '';
    foreach ($days as $d) {
        $run = $prev !== '' && af_day_add($prev, 1) === $d ? $run + 1 : 1;
        $best = max($best, $run);
        $prev = $d;
    }
    $v = afq_row('SELECT COUNT(*) AS n, AVG(seconds) AS avg FROM afa_visits WHERE account_id = ? AND started >= ?', [$id, af_day_add($today, -364) . ' 00:00:00']) ?? [];
    $cut = afq_val('SELECT MAX(to_day) FROM afa_gaps WHERE account_id = ? AND kind = 1', [$id]);
    $first = $days ? $days[0] : '';
    $since = $cut ? af_day_add(substr((string) $cut, 0, 10), 1) : $first;
    return ['d7' => $count(7), 'd30' => $count(30), 'd365' => $count(365), 'visits' => (int) ($v['n'] ?? 0), 'avg' => (int) round((float) ($v['avg'] ?? 0)),
        'run' => $best, 'first' => $first, 'last' => $days ? end($days) : '', 'since' => $since, 'cut' => (bool) $cut,
        'short' => $since !== '' && $since > af_day_add($today, -364)];
}

const AF_GONE_MAX = 20;             // the removed accounts the System card names

// The accounts removed in the game (empty, or no longer in the source) whose archive waits for the consent on the server:
// ids, at most one more than the card names; $id: this account alone. Nothing is asked while nothing holds a removal, the
// worker carries it out itself then. $a: the rows of afa_state
function af_archive_gone(array $a, int $id = 0): array
{
    af_guard();
    $on = static fn(string $k): bool => (int) ($a[$k]['value'] ?? 0) > 0;
    // these three hold every removal; without them only a number that looks given anew waits
    $all = $on('pause_source') || $on('pause_holes') || $on('pause_accounts');
    if (!$all && !$on('held')) return [];
    return array_map('intval', array_column(afq_rows('SELECT a.account_id FROM afa_accounts a LEFT JOIN afx_accounts x ON x.id = a.account_id '
        // an index that is built anew does not hold every account yet
        . "WHERE (x.id IS NULL OR x.state = 1) AND EXISTS (SELECT 1 FROM afx_state WHERE name = 'full_at' AND value > 0)"
        . ($all ? '' : ' AND a.hold = 1') . ($id > 0 ? ' AND a.account_id = ' . $id : '') . ' ORDER BY a.account_id LIMIT ' . (AF_GONE_MAX + 1)), 'account_id'));
}

// the state of the archive for the System card: afa_state by name, the open pauses, the removed accounts that wait
function af_archive_status(): array
{
    af_guard();
    $a = [];
    try {
        foreach (afq_rows('SELECT name, value, note FROM afa_state') as $r) $a[(string) $r['name']] = $r;
    } catch (PDOException $e) {
        return ['ok' => false, 'state' => [], 'pauses' => [], 'gone' => []];
    }
    $pauses = [];
    foreach (AF_ARCHIVE_PAUSES as $p) {
        if ((int) ($a[$p]['value'] ?? 0) === 1) $pauses[$p] = (string) ($a[$p]['note'] ?? '');
    }
    return ['ok' => true, 'state' => $a, 'pauses' => $pauses, 'gone' => af_archive_gone($a), 'on' => af_archive_on()];
}

// ---------------- the journal and the system ----------------

// The journal: newest first, filters who, action, period (days), value (its HMAC: "who looked for address X")
function af_audit_rows(array $f, int $page, int $per = AF_PER_PAGE): array
{
    af_guard();
    $where = [];
    $args = [];
    if (($f['who'] ?? '') !== '') {
        $where[] = 'actor_name = ?';
        $args[] = (string) $f['who'];
    }
    if (($f['action'] ?? '') !== '') {
        $where[] = 'action = ?';
        $args[] = (string) $f['action'];
    }
    if ((int) ($f['days'] ?? 0) > 0) {
        $where[] = 'at_time >= ?';
        $args[] = time() - (int) $f['days'] * 86400;
    }
    if (($f['value'] ?? '') !== '') {
        // every way the value may be written; as it was typed: entries older than the one digest of af_audit
        $value = (string) $f['value'];
        $ways = array_values(array_unique([$value, strtoupper($value), ...af_steam_forms($value)]));
        $where[] = 'target_hash IN (' . afq_in($ways) . ')';
        array_push($args, ...array_map('af_audit_hash', $ways));
    }
    $sql = ' FROM afx_audit' . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
    $total = (int) afq_val('SELECT COUNT(*)' . $sql, $args);
    [$off, $pages, $page, $per] = paging($total, $page, $per);
    $rows = afq_rows('SELECT id, at_time, actor_type, actor_name, action, account_id, target_show, detail' . $sql . ' ORDER BY id DESC LIMIT ' . (int) $per
        . ' OFFSET ' . (int) $off, $args);
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per' => $per,
        'actors' => array_column(afq_rows('SELECT DISTINCT actor_name FROM afx_audit ORDER BY actor_name LIMIT 100'), 'actor_name')];
}

// the last jobs of the index (rebuild, verify, links, site)
function af_jobs_recent(int $n = 10): array
{
    af_guard();
    return afq_rows('SELECT id, kind, admin, created_at, done_at, result FROM afx_jobs ORDER BY id DESC LIMIT ' . (int) $n);
}

// A job for the worker (rebuild, verify, gaps_ack with its payload, gaps_unack): one open job of a kind at a
// time; the panel account may only add jobs
function af_job_add(string $kind, ?string $payload = null): bool
{
    af_guard();
    if (!in_array($kind, ['rebuild', 'verify', 'gaps_ack', 'gaps_unack'], true)) return false;
    if ((int) afq_val('SELECT COUNT(*) FROM afx_jobs WHERE kind = ? AND done_at IS NULL', [$kind]) > 0) return false;
    af_db()->prepare('INSERT INTO afx_jobs (kind, admin, created_at, payload) VALUES (?, ?, CURRENT_TIMESTAMP, ?)')
        ->execute([$kind, substr(admin_name(), 0, 64), $payload]);
    return true;
}

// the acceptance of the known gaps of the archive (afa_state gaps_ack, written by the worker) and who sent the
// job of it: ['upto' => the newest found_at accepted, 'at' => when (unix), 'admin' => ...]; null without one
function af_gaps_ack_state(array $a): ?array
{
    af_guard();
    if (!isset($a['gaps_ack'])) return null;
    $admin = '';
    try {
        $admin = (string) afq_val("SELECT admin FROM afx_jobs WHERE kind = 'gaps_ack' AND done_at IS NOT NULL AND result LIKE 'done:%' ORDER BY id DESC LIMIT 1");
    } catch (Throwable $e) {
        // the name is only a detail
    }
    return ['upto' => (string) $a['gaps_ack']['note'], 'at' => (int) $a['gaps_ack']['value'], 'admin' => $admin];
}

// accounts the index could not read (2) or write (3), and the demo recorders (4)
function af_accounts_in_state(int $state, int $limit = 50): array
{
    af_guard();
    return afq_rows('SELECT id, note, src_updated FROM afx_accounts WHERE state = ? ORDER BY id LIMIT ' . (int) $limit, [$state]);
}

// What the panel's account may do on each table, from its grants (MariaDB; the tests have no grants): table => [read,
// write], or null when the grants cannot be read
function af_table_rights(): ?array
{
    af_guard();
    $db = af_db();
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return null;
    try {
        $grants = $db->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        return null;
    }
    $out = [];
    foreach ($grants as $g) {
        if (!preg_match('/^GRANT (.+?) ON (\S+) TO /', (string) $g, $m)) continue;
        $privs = array_map('trim', explode(',', strtoupper(preg_replace('/\([^)]*\)/', '', $m[1]))));
        $on = str_replace('`', '', $m[2]);
        $table = str_contains($on, '.') ? substr($on, strpos($on, '.') + 1) : $on;
        $all = in_array('ALL PRIVILEGES', $privs, true);
        $out[$table] = ['read' => $all || in_array('SELECT', $privs, true), 'write' => $all || in_array('INSERT', $privs, true) || in_array('UPDATE', $privs, true)];
    }
    return $out;
}
