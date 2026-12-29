<?php
// the fight log on the website. The library writes one row a death of a player by a
// player into zs_fights (the summary in columns, what !lastfight shows of it in the binary column detail, format 1),
// its counters into zs_fight_state and what happened to an account since into zs_fight_accounts; the website reads
// them on its own connection with SELECT only. fl_unpack() decodes the detail (the reference is FlUnpack of
// source_dll/zs_fightlog.pas; tests/website/fixtures/fightlog holds records of the real packer). The rules of privacy:
// a player whose owner hides the part "statistics" or "activity" of his profile is "a hidden player" without a name
// or a link on every list, card and fight page, for every viewer - the owner and the admins too - because the lists
// are cached for everybody (community_hidden_batch); his own card "Fights" goes from his profile for the
// others. An account of an old fight follows zs_fight_accounts (merged, detached, a name removed on request); an
// account that is gone keeps the stored name without a link. The log holds no address and no identifier of a
// computer or of Steam.
declare(strict_types=1);

require_once __DIR__ . '/profile_hide.php';

const FL_FORMAT = 1;
const FL_ROW_COST = 400;           // bytes a row and its keys take beside its detail (the library's FL_ROW_COST)
const FL_BUDGET_SHARE = 0.70;      // of MaxSizeMB the counted bytes may fill before the oldest fights go
const FL_RATE = 120;               // requests a minute of one network on the pages of the fight log
const FL_CACHE = 30;               // seconds a list is kept (the same for every viewer)
const FL_SUM_CACHE = 900;          // seconds the sums of the maps are kept
const FL_LIST_ROWS = 30;           // a page of the server's list
const FL_CARD_ROWS = 20;           // the card of a profile
const FL_SERVER_CARD_ROWS = 5;     // the card of the server page
const FL_WINDOW = 5000;            // fight numbers one filtered page of the server's list looks through at most
const FL_CARD_SCAN = 300;          // fights of a player one filtered page of his card looks through at most
const FL_CHOICES = 200;            // his newest fights the choices of the filters of his card come from
const FL_CHAIN = 64;               // steps of a chain of merges followed (each one later than the one before)
const FL_OPS_MAX = 50000;          // operations on accounts read at most (those that still cover a fight)
const FL_NOTE_CHARS = 31;          // characters of a note of the HUD the game keeps (TLfEvent.Text of zs_fight.pas)
const FL_TICKS = 60;               // ticks a second
const FL_PX_PER_M = 14.0;          // pixels a metre, as Soldat shows the distance of a kill

// the detail: kinds of events, players, weapons, zones (FLE_*, FL_WHO_*, FL_WEAPON_*, FLP_* of zs_fightlog.pas). Stored
// too, but nothing here asks for them: event 2 = a hit of the victim, player 255 = nobody, weapon 255 = the fists,
// player flag 2 = of the victim's team, row kind 1 = killed by an enemy
const FLE_TAKEN = 1;               // a hit on the victim
const FLE_KILL = 3;                // the victim killed somebody
const FLE_NOTE = 4;                // a note of his HUD: points, an assist, a feat
const FL_WHO_OTHER = 254;          // a player past the 16th
const FL_WEAPON_NONE = 254;
const FL_ZONE_NONE = 255;
const FLP_BOT = 1;
const FLP_KILLER = 4;
const FLP_ASSIST = 8;
// the flags of an event (LFF_* of zs_fight.pas)
const FLV_SELF = 1;
const FLV_MATE = 2;
const FLV_LETHAL = 4;
const FLV_AFTER = 8;               // the shooter was dead already
const FLV_DIST_EST = 16;           // distance and flight worked out from the bullet
const FLV_VEST = 32;
const FLV_ZONE_EST = 64;
const FLV_BOT = 128;
// the flags and kinds of a row
const FLF_COUNTED = 1;
const FLF_AFTER = 2;
const FLF_DIST_EST = 4;
const FLF_ZONE_EST = 8;
const FLF_VEST = 16;
const FLF_BOTS = 32;
const FLK_TEAM = 2;
const FLK_LEFT = 5;
// Soldat's weapon numbers and the names of lib/stats.php (WEAPON_NAMES); 52 is the cluster, 53 the thrown knife
const FL_WEAPONS = [0 => 'socom', 1 => 'deagle', 2 => 'mp5', 3 => 'ak', 4 => 'aug', 5 => 'spas', 6 => 'ruger', 7 => 'm79', 8 => 'barrett',
    9 => 'minimi', 10 => 'minigun', 11 => 'knife', 12 => 'saw', 13 => 'law', 14 => 'flamer', 15 => 'bow', 16 => 'flamebow', 30 => 'statgun',
    50 => 'nade', 51 => 'cluster', 52 => 'cluster', 53 => 'knife', 255 => 'fists'];
// the columns of a list (never the detail)
const FL_LIST_COLS = 'fight_id, at_time, map_name, victim_id, victim_name, killer_id, killer_name, kind, weapon, flags, zone, dist_px, flight_ms, dodge, lost, gained';

// ---------------- the decoder ----------------

function fl_i16(int $v): int
{
    return $v >= 0x8000 ? $v - 0x10000 : $v;
}

function fl_i32(int $v): int
{
    return $v >= 0x80000000 ? $v - 0x100000000 : $v;
}

