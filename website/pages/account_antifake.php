<?php
// 7.11.0 (WWW-32, PLAN.md 8.3): the tab "My AntiFake data" of the account page: the button that asks (POST with CSRF,
// pages/account.php) and the answer the background worker prepared for the signed-in person - only that person's own
// accounts linked by Steam, the parts the game lets a player see about himself, the addresses masked. It reads only the
// website's database (lib/antifake_public.php), never a connection of AntiFake.
declare(strict_types=1);

require_once __DIR__ . '/../lib/antifake_public.php';

// the tab of the account page
function afpub_own_tab(?array $viewer): void
{
    echo '<h1>' . site_icon('af_overview') . h(t('af_own_title')) . '</h1><section class="card afpub-own"><p class="dim data-lead">' . h(t('af_own_lead')) . '</p>';
    if ($viewer === null || !afpub_own_on()) {
        echo '<p class="note info">' . h(t('af_own_off')) . '</p></section>';
        return;
    }
    $owner = (string) $viewer['owner'];
    // when the answer was made and until when it is kept (seconds from the database's own clock)
    $answer = row('SELECT data, made_at, expires_at, TIMESTAMPDIFF(SECOND, made_at, NOW()) AS age FROM zs_afpub_own WHERE owner = UNHEX(?) AND expires_at > NOW() ORDER BY ask_id DESC LIMIT 1', [$owner]);
    // seconds since the oldest open ask, null when there is none
    $waiting = val('SELECT TIMESTAMPDIFF(SECOND, MIN(created_at), NOW()) FROM zs_afpub_own_asks WHERE owner = UNHEX(?) AND done_at IS NULL', [$owner]);
    $down = afpub_own_down();
    $data = $answer !== null ? json_decode((string) $answer['data'], true, 16) : null;
    if ($down) echo '<p class="note warn">' . site_icon('warning') . ' ' . h(t('af_own_down')) . '</p>';
    elseif ($waiting !== null) echo '<p class="note info" role="status"' . ((int) $waiting <= AFPUB_OWN_PATIENCE ? ' data-refresh-wait="5"' : '') . '>' . site_icon('pending')
        . ' ' . h(t((int) $waiting <= AFPUB_OWN_PATIENCE ? 'af_own_waiting' : 'af_own_waiting_long')) . '</p>';
    if (is_array($data)) {
        echo '<p class="small afpub-own-made">' . site_icon('clock') . ' ' . h(t('af_own_made', substr((string) $answer['made_at'], 0, 16), afpub_own_ago((int) $answer['age']),
            substr((string) $answer['expires_at'], 11, 5))) . '</p>';
    }
    // a new ask while an answer is shown too, within the limit of asks a person an hour; how many are left, or when the
    // next one is possible
    if ($waiting === null && !$down) echo afpub_own_ask_form($owner, is_array($data));
    if (is_array($data)) {
        // "My week" first, as the member set it in Privacy (0: not shown)
        $weekMode = has_column('zs_web_members', 'af_week') ? (int) ($viewer['member']['af_week'] ?? 1) : 1;
        if ($weekMode > 0) echo afpub_own_week($data, $weekMode);
        afpub_own_show($data);
    }
    echo '<p class="dim small">' . h(t('af_own_note')) . ' <a href="' . h(url(['p' => 'privacy'])) . '">' . h(t('af_own_privacy')) . '</a></p></section>';
}

// "3 min ago" of an answer's age in seconds
function afpub_own_ago(int $age): string
{
    $age = max(0, $age);
    return $age < 60 ? t('soc_now') : t('soc_ago_min', intdiv($age, 60));
}

// 7.12.1: the button that asks (again, when $again: an answer is shown), with the asks left this hour; at the limit no
// button, the time of the next possible ask instead
function afpub_own_ask_form(string $owner, bool $again): string
{
    $asks = row('SELECT COUNT(*) AS n, TIMESTAMPDIFF(SECOND, NOW(), MIN(created_at) + INTERVAL 1 HOUR) AS wait FROM zs_afpub_own_asks WHERE owner = UNHEX(?) AND created_at > NOW() - INTERVAL 1 HOUR', [$owner]) ?? [];
    $left = max(0, AFPUB_OWN_PERSON_HOUR - (int) ($asks['n'] ?? 0));
    if ($left === 0) {
        return '<p class="note afpub-own-limit">' . h(t('af_own_next', date('H:i', time() + max(60, (int) ($asks['wait'] ?? 0) + 59)))) . '</p>';
    }
    return '<form method="post" class="afpub-own-ask" action="' . h(url(['p' => 'account', 'tab' => 'afdata'])) . '">' . csrf_field()
        . '<button type="submit"' . ($again ? '' : ' class="primary"') . ' name="action" value="afdata">' . site_icon($again ? 'reset' : 'preview') . h(t($again ? 'af_own_refresh' : 'af_own_button')) . '</button>'
        . ' <span class="dim small">' . h(t('af_own_left', $left, AFPUB_OWN_PERSON_HOUR)) . '</span></form>';
}

