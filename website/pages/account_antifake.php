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
    $answer = row('SELECT data FROM zs_afpub_own WHERE owner = UNHEX(?) AND expires_at > NOW() ORDER BY ask_id DESC LIMIT 1', [$owner]);
    $waiting = (int) val('SELECT COUNT(*) FROM zs_afpub_own_asks WHERE owner = UNHEX(?) AND done_at IS NULL', [$owner]) > 0;
    $data = $answer !== null ? json_decode((string) $answer['data'], true, 16) : null;
    if ($waiting) echo '<p class="note info" role="status" data-refresh-wait="5">' . site_icon('pending') . ' ' . h(t('af_own_waiting')) . '</p>';
    if (is_array($data)) afpub_own_show($data);
    elseif (!$waiting) {
        echo '<form method="post" action="' . h(url(['p' => 'account', 'tab' => 'afdata'])) . '">' . csrf_field() . '<button class="primary" name="action" value="afdata">'
            . site_icon('preview') . h(t('af_own_button')) . '</button></form>';
    }
    echo '<p class="dim small">' . h(t('af_own_note')) . ' <a href="' . h(url(['p' => 'privacy'])) . '">' . h(t('af_own_privacy')) . '</a></p></section>';
}

// the answer: each account with the parts the game allowed, then how long the data is kept
function afpub_own_show(array $data): void
{
    $accounts = array_values(array_filter((array) ($data['accounts'] ?? []), 'is_array'));
    if (!$accounts && (int) ($data['shared'] ?? 0) === 0) echo '<p class="note info">' . h(t('af_own_none')) . '</p>';
    // accounts also used with another Steam account are not shown (audit M2, AM2-01): only how many
    if ((int) ($data['shared'] ?? 0) > 0) echo '<p class="note info">' . h(t('af_own_shared', (int) $data['shared'])) . '</p>';
    $when = static fn($dt): string => is_string($dt) && $dt !== '' ? h(substr($dt, 0, 16)) : '—';
    foreach ($accounts as $a) {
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
            $facts[t('af_own_steam')] = h(trim((string) ($st['persona'] ?? '') . ' ' . (string) ($st['country'] ?? '')) . ' · ' . t('af_own_steam_since', (string) ($st['created'] ?? '—'))
                . ' · ' . t('af_own_bans', (int) ($st['vac'] ?? 0), (int) ($st['game'] ?? 0)));
        }
        if ($facts) {
            echo '<dl class="af-dl">';
            foreach ($facts as $k => $v) echo '<dt>' . h($k) . '</dt><dd>' . $v . '</dd>';
            echo '</dl>';
        }
        if (is_array($a['names'] ?? null) && $a['names']) {
            echo '<h3>' . h(t('af_own_names')) . '</h3><div class="scroll"><table class="list stack-sm"><thead><tr><th>' . h(t('af_own_name')) . '</th><th>' . h(t('af_own_first'))
                . '</th><th>' . h(t('af_own_last')) . '</th></tr></thead><tbody>';
            foreach ($a['names'] as $n) {
                if (is_array($n)) echo '<tr><td class="cell-main">' . h((string) ($n[0] ?? '')) . '</td><td>' . $when($n[1] ?? null) . '</td><td>' . $when($n[2] ?? null) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        if (is_array($a['visits'] ?? null)) {
            $visits = array_values(array_filter($a['visits'], 'is_array'));
            echo '<h3>' . h(t('af_own_visits', count($visits))) . '</h3>';
            if ($visits) {
                echo '<div class="scroll"><table class="list stack-sm"><thead><tr><th>' . h(t('af_own_when')) . '</th><th>' . h(t('af_own_length')) . '</th><th>' . h(t('af_own_country'))
                    . '</th><th>' . h(t('af_own_address')) . '</th></tr></thead><tbody>';
                foreach (array_slice($visits, 0, AFPUB_OWN_ROWS) as $v) {
                    echo '<tr><td class="cell-main">' . $when($v[0] ?? null) . '</td><td>' . h(fmt_hours((int) ($v[1] ?? 0))) . '</td><td>' . h((string) ($v[2] ?? '')) . '</td><td><code>'
                        . h((string) ($v[3] ?? '')) . '</code></td></tr>';
                }
                echo '</tbody></table></div>';
                if (count($visits) > AFPUB_OWN_ROWS) echo '<p class="dim small">' . h(t('af_own_more', count($visits) - AFPUB_OWN_ROWS)) . '</p>';
            }
            if (!empty($a['from_archive'])) echo '<p class="dim small">' . h(t('af_own_archive')) . '</p>';
        }
    }
    $k = (array) ($data['keep'] ?? []);
    $days = static fn($v): string => $v === null ? '—' : ((int) $v === 0 ? t('af_own_forever') : t('af_span_days', (int) $v));
    echo '<p class="small">' . h(t('af_own_keep', $days($k['address_days'] ?? null), $days($k['visit_days'] ?? null)))
        . ((int) ($k['archive_days'] ?? 0) > 0 ? ' ' . h(t('af_own_keep_archive', (int) $k['archive_days'])) : '') . '</p>';
}