// The detail of a row: 0 a record of format 1 (into $d), 1 damaged (cut short, bytes past its end, an unknown kind of
// event), 2 written by a newer version of the library. $d: ver, flags (1 = more than 16 players took part), before_s,
// after_s, from_dt, end_dt (ticks from the death), players (account, flags FLP_*, name), events oldest first - a hit or
// a kill: kind, who (a player; 254 another one, 255 none), dt, span, count, weapon, flags (FLV_*), last_zone, zones
// (head, body, legs, unknown), damage and health (tenths), dist (px), flight (ms), speed (tenths of m/s; 65535 for
// unknown), dodge (the class of LfDodgeClass); a note: kind, dt, points, text. Texts stay as written (UTF-8).
function fl_unpack(string $data, ?array &$d = null): int
{
    $d = null;
    $len = strlen($data);
    if ($len < 10) return 1;
    $h = unpack('Cver/Cflags/Cplayers/Cevents/Cbefore/Cafter/vfrom/vend', $data);
    if ($h['ver'] !== FL_FORMAT) return 2;
    $out = ['ver' => $h['ver'], 'flags' => $h['flags'], 'before_s' => $h['before'], 'after_s' => $h['after'], 'from_dt' => fl_i16($h['from']),
        'end_dt' => fl_i16($h['end']), 'players' => [], 'events' => []];
    $p = 10;
    for ($k = 0; $k < $h['players']; $k++) {
        if ($p + 6 > $len) return 1;
        $a = unpack('Vaccount/Cflags/Clen', $data, $p);
        $p += 6;
        if ($p + $a['len'] > $len) return 1;
        $out['players'][] = ['account' => fl_i32($a['account']), 'flags' => $a['flags'], 'name' => (string) substr($data, $p, $a['len'])];
        $p += $a['len'];
    }
    for ($k = 0; $k < $h['events']; $k++) {
        if ($p + 1 > $len) return 1;
        $kind = ord($data[$p]);
        if ($kind === FLE_NOTE) {
            if ($p + 8 > $len) return 1;
            $n = unpack('Ckind/Clen/vdt/Vpoints', $data, $p);
            $p += 8;
            if ($p + $n['len'] > $len) return 1;
            $out['events'][] = ['kind' => FLE_NOTE, 'dt' => fl_i16($n['dt']), 'points' => fl_i32($n['points']), 'text' => (string) substr($data, $p, $n['len'])];
            $p += $n['len'];
            continue;
        }
        if ($kind < FLE_TAKEN || $kind > FLE_KILL || $p + 26 > $len) return 1;
        $e = unpack('Ckind/Cwho/vdt/vspan/vcount/Cweapon/Cflags/Clast/Cz0/Cz1/Cz2/Cz3/vdamage/vhealth/vdist/vflight/vspeed/Cdodge', $data, $p);
        $p += 26;
        $out['events'][] = ['kind' => $e['kind'], 'who' => $e['who'], 'dt' => fl_i16($e['dt']), 'span' => $e['span'], 'count' => $e['count'],
            'weapon' => $e['weapon'], 'flags' => $e['flags'], 'last_zone' => $e['last'], 'zones' => [$e['z0'], $e['z1'], $e['z2'], $e['z3']],
            'damage' => $e['damage'], 'health' => $e['health'], 'dist' => $e['dist'], 'flight' => $e['flight'], 'speed' => $e['speed'], 'dodge' => $e['dodge']];
    }
    if ($p !== $len) return 1;
    $d = $out;
    return 0;
}

// ---------------- the state of a server ----------------

// The counters of a server (zs_fight_state), null while the tables are not there (or not readable: before the
// second pass of the grants) or the server never wrote its row
function fl_state(int $sid): ?array
{
    static $memo = [];
    if (array_key_exists($sid, $memo)) return $memo[$sid];
    if (!has_table('zs_fights') || !has_table('zs_fight_state') || !has_table('zs_fight_accounts')) return $memo[$sid] = null;
    $r = row('SELECT enabled, fights, bytes, oldest_id, oldest_at, newest_id, newest_at, lost, keep_days, limit_mb FROM zs_fight_state WHERE server_id = ?', [$sid]);
    return $memo[$sid] = $r;
}

// the log of the server can be shown: it is on, or it was and kept fights (switched off, the fights written before stay)
function fl_on(int $sid): bool
{
    $s = fl_state($sid);
    return $s !== null && ((int) $s['enabled'] === 1 || (int) $s['fights'] > 0);
}

// what the library counts of the size, in MB (its own formula: the bytes of the details and FL_ROW_COST a row)
function fl_used_mb(array $s): float
{
    return ((int) $s['bytes'] + (int) $s['fights'] * FL_ROW_COST) / 1048576;
}

// ---------------- the fights of a map, in sum ----------------

const FL_SUM_WINDOW = 50000;        // the newest fights of the server a sum reads (the primary key, no scan of all)
const FL_SUM_MIN = 20;              // fewer fights than this show no distribution
const FL_DIST_EDGES = [0, 5, 10, 20, 30, 50, 75, 100];   // metres

