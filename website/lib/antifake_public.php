<?php
// "Last visitors" for everybody: the public set the background worker keeps in the
// website's database (zs_afpub_*), read on the website's own connection db(), never on the panel's. It holds no
// address, place, country, flag of a connection, computer, Steam account, AntiFake number or old name, and the list
// leaves out every account whose any matched profile (Steam, computer or only the name) belongs to someone who hides
// the part "activity" of the profile - for every viewer, the owner and the admins too (community_hidden_batch). The
// cache (60 s) holds only the list already filtered. Shown only while the worker says it may be (zs_afpub_state
// visitors: the switch and the settings of the game) and the switch of the site is on.
declare(strict_types=1);

require_once __DIR__ . '/profile_hide.php';

const AFPUB_CACHE = 60;
const AFPUB_PER_PAGE = 30;
const AFPUB_RATE = 120;      // requests a minute of one network on the public pages of AntiFake
const AFPUB_NOW = 120;       // a visit that still went on 2 minutes ago: "playing now"
const AFPUB_MIN_SECONDS = 300;
const AFPUB_SPANS = ['1', '7', '30', '0'];

function afpub_ready(): bool
{
    return has_table('zs_afpub_state') && has_table('zs_afpub_accounts') && has_table('zs_afpub_visits') && has_table('zs_afpub_profiles');
}

// zs_afpub_state as name => value (ready, visitors, rows, server_masks, arch_days, day_days, updated; address_days and
// visit_days: how long the game keeps them, 0 without a limit, missing while no game server says it). $fresh: the tests.
function afpub_state(bool $fresh = false): array
{
    static $state = null;
    if ($state !== null && !$fresh) return $state;
    $state = [];
    if (!afpub_ready()) return $state;
    foreach (rows('SELECT name, value FROM zs_afpub_state') as $r) $state[(string) $r['name']] = (int) $r['value'];
    return $state;
}

// the switches of the site the public pages need (data_dir/antifake.json; the panel saves it)
function afpub_site(): array
{
    static $site = null;
    if ($site !== null) return $site;
    $j = read_json_file(site_state_path('antifake.json'));
    $rows = $j['visitors_rows'] ?? 100;
    $span = (string) ($j['visitors_span'] ?? '7');
    return $site = ['pub_visitors' => ($j['pub_visitors'] ?? false) === true, 'rows' => is_int($rows) && $rows >= 10 && $rows <= 500 ? $rows : 100,
        'span' => in_array($span, AFPUB_SPANS, true) ? $span : '7', 'contact' => is_string($j['privacy_contact'] ?? null) ? mb_substr(trim($j['privacy_contact']), 0, 200) : '',
        'address_days' => is_int($j['privacy_address_days'] ?? null) ? max(0, $j['privacy_address_days']) : 0,
        'visit_days' => is_int($j['privacy_visit_days'] ?? null) ? max(0, $j['privacy_visit_days']) : 0, 'own_view' => ($j['own_view'] ?? false) === true,
        // the panel masks by default unless it was switched off (lib/antifake.php af_site_settings)
        'mask' => ($j['mask_default'] ?? true) !== false];
}

function afpub_visible(): bool
{
    return afpub_site()['pub_visitors'] && (afpub_state()['visitors'] ?? 0) === 1;
}

// the most rows the list shows: the site's limit, never more than the game's LastVisitsRows when it is known
function afpub_limit(): int
{
    $rows = afpub_site()['rows'];
    $game = afpub_state()['rows'] ?? 0;
    return $game > 0 ? min($rows, $game) : $rows;
}

// the cache of the filtered lists: APCu, else this request only
function afpub_cache(string $key, ?array $set = null): ?array
{
    static $mem = [];
    // with the generation of the hiding (lib/profile_hide.php): a profile hidden now is left out of the next answer
    $full = 'zitrostats.afpub.' . hash('sha256', ZS_ROOT) . '.' . profile_hide_gen() . '.' . $key;
    if ($set !== null) {
        $mem[$full] = $set;
        if (function_exists('apcu_enabled') && apcu_enabled()) apcu_store($full, $set, AFPUB_CACHE);
        return $set;
    }
    if (isset($mem[$full])) return $mem[$full];
    if (function_exists('apcu_enabled') && apcu_enabled()) {
        $hit = apcu_fetch($full);
        if (is_array($hit)) return $mem[$full] = $hit;
    }
    return null;
}

