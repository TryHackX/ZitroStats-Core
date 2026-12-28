<?php
// 7.11.0 (WWW-32, PLAN.md 8.3): "My AntiFake data", the worker's side. Off by default: the switch own_view of the panel
// reaches the worker with its other switches (an afx_jobs 'site'). The page of a signed-in person inserts an ask into
// zs_afpub_own_asks (the person's key and the profiles of the sign-in); the worker finds in its own index the AntiFake
// accounts linked to those profiles by Steam only (afx_profiles how = 1: an account of a computer may be used by
// several people, AP-14), prepares what the game itself would show the player of his own account - each part only
// while every mapped server allows it to the player (8.4) - into zs_afpub_own for 10 minutes and writes own_view to
// the journal. Never another account, a link, a decision or a computer; addresses masked. The website's account only
// inserts asks and reads answers; this file is loaded by the worker only (lib/antifake_index.php).
declare(strict_types=1);

const AF_OWN_TTL = 600;           // an answer is kept 10 minutes
const AF_OWN_ASK_KEEP = 3600;     // asks are kept an hour: the page counts them for its limits (3 a person an hour)
const AF_OWN_PER_PASS = 30;       // asks one pass answers
const AF_OWN_ACCOUNTS = 10;       // accounts of one answer at most
const AF_OWN_VISITS = 1000;       // visits of an account in one answer at most
const AF_OWN_PARTS = ['summary' => 'PlayerStatus', 'names' => 'PlayerNames', 'visits' => 'PlayerVisits', 'place' => 'PlayerLocate', 'steam' => 'PlayerSteam'];

// The parts the game lets a player see of himself (8.4): part => bool. The strictest value of the mapped servers,
// PublicCommands = 0 turns all off, a server publishing no settings (before 2.2.0) too; the place needs [Geo] Enabled.
function af_own_parts(AfWork $w): array
{
    $servers = [];
    $geo = (bool) $w->map;
    foreach ($w->servers as $id => $r) {
        $servers[(int) $id] = ['settings' => af_settings_values($r['settings'] ?? null)];
    }
    foreach ($w->map as $af) {
        $j = json_decode((string) ($w->servers[$af]['settings'] ?? ''), true, 16);
        $on = false;
        foreach (is_array($j) ? (array) ($j['keys'] ?? []) : [] as $k) {
            if (is_array($k) && ($k['section'] ?? '') === 'Geo' && ($k['key'] ?? '') === 'Enabled') $on = !af_switch_off((string) ($k['value'] ?? '0'));
        }
        $geo = $geo && $on;
    }
    $out = [];
    foreach (AF_OWN_PARTS as $part => $key) $out[$part] = af_scope_of($servers, $w->map, $key) >= 1;
    $out['place'] = $out['place'] && $geo;
    return $out;
}

// The asks of a pass: old answers and asks go; with the switch off an open ask is closed as 'off'.
function af_own_asks(AfWork $w): int
{
    $asks = afw_t($w, 'zs_afpub_own_asks');
    $own = afw_t($w, 'zs_afpub_own');
    try {
        $open = afw_rows($w->dst, "SELECT id, owner, profiles FROM $asks WHERE done_at IS NULL ORDER BY id LIMIT " . AF_OWN_PER_PASS);
    } catch (PDOException $e) {
        return 0;   // the tables of 7.11.0 are not there yet (antifake-site.sql)
    }
    [$now] = $w->dbNow();
    $t = (int) af_unix($now);
    afw_q($w->dst, "DELETE FROM $own WHERE expires_at < ?", [$now]);
    afw_q($w->dst, "DELETE FROM $asks WHERE created_at < ? AND done_at IS NOT NULL", [gmdate('Y-m-d H:i:s', $t - AF_OWN_ASK_KEEP)]);
    if (!$open) return 0;
    $parts = af_own_parts($w);
    $done = 0;
    foreach ($open as $ask) {
        // the answer, its journal and done_at together: a pass cut short leaves no answer without its ask closed
        $w->dst->beginTransaction();
        try {
            $result = empty($w->site['own_view']) ? 'off' : af_own_answer($w, $ask, $parts, $now);
            afw_q($w->dst, "UPDATE $asks SET done_at = ?, result = ? WHERE id = ?", [$now, $result, (int) $ask['id']]);
            $w->dst->commit();
        } catch (Throwable $e) {
            $w->dst->rollBack();
            // one ask that fails holds neither the others nor the worker: it is closed as 'bad'
            $w->log('own data: ask ' . (int) $ask['id'] . ' failed: ' . af_error_text($e));
            afw_q($w->dst, "UPDATE $asks SET done_at = ?, result = 'bad' WHERE id = ?", [$now, (int) $ask['id']]);
        }
        $done++;
    }
    return $done;
}