// How far and where the fights of a map ended among the newest FL_SUM_WINDOW of the server: the distances in
// FL_DIST_EDGES (measured and estimated apart, none = unknown) and the zone of the last hit (head, body, legs; estimated
// apart; not told and none together). Null without the log or a fight there. With APCu the fights are read once for all
// the maps together, else for this map alone.
function fl_map_sum(int $sid, string $map): ?array
{
    $s = fl_state($sid);
    if ($s === null || (int) $s['fights'] <= 0) return null;
    $newest = (int) ($s['newest_id'] ?? 0);
    $map = mb_strtolower($map);
    if (!function_exists('apcu_enabled') || !apcu_enabled()) return fl_map_sums($sid, $newest, $map)[$map] ?? null;
    $kept = fl_cache('sums.' . $sid);
    // after a reset of the log the oldest fight is newer than all of the kept ones
    if ($kept === null || (int) $s['oldest_id'] > $kept['newest']) {
        $kept = fl_cache('sums.' . $sid, ['newest' => $newest, 'maps' => fl_map_sums($sid, $newest)], FL_SUM_CACHE);
    }
    return $kept['maps'][$map] ?? null;
}

// the sums of the maps (in small letters) with FL_SUM_MIN fights or more, or of the one asked for
function fl_map_sums(int $sid, int $newest, ?string $map = null): array
{
    $args = [$sid, max(0, $newest - FL_SUM_WINDOW)];
    if ($map !== null) $args[] = $map;
    // where in FL_DIST_EDGES a distance falls, -1 = not known
    $edge = 'CASE WHEN dist_px < 0 OR dist_px >= 65535 THEN -1';
    foreach (array_reverse(FL_DIST_EDGES, true) as $i => $metres) $edge .= ' WHEN dist_px >= ' . (int) ($metres * FL_PX_PER_M) . ' THEN ' . $i;
    $sums = [];
    foreach (rows("SELECT map_name, zone, flags & " . (FLF_DIST_EST | FLF_ZONE_EST) . " AS est, $edge END AS edge, COUNT(*) AS n FROM zs_fights
        WHERE server_id = ? AND fight_id > ?" . ($map !== null ? ' AND map_name = ?' : '') . ' GROUP BY map_name, zone, est, edge', $args) as $r) {
        $name = mb_strtolower((string) $r['map_name']);
        $sums[$name] ??= ['n' => 0, 'dist' => array_fill(0, count(FL_DIST_EDGES), [0, 0]), 'dist_unknown' => 0,
            'zones' => ['m' => [0, 0, 0], 'e' => [0, 0, 0], 'unknown' => 0]];
        ['n' => $n, 'est' => $est, 'edge' => $at, 'zone' => $zone] = array_map('intval', $r);
        $sums[$name]['n'] += $n;
        if ($at < 0) $sums[$name]['dist_unknown'] += $n;
        else $sums[$name]['dist'][$at][($est & FLF_DIST_EST) !== 0 ? 1 : 0] += $n;
        if ($zone >= 0 && $zone <= 2) $sums[$name]['zones'][($est & FLF_ZONE_EST) !== 0 ? 'e' : 'm'][$zone] += $n;
        else $sums[$name]['zones']['unknown'] += $n;
    }
    return array_filter($sums, static fn(array $s): bool => $s['n'] >= FL_SUM_MIN);
}

// the card of the sum: the distances as bars (the estimated part lighter) and the zones of the last hit on a figure
function fl_map_sum_card(array $s): string
{
    if ($s['n'] < FL_SUM_MIN) return '';
    $out = '<section class="card fl-sum" id="fight-sum"><h2>' . site_icon('target') . h(t('fls_title')) . ' <span class="dim small">' . h(t('fls_count', fmt_num($s['n']))) . '</span></h2><div class="fl-sum-grid">';
    // the distances
    $peak = 1;
    foreach ($s['dist'] as [$m, $e]) $peak = max($peak, $m + $e);
    $out .= '<figure class="fl-dist"><figcaption>' . h(t('fls_dist')) . '</figcaption><div class="bars">';
    $edges = FL_DIST_EDGES;
    foreach ($s['dist'] as $i => [$m, $e]) {
        $label = isset($edges[$i + 1]) ? $edges[$i] . '–' . $edges[$i + 1] . ' m' : $edges[$i] . '+ m';
        $out .= '<div class="bar-row fl-dist-row"><span>' . h($label) . '</span><span class="fl-dist-bar" role="img" aria-label="' . h(t('fls_dist_aria', $m + $e, $e)) . '">'
            . '<svg viewBox="0 0 100 12" preserveAspectRatio="none" aria-hidden="true"><rect class="m" width="' . round(100 * $m / $peak, 1) . '" height="12"/>'
            . '<rect class="e" x="' . round(100 * $m / $peak, 1) . '" width="' . round(100 * $e / $peak, 1) . '" height="12"/></svg></span><span>' . fmt_num($m + $e) . '</span></div>';
    }
    $out .= '</div><p class="dim small"><i class="fl-key m"></i>' . h(t('fls_measured')) . ' <i class="fl-key e"></i>' . h(t('fls_estimated'))
        . ($s['dist_unknown'] > 0 ? ' · ' . h(t('fls_dist_unknown', fmt_num($s['dist_unknown']))) : '') . '</p></figure>';
    // the zones of the last hit
    $z = $s['zones'];
    $told = array_sum($z['m']) + array_sum($z['e']);
    if ($told >= FL_SUM_MIN) {
        $share = static fn(int $i): float => ($z['m'][$i] + $z['e'][$i]) / max(1, $told);
        $alpha = static fn(int $i): string => (string) round(0.18 + 0.82 * $share($i), 2);
        $pct = static fn(int $i): string => fmt_num(100 * $share($i), 1) . '%';
        $out .= '<figure class="fl-zones"><figcaption>' . h(t('fls_zones')) . '</figcaption><div class="fl-zones-body">'
            . '<svg viewBox="0 0 80 180" role="img" aria-label="' . h(t('fls_zones_aria', $pct(0), $pct(1), $pct(2))) . '">'
            . '<circle cx="40" cy="22" r="16" class="z" fill-opacity="' . $alpha(0) . '"/>'
            . '<rect x="22" y="42" width="36" height="58" rx="9" class="z" fill-opacity="' . $alpha(1) . '"/>'
            . '<rect x="8" y="46" width="11" height="48" rx="5" class="z arm" fill-opacity="' . $alpha(1) . '"/><rect x="61" y="46" width="11" height="48" rx="5" class="z arm" fill-opacity="' . $alpha(1) . '"/>'
            . '<rect x="24" y="104" width="14" height="70" rx="6" class="z" fill-opacity="' . $alpha(2) . '"/><rect x="42" y="104" width="14" height="70" rx="6" class="z" fill-opacity="' . $alpha(2) . '"/>'
            . '</svg><table class="list compact"><tbody>';
        foreach ([0, 1, 2] as $i) {
            $out .= '<tr><td>' . h(first_upper(t('fl_zone_' . $i))) . '</td><td class="r mono">' . h($pct($i)) . '</td><td class="r dim">' . fmt_num($z['m'][$i] + $z['e'][$i])
                . ($z['e'][$i] > 0 ? ' <span title="' . h(t('fls_estimated')) . '">(~' . fmt_num($z['e'][$i]) . ')</span>' : '') . '</td></tr>';
        }
        $out .= '</tbody></table></div><p class="dim small">' . h(t('fls_zones_note')) . ($z['unknown'] > 0 ? ' · ' . h(t('fls_zone_unknown', fmt_num($z['unknown']))) : '') . '</p></figure>';
    }
    return $out . '</div></section>';
}

// ---------------- accounts, names and privacy ----------------

// The operations on accounts of a server that still cover a fight of the table (upto_fight >= its oldest fight), once
// a request, the oldest first, by account: ['one' => [account => [[first, last, upto, new, hide, done], ...]], 'range' =>
// the rows of more than one account, 'hide' => every row of a name removed on request (few; read whole), 'more' =>
// the list stops at FL_OPS_MAX rows: a search that finds nothing in it is no answer]
function fl_account_ops(int $sid): array
{
    static $memo = [];
    if (!isset($memo[$sid])) {
        $ops = ['one' => [], 'range' => [], 'hide' => [], 'more' => false];
        $from = (int) (fl_state($sid)['oldest_id'] ?? 0);
        $n = 0;
        foreach (rows('SELECT first_id, last_id, upto_fight, new_id, hide_name, done FROM zs_fight_accounts WHERE server_id = ? AND upto_fight >= ? ORDER BY upto_fight, first_id LIMIT ' . (FL_OPS_MAX + 1), [$sid, $from]) as $r) {
            if (++$n > FL_OPS_MAX) {
                $ops['more'] = true;
                break;
            }
            $op = [(int) $r['first_id'], (int) $r['last_id'], (int) $r['upto_fight'], (int) $r['new_id'], (int) $r['hide_name'] === 1, (int) $r['done'] === 1];
            if ($op[0] === $op[1]) $ops['one'][$op[0]][] = $op;
            else $ops['range'][] = $op;
        }
        if ($ops['more']) {
            foreach (rows('SELECT first_id, last_id, upto_fight, new_id, hide_name FROM zs_fight_accounts WHERE server_id = ? AND hide_name = 1 AND upto_fight >= ?', [$sid, $from]) as $r) {
                $ops['hide'][] = [(int) $r['first_id'], (int) $r['last_id'], (int) $r['upto_fight'], 0, true];
            }
        } else {
            foreach (array_merge(array_merge([], ...array_values($ops['one'])), $ops['range']) as $op) {
                if ($op[4]) $ops['hide'][] = $op;
            }
        }
        $memo[$sid] = $ops;
    }
    return $memo[$sid];
}

// The account an account of fight $fight is today: [account, how] - 'ok' (the account, maybe merged
// into another one), 'none' (written without an account or a bot; a negative number is an account detached by a
// reset), 'gone' (detached by a reset: the stored name, no link), 'removed' (the name removed on request: "deleted
// player"), 'unresolved' (the chain is longer than FL_CHAIN or the list of operations stops short: no link). A row
// that removed the name wins over any other row of the same fights; else the first row: first_id <= A <= last_id
// and upto_fight >= the fight, the next ones after the one followed. $column: the account stands in victim_id or
// killer_id, where the library has written the finished operations (done) already; the fight's detail keeps the
// accounts as they were.
function fl_resolve(int $sid, int $account, int $fight, bool $column = false): array
{
    if ($account <= 0) return [0, 'none'];
    $ops = fl_account_ops($sid);
    $after = $fight - 1;
    for ($step = 0; $step < FL_CHAIN; $step++) {
        foreach ($ops['hide'] as $op) {
            if ($op[2] > $after && $op[0] <= $account && $account <= $op[1]) return [0, 'removed'];
        }
        $hit = null;
        foreach ($ops['one'][$account] ?? [] as $op) {
            if ($op[2] > $after && !($column && $op[5])) {
                $hit = $op;
                break;
            }
        }
        foreach ($ops['range'] as $op) {
            if ($hit !== null && $op[2] >= $hit[2]) break;
            if ($op[2] > $after && $op[0] <= $account && $account <= $op[1] && !($column && $op[5])) {
                $hit = $op;
                break;
            }
        }
        if ($hit === null) return $ops['more'] ? [0, 'unresolved'] : [$account, 'ok'];
        if ($hit[3] <= 0) return [0, 'gone'];
        $account = $hit[3];
        $after = $hit[2];
    }
    return [0, 'unresolved'];
}

// The accounts of the server among $ids that exist, as [id => 'link' | 'hidden']; a hidden one belongs to someone who
// hides the statistics or the activity of his profile - for every viewer (community_hidden_batch has no exception for
// the owner or the admins). An account that is not there is left out: its stored name is shown without a link.
function fl_account_states(int $sid, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
    if (!$ids || !has_table('zs_players')) return [];
    $out = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        foreach (rows('SELECT profile_id FROM zs_players WHERE server_id = ? AND profile_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')',
            array_merge([$sid], $chunk)) as $r) {
            $out[(int) $r['profile_id']] = 'link';
        }
    }
    foreach (community_hidden_batch($sid, array_keys($out)) as $pid => $parts) {
        if (isset($parts['stats']) || isset($parts['activity'])) $out[(int) $pid] = 'hidden';
    }
    return $out;
}