const AFPUB_OWN_VISITS_PAGE = 50;   // 7.12.1: visits of an account a page (an answer holds 1000 at most)
const AFPUB_OWN_NAMES_PAGE = 20;    // ... and names (100 at most)

// 7.12.1: "51–100 of 1000" and the pages of one list of the answer ($key: its page parameter, $anchor: its heading)
function afpub_own_pager(int $page, int $pages, int $off, int $per, int $total, array $params, string $key, string $anchor): string
{
    if ($pages <= 1) return '';
    unset($params[$key]);
    return '<div class="afpub-own-pages"><span class="dim small">' . h(t('af_own_range', fmt_num($off + 1), fmt_num(min($total, $off + $per)), fmt_num($total))) . '</span>'
        . pager($page, $pages, $params, $anchor, $key) . '</div>';
}

// "My week" - the visits of the answer by the day they began, for the last 7 days ($mode 1) or this
// week from Monday ($mode 2): how many began and how long they were, where the list comes from and how far back it goes.
// $now: the tests.
function afpub_own_week(array $data, int $mode, ?int $now = null): string
{
    $visits = [];
    $archive = false;
    foreach ((array) ($data['accounts'] ?? []) as $a) {
        if (!is_array($a) || !is_array($a['visits'] ?? null)) continue;
        $archive = $archive || !empty($a['from_archive']);
        foreach ($a['visits'] as $v) if (is_array($v) && is_string($v[0] ?? null) && strlen($v[0]) >= 10) $visits[] = [substr($v[0], 0, 10), (int) ($v[1] ?? 0)];
    }
    if (!$visits) return '';
    // by the calendar: a day has 23 or 25 hours when the clocks change
    $today = strtotime('today', $now ?? time());
    $first = strtotime('-' . ($mode === 2 ? (int) date('N', $today) - 1 : 6) . ' days', $today);
    $days = [];
    for ($i = 0; $i < 7; $i++) $days[date('Y-m-d', strtotime("+$i days", $first))] = [0, 0];
    $oldest = '';
    foreach ($visits as [$d, $s]) {
        if ($oldest === '' || $d < $oldest) $oldest = $d;
        if (isset($days[$d])) {
            $days[$d][0]++;
            $days[$d][1] += max(0, $s);
        }
    }
    $peak = max(1, max(array_column($days, 0)));
    $out = '<section class="af-week" id="af-week"><h2>' . site_icon('calendar') . h(t('afw_title')) . ' <span class="dim small">' . h(t($mode === 2 ? 'afw_this_week' : 'afw_last7')) . '</span></h2><ol class="af-week-days">';
    foreach ($days as $d => [$n, $s]) {
        $t = strtotime($d . ' 00:00:00');
        $future = $t > $today;
        $out .= '<li class="' . ($t === $today ? 'today' : '') . ($future ? ' later' : '') . '" title="' . h(t('afw_day_tip', $d, $n, fmt_hours($s))) . '"><span class="wd">' . h(t('wd_' . date('w', $t)))
            . ' ' . (int) date('j', $t) . '</span><svg class="bar" viewBox="0 0 10 48" preserveAspectRatio="none" aria-hidden="true"><rect y="' . (48 - ($future ? 0 : round(48 * $n / $peak))) . '" width="10" height="'
            . ($future ? 0 : round(48 * $n / $peak)) . '"/></svg><strong>' . ($future ? '' : fmt_num($n)) . '</strong>'
            . '<span class="dim small">' . ($n > 0 ? h(fmt_hours($s)) : '') . '</span></li>';
    }
    $out .= '</ol><p class="dim small">' . h(t($archive ? 'afw_src_archive' : 'afw_src_game')) . ' · ' . h(t('afw_range', $oldest));
    if ($oldest > date('Y-m-d', $first)) $out .= ' · ' . h(t('afw_part'));
    return $out . '</p></section>';
}