// The list of a period (days, 0 = all the set holds): one row an account - name, the last visit, its end, visits,
// time, the servers' mask, the profile (by Steam, else by the computer, as the game finds an account; a name alone is no
// link) - newest first, at most afpub_limit() rows, without the hidden ones and those who played less than AFPUB_MIN_SECONDS in
// the period.
function afpub_list(string $span): array
{
    if (!in_array($span, AFPUB_SPANS, true)) $span = '7';
    $key = 'list.' . $span . '.' . afpub_limit() . '.' . (afpub_state()['updated'] ?? 0);
    $hit = afpub_cache($key);
    if ($hit !== null) return $hit;
    $args = [];
    $where = '';
    if ($span !== '0') {
        $where = ' WHERE v.started >= ?';
        $args[] = gmdate('Y-m-d H:i:s', afpub_now() - (int) $span * 86400);
    }
    $limit = afpub_limit();
    // portions of a few more than shown, the hidden ones left out, until the list is full or the period has no more
    // accounts (at most 20 portions): many hidden ones at the top never empty the list
    $step = (int) ($limit * 2 + 50);
    $rows = [];
    for ($round = 0; $round < 20; $round++) {
        $part = rows('SELECT v.account_id, MAX(v.started) AS last_start, COUNT(*) AS visits, SUM(v.seconds) AS seconds FROM zs_afpub_visits v' . $where
            . ' GROUP BY v.account_id HAVING SUM(v.seconds) >= ' . AFPUB_MIN_SECONDS . ' ORDER BY last_start DESC, v.account_id ASC LIMIT ' . $step . ' OFFSET ' . ($round * $step), $args);
        $hidden = afpub_hidden_accounts(array_map(static fn(array $r): int => (int) $r['account_id'], $part));
        foreach ($part as $r) {
            if (!isset($hidden[(int) $r['account_id']])) $rows[] = $r;
        }
        if (count($rows) >= $limit || count($part) < $step) break;
    }
    $ids = array_map(static fn(array $r): int => (int) $r['account_id'], $rows);
    $names = [];
    $ends = [];
    $masks = [];
    $links = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        foreach (rows('SELECT account_id, name FROM zs_afpub_accounts WHERE account_id IN (' . $in . ')', $chunk) as $r) $names[(int) $r['account_id']] = (string) $r['name'];
        foreach (rows('SELECT account_id, started, seconds, servers FROM zs_afpub_visits WHERE account_id IN (' . $in . ')' . ($span !== '0' ? ' AND started >= ?' : ''),
            array_merge($chunk, $args)) as $v) {
            $id = (int) $v['account_id'];
            $masks[$id] = ($masks[$id] ?? 0) | (int) $v['servers'];
            $end = (int) afpub_unix((string) $v['started']) + (int) $v['seconds'];
            $ends[$id] = max($ends[$id] ?? 0, $end);
        }
        // of several profiles the one that played last
        foreach (rows('SELECT p.account_id, p.server_id, p.profile_id FROM zs_afpub_profiles p JOIN zs_players z ON z.server_id = p.server_id AND z.profile_id = p.profile_id
            WHERE p.how IN (1, 2) AND p.account_id IN (' . $in . ') ORDER BY p.how, z.last_seen DESC, p.server_id, p.profile_id', $chunk) as $p) {
            $links[(int) $p['account_id']] = $links[(int) $p['account_id']] ?? [(int) $p['server_id'], (int) $p['profile_id']];
        }
    }
    $now = afpub_now();
    $out = [];
    foreach ($rows as $r) {
        $id = (int) $r['account_id'];
        if (!isset($names[$id])) continue;
        $out[] = ['name' => $names[$id], 'last' => (string) $r['last_start'], 'now' => afpub_clock_known() && ($ends[$id] ?? 0) >= $now - AFPUB_NOW, 'visits' => (int) $r['visits'],
            'seconds' => (int) $r['seconds'], 'servers' => $masks[$id] ?? 0, 'profile' => $links[$id] ?? null];
        if (count($out) >= $limit) break;
    }
    return afpub_cache($key, $out);
}