// A person of a fight as the pages show him: name (the stored one; '' for a hidden or a removed player - the words
// come at the drawing, fl_name, so a cached list holds no language), id (the profile to link, 0 = no link), kind:
// player, hidden, removed, bot, none (without an account, or one that is gone). A player without a name and without
// a profile to link is a removed one: the procedure "forgetting an account" (INSTALL.md) leaves account 0 and
// an empty name in the columns of the fights he won; the game never writes an empty name itself.
function fl_person(string $how, int $id, string $name, array $states, bool $bot = false): array
{
    if ($bot) return ['name' => ($name === '' ? '?' : $name), 'id' => 0, 'kind' => 'bot'];
    if ($how === 'removed') return ['name' => '', 'id' => 0, 'kind' => 'removed'];
    if ($how === 'ok' && $id > 0) {
        $state = $states[$id] ?? '';
        if ($state === 'hidden') return ['name' => '', 'id' => 0, 'kind' => 'hidden'];
        if ($state === 'link') return ['name' => ($name === '' ? '#' . $id : $name), 'id' => $id, 'kind' => 'player'];
    }
    if ($name === '') return ['name' => '', 'id' => 0, 'kind' => 'removed'];
    return ['name' => $name, 'id' => 0, 'kind' => 'none'];
}

// the name of a person as plain text, in the words of the page
function fl_name(array $p): string
{
    if ($p['kind'] === 'hidden') return t('fl_hidden_player');
    if ($p['kind'] === 'removed') return t('fl_removed_player');
    return (string) $p['name'];
}