// one ask: the accounts linked by Steam to its profiles, their parts, the answer row and the journal ('done', 'none',
// 'bad')
function af_own_answer(AfWork $w, array $ask, array $parts, string $now): string
{
    $profiles = [];
    foreach (explode(',', (string) $ask['profiles']) as $p) {
        if (preg_match('/^(\d{1,6}):(\d{1,9})$/D', $p, $m)) array_push($profiles, (int) $m[1], (int) $m[2]);
    }
    if (!$profiles || count($profiles) > 40) return 'bad';
    $where = implode(' OR ', array_fill(0, intdiv(count($profiles), 2), '(p.server_id = ? AND p.profile_id = ?)'));
    // audit M2 (AM2-01): an account linked by Steam may have been used with another Steam account too - its names, visits
    // and Steam card are then partly another person's. Like an account of a computer (AP-14) it is left out: every Steam
    // account the AntiFake account knows must be one of the profiles of the ask. The candidates come in ordered portions
    // until AF_OWN_ACCOUNTS of the player's own are found (a shared one does not take the place of one of them); the
    // shared ones are counted only among the candidates looked at ('shared_more': more may follow)
    $mine = af_own_steams($w, $profiles);
    $ids = [];
    $shared = 0;
    $more = false;
    $last = 0;
    for ($round = 0; $round < 10; $round++) {
        $batch = array_map('intval', array_column(afw_rows($w->dst, 'SELECT DISTINCT p.account_id FROM afx_profiles p JOIN afx_accounts a ON a.id = p.account_id '
            . "WHERE p.how = 1 AND a.state = 0 AND p.account_id > ? AND ($where) ORDER BY p.account_id LIMIT " . AF_OWN_ACCOUNTS, array_merge([$last], $profiles)), 'account_id'));
        foreach ($batch as $id) {
            $last = $id;
            if (count($ids) >= AF_OWN_ACCOUNTS) {
                $more = true;
                break 2;
            }
            if (af_own_alone($w, $id, $mine)) $ids[] = $id;
            else $shared++;
        }
        if (count($batch) < AF_OWN_ACCOUNTS) break;
        if ($round === 9) $more = true;
    }
    $data = ['made' => substr($now, 0, 19), 'parts' => $parts, 'keep' => af_own_keep($w), 'accounts' => [], 'shared' => $shared,
        'shared_more' => $more];
    foreach ($ids as $id) $data['accounts'][] = af_own_account($w, $id, $parts);
    $t = (int) af_unix($now);
    // an answer an older pass left without closing its ask (before the transaction above) gives way to this one
    afw_q($w->dst, 'DELETE FROM ' . afw_t($w, 'zs_afpub_own') . ' WHERE ask_id = ?', [(int) $ask['id']]);
    afw_q($w->dst, 'INSERT INTO ' . afw_t($w, 'zs_afpub_own') . ' (ask_id, owner, made_at, expires_at, data) VALUES (?, ?, ?, ?, ?)',
        [(int) $ask['id'], $ask['owner'], $now, gmdate('Y-m-d H:i:s', $t + AF_OWN_TTL), json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
    foreach ($ids as $id) af_archive_audit($w, 'own_view', $id, 'ask ' . (int) $ask['id']);
    return $ids ? 'done' : 'none';
}

// The Steam accounts of the profiles of an ask (zs_players.site_steam, every form af_steam_forms gives): form => true
function af_own_steams(AfWork $w, array $profiles): array
{
    $mine = [];
    $where = implode(' OR ', array_fill(0, intdiv(count($profiles), 2), '(server_id = ? AND profile_id = ?)'));
    foreach (afw_rows($w->dst, 'SELECT site_steam FROM ' . afw_t($w, 'zs_players') . " WHERE $where", $profiles) as $r) {
        foreach (af_steam_forms((string) ($r['site_steam'] ?? '')) as $f) $mine[$f] = true;
    }
    return $mine;
}

// Every Steam account the AntiFake account was used with (the one now and its list) is one of the person's; a value that
// names no Steam account (S0, empty) links nobody and is passed over, as af_profiles_for does
function af_own_alone(AfWork $w, int $id, array $mine): bool
{
    $steams = array_column(afw_rows($w->dst, 'SELECT value FROM afx_entries WHERE account_id = ? AND kind = ?', [$id, AF_KIND_STEAM]), 'value');
    $steams[] = (string) (afw_val($w->dst, 'SELECT steam FROM afx_accounts WHERE id = ?', [$id]) ?? '');
    foreach ($steams as $s) {
        $forms = af_steam_forms((string) $s);
        if ($forms && !array_intersect_key(array_flip($forms), $mine)) return false;
    }
    return true;
}

// how long the game keeps addresses and visits (the most keeping of the published values: 0 = no limit), and the
// website's archive (its days, 0 = none)
function af_own_keep(AfWork $w): array
{
    $keep = ['address_days' => null, 'visit_days' => null];
    foreach ($w->servers as $r) {
        foreach (['AddressDays' => 'address_days', 'VisitKeepDays' => 'visit_days'] as $k => $to) {
            if (!preg_match('/(?:^|;)' . $k . '=(\d{1,6})/', (string) ($r['retention'] ?? ''), $m)) continue;
            $v = (int) $m[1];
            if ($keep[$to] === null || $keep[$to] !== 0 && ($v === 0 || $v > $keep[$to])) $keep[$to] = $v;
        }
    }
    [$archive] = af_archive_public_days($w);
    return $keep + ['archive_days' => $archive];
}

// One account as its player may see it: the number of the game, the name now and, by the parts allowed, the summary,
// the names, the visits (the website's archive first; the address masked, the country), the active days, the place of
// the last visit and the card of Steam.
function af_own_account(AfWork $w, int $id, array $parts): array
{
    $a = afw_row($w->dst, 'SELECT name, registered, last_played, time_played, time_spectator, logins, steam_persona, steam_country, steam_created, steam_fetched, '
        . 'vac_bans, game_bans, community_ban, trade_ban, days_since_ban, bans_unsure FROM afx_accounts WHERE id = ?', [$id]) ?? [];
    $out = ['no' => $id - 1, 'name' => (string) ($a['name'] ?? '')];
    if ($parts['summary']) {
        $out['summary'] = ['first' => $a['registered'] ?? null, 'last' => $a['last_played'] ?? null, 'played' => (int) ($a['time_played'] ?? 0),
            'spectator' => (int) ($a['time_spectator'] ?? 0), 'logins' => (int) ($a['logins'] ?? 0)];
    }
    if ($parts['names']) {
        $out['names'] = array_map(static fn(array $r): array => [(string) $r['value'], $r['first_used'], $r['last_used']],
            afw_rows($w->dst, 'SELECT value, first_used, last_used FROM afx_entries WHERE account_id = ? AND kind = ? ORDER BY last_used DESC LIMIT 100', [$id, AF_KIND_NAME]));
    }
    $held = (int) (afw_val($w->dst, 'SELECT hold FROM afa_accounts WHERE account_id = ?', [$id]) ?? 0) === 1;
    // the archive only while it runs, as the panel takes it (af_last_visitors): switched off it keeps old rows only, so
    // the index's visits are shown and the days, which only the archive counts, are left out
    $arch = !$held && af_archive_p($w)['on'];
    $table = $arch && afw_val($w->dst, 'SELECT 1 FROM afa_visits WHERE account_id = ? LIMIT 1', [$id]) ? 'afa_visits' : 'afx_visits';
    if ($parts['visits']) {
        $out['visits'] = array_map(static fn(array $r): array => [$r['started'], (int) $r['seconds'], (string) $r['country'], af_mask_address((string) $r['address'])],
            afw_rows($w->dst, "SELECT started, seconds, country, address FROM $table WHERE account_id = ? ORDER BY started DESC LIMIT " . AF_OWN_VISITS, [$id]));
        $out['from_archive'] = $table === 'afa_visits';
        if ($arch) {
            $today = af_archive_today($w);
            $days = static fn(int $n): int => (int) afw_val($w->dst, 'SELECT COUNT(*) FROM afa_days WHERE account_id = ? AND day >= ?', [$id, gmdate('Y-m-d', (int) af_unix($today . ' 00:00:00') - ($n - 1) * 86400)]);
            $out['days'] = ['d30' => $days(30), 'd365' => $days(365)];
        }
    }
    if ($parts['place']) {
        $g = afw_row($w->dst, "SELECT g.country_code, g.city, g.isp FROM $table v JOIN afx_geo g ON g.address = v.address WHERE v.account_id = ? ORDER BY v.started DESC LIMIT 1", [$id]);
        if ($g !== null) $out['place'] = [(string) ($g['country_code'] ?? ''), (string) ($g['city'] ?? ''), (string) ($g['isp'] ?? '')];
    }
    if ($parts['steam'] && ($a['steam_persona'] ?? null) !== null) {
        $out['steam'] = ['persona' => (string) $a['steam_persona'], 'country' => (string) ($a['steam_country'] ?? ''), 'created' => $a['steam_created'] ?? null,
            'vac' => (int) $a['vac_bans'], 'game' => (int) $a['game_bans'], 'days' => (int) $a['days_since_ban'], 'bans' => af_bans_known($a)];
    }
    return $out;
}