// The accounts to leave out: any profile matched to them (every how) whose owner hides "activity"
function afpub_hidden_accounts(array $ids): array
{
    if (!$ids) return [];
    $by = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        foreach (rows('SELECT account_id, server_id, profile_id FROM zs_afpub_profiles WHERE account_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk) as $p) {
            $by[(int) $p['server_id']][(int) $p['profile_id']][] = (int) $p['account_id'];
        }
    }
    $hide = [];
    foreach ($by as $sid => $profiles) {
        foreach (community_hidden_batch($sid, array_keys($profiles)) as $pid => $parts) {
            if (!isset($parts['activity'])) continue;
            foreach ($profiles[$pid] ?? [] as $acc) $hide[$acc] = true;
        }
    }
    return $hide;
}

// the clock of the game's dates of the set (the worker writes them as the game did): the database's clock with the
// offset of the game's clock the worker measured and published (clock_offset; 0 while it is not known)
function afpub_now(): int
{
    static $now = null;
    if ($now === null) {
        $t = afpub_unix((string) val('SELECT NOW()'));
        $now = ($t ?? time()) + (int) (afpub_state()['clock_offset'] ?? 0);
    }
    return $now;
}

// "playing now" only on a measured clock: without it a visit ended minutes ago could look current, or a current one
// gone
function afpub_clock_known(): bool
{
    return !empty(afpub_state()['clock_known']);
}

function afpub_unix(string $dt): ?int
{
    if (!preg_match('/^(\d{4})-(\d\d)-(\d\d)[ T](\d\d):(\d\d):(\d\d)/', $dt, $m)) return null;
    return gmmktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[3], (int) $m[1]);
}

// The servers of a visit as their names (AntiFake 2.2.0 marks visits; MysqlServerId = the bit): the ZitroStats servers
// the map of the panel gives that AntiFake server - the worker publishes the map (zs_afpub_state
// 'map'); while there is none, the ZitroStats server whose number is the bit. An AntiFake server no ZitroStats server
// maps: #N.
function afpub_server_names(int $mask): array
{
    $names = [];
    $servers = cfg('servers', []);
    $map = afpub_map();
    for ($bit = 1; $bit <= 16; $bit++) {
        if (!($mask & (1 << ($bit - 1)))) continue;
        $zs = $map === null ? [$bit] : array_keys($map, $bit, true);
        if (!$zs) $names[] = '#' . $bit;
        foreach ($zs as $z) $names[] = (string) ($servers[$z] ?? ('#' . $z));
    }
    return array_values(array_unique($names));
}

// the map the worker published: ZitroStats server => AntiFake server, null while it has published none
function afpub_map(): ?array
{
    static $map = false;
    if ($map !== false) return $map;
    $map = null;
    if (!afpub_ready()) return $map;
    $note = val('SELECT note FROM zs_afpub_state WHERE name = ?', ['map']);
    if ($note === null) return $map;
    $map = [];
    foreach (explode(',', (string) $note) as $p) {
        if (preg_match('/^(\d{1,6}):(\d{1,6})$/D', $p, $m)) $map[(int) $m[1]] = (int) $m[2];
    }
    return $map;
}

// the table of the list (the card of the server page and the page of its own)
function afpub_table(array $rows, int $from = 0): string
{
    $masks = (afpub_state()['server_masks'] ?? 0) === 1;
    $out = '<div class="scroll"><table class="list stack-sm afpub-list"><thead><tr><th class="r">#</th><th>' . h(t('af_pub_col_player')) . '</th><th>' . h(t('af_pub_col_last'))
        . '</th><th class="r">' . h(t('af_pub_col_visits')) . '</th><th class="r">' . h(t('af_pub_col_time')) . '</th>' . ($masks ? '<th>' . h(t('af_pub_col_server')) . '</th>' : '')
        . '</tr></thead><tbody>';
    foreach ($rows as $i => $r) {
        $name = h($r['name']);
        if ($r['profile'] !== null) $name = '<a href="' . h(url(['s' => $r['profile'][0], 'p' => 'player', 'id' => $r['profile'][1]])) . '">' . $name . '</a>';
        $age = max(0, afpub_now() - (int) afpub_unix($r['last']));
        $when = $r['now'] ? '<span class="badge ok">' . h(t('af_pub_now')) . '</span>' : '<span title="' . h(substr($r['last'], 0, 16)) . '">' . h(soc_ago(time() - $age)) . '</span>';
        $out .= '<tr><td class="r cell-rank">' . ($from + $i + 1) . '</td><td class="cell-main">' . $name . '</td><td>' . $when . '</td><td class="r">' . fmt_num($r['visits'])
            . '</td><td class="r">' . h(fmt_hours($r['seconds'])) . '</td>' . ($masks ? '<td>' . h(implode(' · ', afpub_server_names((int) $r['servers']))) . '</td>' : '') . '</tr>';
    }
    return $out . '</tbody></table></div>';
}