// a hidden or removed person: shown without his name anywhere
function fl_masked(array $p): bool
{
    return $p['kind'] === 'hidden' || $p['kind'] === 'removed';
}

// The rows of a list as the pages show them: victim and killer resolved (fl_resolve, fl_account_states), the rest as
// in the columns. Cached by the callers; nothing of it depends on the viewer.
function fl_people_of_rows(int $sid, array $rows): array
{
    $resolved = [];
    $ids = [];
    foreach ($rows as $i => $r) {
        $f = (int) $r['fight_id'];
        $resolved[$i] = [fl_resolve($sid, (int) $r['victim_id'], $f, true), fl_resolve($sid, (int) $r['killer_id'], $f, true)];
        $ids[] = $resolved[$i][0][0];
        $ids[] = $resolved[$i][1][0];
    }
    $states = fl_account_states($sid, $ids);
    $out = [];
    foreach ($rows as $i => $r) {
        [$v, $k] = $resolved[$i];
        $out[] = ['id' => (int) $r['fight_id'], 'at' => (string) $r['at_time'], 'map' => (string) $r['map_name'], 'kind' => (int) $r['kind'],
            'weapon' => (int) $r['weapon'], 'flags' => (int) $r['flags'], 'zone' => (int) $r['zone'], 'dist' => (int) $r['dist_px'],
            'lost' => (int) $r['lost'], 'gained' => (int) $r['gained'],
            'victim' => fl_person($v[1], $v[0], (string) $r['victim_name'], $states), 'killer' => fl_person($k[1], $k[0], (string) $r['killer_name'], $states)];
    }
    return $out;
}