// the answer: each account with the parts the game allowed, then how long the data is kept
function afpub_own_show(array $data): void
{
    $accounts = array_values(array_filter((array) ($data['accounts'] ?? []), 'is_array'));
    if (!$accounts && (int) ($data['shared'] ?? 0) === 0) echo '<p class="note info">' . h(t('af_own_none')) . '</p>';
    // accounts also used with another Steam account are not shown (audit M2, AM2-01): only how many
    // with shared_more the count is of the accounts looked at only (more of them may follow): "at least"
    if ((int) ($data['shared'] ?? 0) > 0) {
        $n = (int) $data['shared'];
        echo '<p class="note info">' . h(t('af_own_shared', !empty($data['shared_more']) ? t('af_own_shared_least', $n) : (string) $n)) . '</p>';
    }
    $when = static fn($dt): string => is_string($dt) && $dt !== '' ? h(substr($dt, 0, 16)) : '—';
    // 7.12.1: the names and the visits of each account in pages (v<i>, n<i>: the page of the visits and of the names of
    // the account i; every list keeps its page while another one turns)
    $keep = [];
    foreach ($_GET as $k => $v) {
        if (is_string($k) && preg_match('/^[vn][0-9]$/D', $k) && is_string($v) && preg_match('/^[1-9][0-9]{0,3}$/D', $v)) $keep[$k] = (int) $v;
    }
    $params = ['p' => 'account', 'tab' => 'afdata'] + $keep;
    foreach ($accounts as $i => $a) {
        echo '<h2>' . h((string) ($a['name'] ?? '')) . ' <span class="dim">#' . (int) ($a['no'] ?? 0) . '</span></h2>';
        $facts = [];
        if (is_array($a['summary'] ?? null)) {
            $s = $a['summary'];
            $facts[t('af_own_first')] = $when($s['first'] ?? null);
            $facts[t('af_own_last')] = $when($s['last'] ?? null);
            $facts[t('af_own_played')] = h(fmt_hours((int) ($s['played'] ?? 0)));
            $facts[t('af_own_logins')] = fmt_num((int) ($s['logins'] ?? 0));
        }
        if (is_array($a['days'] ?? null)) $facts[t('af_own_days')] = h(t('af_own_days_v', (int) ($a['days']['d30'] ?? 0), (int) ($a['days']['d365'] ?? 0)));
        if (is_array($a['place'] ?? null)) $facts[t('af_own_place')] = h(implode(' · ', array_filter(array_map('strval', $a['place']), 'strlen')) ?: '—');
        if (is_array($a['steam'] ?? null)) {
            $st = $a['steam'];
            $known = (string) ($st['bans'] ?? '');
            $facts[t('af_own_steam')] = h(trim((string) ($st['persona'] ?? '') . ' ' . (string) ($st['country'] ?? '')) . ' · ' . t('af_own_steam_since', (string) ($st['created'] ?? '—'))
                . ' · ' . ($known === 'unknown' ? t('af_own_bans_unknown') : t('af_own_bans', (int) ($st['vac'] ?? 0), (int) ($st['game'] ?? 0)))
                . ($known === 'old' ? ' ' . t('af_own_bans_old') : ''));
        }
        if ($facts) {
            echo '<dl class="af-dl">';
            foreach ($facts as $k => $v) echo '<dt>' . h($k) . '</dt><dd>' . $v . '</dd>';
            echo '</dl>';
        }
        $names = is_array($a['names'] ?? null) ? array_values(array_filter($a['names'], 'is_array')) : [];
        if ($names) {
            [$off, $pages, $page, $per] = paging(count($names), get_int('n' . $i, 1), AFPUB_OWN_NAMES_PAGE);
            echo '<h3 id="af-own-' . $i . '-names">' . h(t('af_own_names_n', count($names))) . '</h3><div class="scroll"><table class="list stack-sm"><thead><tr><th>' . h(t('af_own_name')) . '</th><th>' . h(t('af_own_first'))
                . '</th><th>' . h(t('af_own_last')) . '</th></tr></thead><tbody>';
            foreach (array_slice($names, $off, $per) as $n) {
                echo '<tr><td class="cell-main">' . h((string) ($n[0] ?? '')) . '</td><td>' . $when($n[1] ?? null) . '</td><td>' . $when($n[2] ?? null) . '</td></tr>';
            }
            echo '</tbody></table></div>' . afpub_own_pager($page, $pages, $off, $per, count($names), $params, 'n' . $i, 'af-own-' . $i . '-names');
        }
        if (is_array($a['visits'] ?? null)) {
            $visits = array_values(array_filter($a['visits'], 'is_array'));
            echo '<h3 id="af-own-' . $i . '-visits">' . h(t('af_own_visits', count($visits))) . '</h3>';
            if ($visits) {
                [$off, $pages, $page, $per] = paging(count($visits), get_int('v' . $i, 1), AFPUB_OWN_VISITS_PAGE);
                echo '<div class="scroll"><table class="list stack-sm"><thead><tr><th>' . h(t('af_own_when')) . '</th><th>' . h(t('af_own_length')) . '</th><th>' . h(t('af_own_country'))
                    . '</th><th>' . h(t('af_own_address')) . '</th></tr></thead><tbody>';
                foreach (array_slice($visits, $off, $per) as $v) {
                    echo '<tr><td class="cell-main">' . $when($v[0] ?? null) . '</td><td>' . h(fmt_hours((int) ($v[1] ?? 0))) . '</td><td>' . h((string) ($v[2] ?? '')) . '</td><td><code>'
                        . h((string) ($v[3] ?? '')) . '</code></td></tr>';
                }
                echo '</tbody></table></div>' . afpub_own_pager($page, $pages, $off, $per, count($visits), $params, 'v' . $i, 'af-own-' . $i . '-visits');
            }
            if (!empty($a['from_archive'])) echo '<p class="dim small">' . h(t('af_own_archive')) . '</p>';
        }
    }
    $k = (array) ($data['keep'] ?? []);
    $days = static fn($v): string => $v === null ? '—' : ((int) $v === 0 ? t('af_own_forever') : t('af_span_days', (int) $v));
    echo '<p class="small">' . h(t('af_own_keep', $days($k['address_days'] ?? null), $days($k['visit_days'] ?? null)))
        . ((int) ($k['archive_days'] ?? 0) > 0 ? ' ' . h(t('af_own_keep_archive', (int) $k['archive_days'])) : '') . '</p>';
}