// The card of the server page: 10 rows and the link to the whole list; nothing while the list may not be shown
function afpub_card(): string
{
    if (!afpub_visible()) return '';
    $span = afpub_site()['span'];
    $rows = array_slice(afpub_list($span), 0, 10);
    $title = t((afpub_state()['server_masks'] ?? 0) === 1 ? 'af_pub_title' : 'af_pub_title_old');
    return '<section class="card afpub-card"><h2>' . site_icon('recent') . h($title) . '</h2>'
        . ($rows ? afpub_table($rows) : '<p class="dim">' . h(t('af_pub_empty')) . '</p>')
        . '<p class="dim small">' . h(t('af_pub_note')) . ' <a href="' . h(url(['p' => 'visitors'])) . '">' . h(t('af_pub_all')) . '</a></p></section>';
}

// ---------------- "My AntiFake data" ----------------
// Off by default. The page never opens a connection of AntiFake: it inserts an ask (the person's key and the profiles
// of the sign-in) and shows the answer the worker prepares for 10 minutes - only the accounts linked to those profiles
// by Steam, only the parts the game lets the player see of himself, the addresses masked.

const AFPUB_OWN_SITE_MINUTE = 30;   // asks of the whole site a minute
const AFPUB_OWN_PERSON_HOUR = 3;    // asks of one person an hour
const AFPUB_OWN_DOWN = 600;         // seconds without a sign of the worker (it writes "updated" every minute): it stands still
const AFPUB_OWN_PATIENCE = 180;     // seconds an open ask refreshes the page

function afpub_own_ready(): bool
{
    return afpub_ready() && has_table('zs_afpub_own_asks') && has_table('zs_afpub_own');
}

// the switch of the panel, the tables, and the worker answering asks (zs_afpub_state own)
function afpub_own_on(): bool
{
    return afpub_site()['own_view'] && afpub_own_ready() && (afpub_state()['own'] ?? 0) === 1;
}

// nobody answers an ask: the worker stands still
function afpub_own_down(): bool
{
    return time() - (afpub_state()['updated'] ?? 0) > AFPUB_OWN_DOWN;
}

// The ask of the signed-in person ($user: player_current(), $viewer: community_viewer()): '' when it went in, else why
// not. The profiles come from the session only, never from the request.
function afpub_own_ask(?array $user, ?array $viewer): string
{
    if ($user === null || $viewer === null || !afpub_own_on()) return t('af_own_off');
    if (afpub_own_down()) return t('af_own_down');
    $profiles = afpub_own_profiles($user);
    if ($profiles === '') return t('af_own_none');
    $owner = (string) $viewer['owner'];
    if ((int) val('SELECT COUNT(*) FROM zs_afpub_own_asks WHERE created_at > NOW() - INTERVAL 1 MINUTE') >= AFPUB_OWN_SITE_MINUTE) return t('af_own_busy');
    if ((int) val('SELECT COUNT(*) FROM zs_afpub_own_asks WHERE owner = UNHEX(?) AND created_at > NOW() - INTERVAL 1 HOUR', [$owner]) >= AFPUB_OWN_PERSON_HOUR) {
        return t('af_own_limit', AFPUB_OWN_PERSON_HOUR);
    }
    q('INSERT INTO zs_afpub_own_asks (owner, profiles, created_at) VALUES (UNHEX(?), ?, NOW())', [$owner, $profiles]);
    return '';
}

// The profiles of the sign-in for an ask: "server:profile,...", 20 at most and whole entries only within the 255
// characters of zs_afpub_own_asks.profiles - a value cut by the column would name another profile
function afpub_own_profiles(array $user): string
{
    $out = [];
    $len = 0;
    foreach ((array) ($user['profiles'] ?? []) as $p) {
        if (!is_array($p) || !isset($p['server_id'], $p['profile_id'])) continue;
        $one = (int) $p['server_id'] . ':' . (int) $p['profile_id'];
        if (isset($out[$one])) continue;
        if (count($out) >= 20 || $len + strlen($one) + ($out ? 1 : 0) > 255) break;
        $len += strlen($one) + ($out ? 1 : 0);
        $out[$one] = true;
    }
    return implode(',', array_keys($out));
}