// the cache of the lists: APCu, else this request only
function fl_cache(string $key, ?array $set = null, int $seconds = FL_CACHE): ?array
{
    static $mem = [];
    // with the generation of the hiding (lib/profile_hide.php): a profile hidden now is left out of the next answer
    $full = 'zitrostats.fl.' . hash('sha256', ZS_ROOT) . '.' . profile_hide_gen() . '.' . $key;
    if ($set !== null) {
        $mem[$full] = $set;
        if (function_exists('apcu_enabled') && apcu_enabled()) apcu_store($full, $set, $seconds);
        return $set;
    }
    if (isset($mem[$full])) return $mem[$full];
    if (function_exists('apcu_enabled') && apcu_enabled()) {
        $hit = apcu_fetch($full);
        if (is_array($hit)) return $mem[$full] = $hit;
    }
    return null;
}

// ---------------- the queries ----------------

// the condition of a weapon filter (-1 none): one of Soldat's numbers; the cluster grenade with its bomblets
function fl_weapon_cond(int $weapon): string
{
    if ($weapon < 0) return '';
    return $weapon === 51 ? ' AND weapon IN (51, 52)' : ' AND weapon = ' . $weapon;
}

// The server's list, newest first: [rows (fl_people_of_rows), the number to go on below (0 = no older fights)].
// $weapon -1 for every weapon; $team also the kills of teammates; $before the number the page starts below (0 = the
// newest). A filtered page looks through at most FL_WINDOW numbers (there is no index on the weapon): fewer rows
// than a page means the next page goes on below that window.
function fl_list(int $sid, int $weapon, bool $team, int $before, int $limit = FL_LIST_ROWS): array
{
    $s = fl_state($sid);
    // a reset and the end of the keeping leave newest_id where it was
    if ($s === null || (int) $s['fights'] <= 0) return [[], 0];
    $key = 'list.' . $sid . '.' . $weapon . '.' . (int) $team . '.' . $before . '.' . $limit;
    $hit = fl_cache($key);
    if ($hit !== null) return $hit;
    $top = $before > 0 ? $before : (int) $s['newest_id'] + 1;
    $oldest = (int) $s['oldest_id'];
    $where = 'server_id = ? AND fight_id < ?';
    $args = [$sid, $top];
    $filtered = $weapon >= 0 || !$team;
    $floor = 0;
    if ($filtered) {
        $floor = max(0, $top - FL_WINDOW);
        $where .= ' AND fight_id >= ?';
        $args[] = $floor;
        $where .= fl_weapon_cond($weapon);
        if (!$team) $where .= ' AND kind <> ' . FLK_TEAM;
    }
    $found = rows('SELECT ' . FL_LIST_COLS . " FROM zs_fights WHERE $where ORDER BY fight_id DESC LIMIT " . ($limit + 1), $args);
    $next = 0;
    if (count($found) > $limit) {
        $found = array_slice($found, 0, $limit);
        $next = (int) end($found)['fight_id'];
    } elseif ($filtered && $floor > $oldest) {
        $next = $floor;
    }
    return fl_cache($key, [fl_people_of_rows($sid, $found), $next]);
}

// The card of a profile: $tab 'deaths' (he was the victim) or 'kills'; $opp an account of the other side (0 = all),
// $weapon -1 for every weapon, $before the number the page starts below. [rows, the number to go on below (0 = none)].
// A filtered page looks through at most FL_CARD_SCAN of his fights.
function fl_card(int $sid, int $id, string $tab, int $opp, int $weapon, int $before, int $limit = FL_CARD_ROWS): array
{
    if (fl_state($sid) === null || $id <= 0) return [[], 0];
    $key = 'card.' . $sid . '.' . $id . '.' . $tab . '.' . $opp . '.' . $weapon . '.' . $before . '.' . $limit;
    $hit = fl_cache($key);
    if ($hit !== null) return $hit;
    [$self, $other] = $tab === 'kills' ? ['killer_id', 'victim_id'] : ['victim_id', 'killer_id'];
    $below = $before > 0 ? ' AND fight_id < ' . $before : '';
    $next = 0;
    if ($opp <= 0 && $weapon < 0) {
        $found = rows('SELECT ' . FL_LIST_COLS . " FROM zs_fights WHERE server_id = ? AND $self = ?$below ORDER BY fight_id DESC LIMIT " . ($limit + 1), [$sid, $id]);
        if (count($found) > $limit) {
            $found = array_slice($found, 0, $limit);
            $next = (int) end($found)['fight_id'];
        }
    } else {
        // his newest FL_CARD_SCAN fights from the index of his side alone (no row read); the other side and the weapon
        // are checked on those rows only, at most FL_CARD_SCAN of them by their key (never all fights of the other side)
        $scan = array_map('intval', array_column(rows("SELECT fight_id FROM zs_fights WHERE server_id = ? AND $self = ?$below ORDER BY fight_id DESC LIMIT " . FL_CARD_SCAN,
            [$sid, $id]), 'fight_id'));
        $found = [];
        if ($scan) {
            $args = [$sid];
            $cond = '';
            if ($opp > 0) {
                $cond = " AND $other = ?";
                $args[] = $opp;
            }
            $found = rows('SELECT ' . FL_LIST_COLS . ' FROM zs_fights WHERE server_id = ? AND fight_id IN (' . implode(',', $scan) . ')' . $cond . fl_weapon_cond($weapon)
                . ' ORDER BY fight_id DESC LIMIT ' . ($limit + 1), $args);
        }
        if (count($found) > $limit) {
            $found = array_slice($found, 0, $limit);
            $next = (int) end($found)['fight_id'];
        } elseif (count($scan) === FL_CARD_SCAN) {
            $next = (int) end($scan);
        }
    }
    return fl_cache($key, [fl_people_of_rows($sid, $found), $next]);
}

// The choices of the filters of a card, from his newest FL_CHOICES fights of the tab: [opponents [id => name], the numbers
// of the weapons]; a hidden or a gone opponent is never one of them (the filter never finds a hidden player)
function fl_card_choices(int $sid, int $id, string $tab): array
{
    if (fl_state($sid) === null || $id <= 0) return [[], []];
    $key = 'choices.' . $sid . '.' . $id . '.' . $tab;
    $hit = fl_cache($key);
    if ($hit !== null) return $hit;
    [$self, $other, $name] = $tab === 'kills' ? ['killer_id', 'victim_id', 'victim_name'] : ['victim_id', 'killer_id', 'killer_name'];
    $count = [];
    $names = [];
    $weapons = [];
    foreach (rows("SELECT fight_id, $other AS o, $name AS n, weapon FROM zs_fights WHERE server_id = ? AND $self = ? ORDER BY fight_id DESC LIMIT " . FL_CHOICES, [$sid, $id]) as $r) {
        $w = (int) $r['weapon'];
        if ($w >= 0) $weapons[$w] = true;
        [$o, $how] = fl_resolve($sid, (int) $r['o'], (int) $r['fight_id'], true);
        if ($how !== 'ok' || $o <= 0 || $o === $id) continue;
        $count[$o] = ($count[$o] ?? 0) + 1;
        if (!isset($names[$o]) && (string) $r['n'] !== '') $names[$o] = (string) $r['n'];
    }
    $states = fl_account_states($sid, array_keys($count));
    arsort($count);
    $opps = [];
    foreach ($count as $o => $n) {
        if (($states[$o] ?? '') !== 'link') continue;
        $opps[$o] = $names[$o] ?? '#' . $o;
        if (count($opps) >= 40) break;
    }
    ksort($weapons);
    return fl_cache($key, [$opps, array_keys($weapons)]);
}

// One fight: the row and its people, or null. [row, detail (null when it cannot be read), the result of fl_unpack,
// people: index of the detail's player => fl_person, victim, killer]
function fl_fight(int $sid, int $fight): ?array
{
    if (fl_state($sid) === null || $fight <= 0) return null;
    $r = row('SELECT fight_id, at_time, map_name, victim_id, victim_name, killer_id, killer_name, kind, weapon, flags, zone, dist_px, flight_ms, dodge, lost, gained, '
        . 'assists, life_ms, events, missed, bytes, detail FROM zs_fights WHERE server_id = ? AND fight_id = ?', [$sid, $fight]);
    if ($r === null) return null;
    $result = fl_unpack((string) $r['detail'], $d);
    $resolved = [];
    $ids = [];
    foreach ($d['players'] ?? [] as $i => $p) {
        $resolved[$i] = fl_resolve($sid, (int) $p['account'], $fight);
        $ids[] = $resolved[$i][0];
    }
    $v = fl_resolve($sid, (int) $r['victim_id'], $fight, true);
    $k = fl_resolve($sid, (int) $r['killer_id'], $fight, true);
    $states = fl_account_states($sid, array_merge($ids, [$v[0], $k[0]]));
    $people = [];
    foreach ($d['players'] ?? [] as $i => $p) {
        $people[$i] = fl_person($resolved[$i][1], $resolved[$i][0], fl_text((string) $p['name']), $states, ((int) $p['flags'] & FLP_BOT) !== 0);
    }
    $sides = [fl_person($v[1], $v[0], (string) $r['victim_name'], $states), fl_person($k[1], $k[0], (string) $r['killer_name'], $states)];
    // the detail names the same two first (0 the victim, 1 the killer): what is hidden in one place is hidden in the other
    foreach ([0, 1] as $i) {
        if (!isset($people[$i])) continue;
        if (fl_masked($sides[$i])) $people[$i] = $sides[$i];
        elseif (fl_masked($people[$i])) $sides[$i] = $people[$i];
    }
    return ['row' => $r, 'detail' => $result === 0 ? $d : null, 'result' => $result, 'people' => $people, 'victim' => $sides[0], 'killer' => $sides[1]];
}

// a text of the library made safe for the page (a name or a note it wrote as UTF-8)
function fl_text(string $s): string
{
    return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
}

// ---------------- words of the values ----------------

function fl_weapon_name(int $w): string
{
    if ($w < 0 || $w === FL_WEAPON_NONE) return t('fl_no_weapon');
    $key = FL_WEAPONS[$w] ?? null;
    return $key !== null && isset(WEAPON_NAMES[$key]) ? WEAPON_NAMES[$key] : t('fl_weapon_other');
}

// "−6.42 s" from the death; "0.00" without a sign
function fl_secs(int $ticks, int $dec = 2): string
{
    $s = number_format(abs($ticks) / FL_TICKS, $dec, '.', '');
    if ($ticks === 0 || (float) $s === 0.0) return $s . ' s';
    return ($ticks < 0 ? "\u{2212}" : '+') . $s . ' s';
}

function fl_meters(int $px, bool $est): string
{
    if ($px < 0 || $px >= 65535 || $px / FL_PX_PER_M > 999) return '';
    return ($est ? '~' : '') . fmt_num(round($px / FL_PX_PER_M)) . ' m';
}

function fl_flight(int $ms, bool $est): string
{
    if ($ms < 0 || $ms >= 65535) return '';
    return ($est ? '~' : '') . number_format(min($ms, 9990) / 1000, 2, '.', '') . ' s';
}

function fl_speed(int $tenths): string
{
    if ($tenths < 0 || $tenths >= 65535) return '';
    return fmt_num(round(min($tenths / 10, 99))) . ' m/s';
}

// a zone of one hit (0 head, 1 body, 2 legs, 3 not told), "~" for the hit model's guess
function fl_zone(int $z, bool $est): string
{
    if ($z < 0 || $z > 3) return '';
    return ($est && $z !== 3 ? '~' : '') . t('fl_zone_' . $z);
}

// the zones of several hits: "head", "2 body, 1 legs"
function fl_zones(array $z, bool $est): string
{
    $n = array_sum($z);
    if ($n <= 0) return '';
    $parts = [];
    foreach ([0, 1, 2, 3] as $i) {
        if ((int) ($z[$i] ?? 0) <= 0) continue;
        $parts[] = $n === 1 ? t('fl_zone_' . $i) : (int) $z[$i] . "\u{00A0}" . t('fl_zone_' . $i);
    }
    $out = implode(', ', $parts);
    return $est && !($n === (int) ($z[3] ?? 0)) ? '~' . $out : $out;
}

// could he have dodged it (LfDodgeClass): no, hard, maybe; own, melee, blast, flame, thrown, unknown; "(still)"
function fl_dodge(int $class): string
{
    $base = $class & 15;
    if ($base < 1 || $base > 9) return '';
    return t('fl_dodge_' . $base) . (($class & 16) !== 0 ? ' ' . t('fl_dodge_still') : '');
}

// "34 s", "2 min 05 s"
function fl_life(int $ms): string
{
    if ($ms <= 0) return '';
    $s = intdiv($ms, 1000);
    return $s < 60 ? t('fl_life_s', $s) : t('fl_life_ms', intdiv($s, 60), sprintf('%02d', $s % 60));
}

// a person in HTML: a link to his profile, or the name, or "hidden player" in its own style
function fl_who(array $p): string
{
    $name = h(fl_name($p));
    if (fl_masked($p)) return '<span class="fl-hidden">' . $name . '</span>';
    if ($p['kind'] === 'bot') return $name . ' <span class="dim small">' . h(t('fl_bot')) . '</span>';
    return $p['id'] > 0 ? '<a href="' . h(url(['p' => 'player', 'id' => $p['id']])) . '">' . $name . '</a>' : $name;
}

// ---------------- the panel and the page "Privacy" ----------------

// Admin -> Server data: the line of the log of this server ('' without its tables or its row)
function fl_admin_line(int $sid): string
{
    try {
        $s = fl_state($sid);
    } catch (Throwable $e) {
        return '';
    }
    if ($s === null) return '';
    $fights = (int) $s['fights'];
    $parts = [t('fl_admin_fights', fmt_num($fights))];
    if ((int) $s['limit_mb'] > 0) $parts[] = t('fl_admin_size', fmt_num(fl_used_mb($s), 1), fmt_num((int) $s['limit_mb']), fmt_num(floor((int) $s['limit_mb'] * FL_BUDGET_SHARE)));
    if ($fights > 0 && $s['oldest_at'] !== null) $parts[] = t('fl_admin_oldest', fmt_date($s['oldest_at'], false));
    if ((int) $s['keep_days'] > 0) $parts[] = t('fl_admin_keep', (int) $s['keep_days']);
    $parts[] = t('fl_admin_lost', fmt_num((int) $s['lost']));
    $on = (int) $s['enabled'] === 1;
    $text = $on ? implode(' · ', $parts) : ($fights > 0 ? t('fl_admin_off_kept') . ' ' . implode(' · ', $parts) : t('fl_admin_off'));
    return '<p class="note ' . ($on ? 'info' : 'warn') . ' fl-admin">' . site_icon('target') . ' <strong>' . h(t('fl_admin_title')) . ':</strong> ' . h($text) . '</p>';
}

// The paragraphs of the page "Privacy" about the log, [] where no server keeps fights
function fl_privacy_paragraphs(): array
{
    try {
        if (!has_table('zs_fight_state') || !has_table('zs_fights')) return [];
        // a log switched off deletes by the limits it last recorded with, so its fights count as well
        $r = row('SELECT COUNT(*) AS n, MAX(keep_days) AS days FROM zs_fight_state WHERE enabled = 1 OR fights > 0');
    } catch (Throwable $e) {
        return [];
    }
    if ($r === null || (int) $r['n'] === 0) return [];
    $days = (int) $r['days'];
    return [t('fl_privacy_what'), $days > 0 ? t('fl_privacy_keep', $days) : t('fl_privacy_keep_off'), t('fl_privacy_who'), t('fl_privacy_forget')];
}
