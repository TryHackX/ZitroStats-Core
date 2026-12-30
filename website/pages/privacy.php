<?php
// ?p=privacy - what the game servers and the website keep about the players, why, how long, who sees it and whom to
// write to. A sentence stands here only while its part of the site is on, and the periods are the ones the code
// deletes by. No connection to AntiFake: its periods and those of the archive come from the public state the background
// worker writes (zs_afpub_state), and while the game servers state none, from the fields of the panel (AntiFake system -> Privacy).
declare(strict_types=1);

require_once __DIR__ . '/../lib/antifake_public.php';

function page_privacy(): void
{
    $antifake = privacy_antifake();
    page_head(t('af_privacy_title'), 'privacy', t('af_privacy_lead'));
    echo '<h1>' . site_icon('lock') . h(t('af_privacy_title')) . '</h1><p class="dim data-lead">' . h(t('af_privacy_lead')) . '</p>';
    // $parts: sentences, or heading => sentences
    $section = static function (string $icon, string $title, array $parts): void {
        echo '<section class="card af-privacy"><h2>' . site_icon($icon) . h($title) . '</h2><div class="prv-parts">';
        foreach ($parts as $heading => $sentences) {
            echo '<div>' . (is_string($heading) ? '<h3>' . h($heading) . '</h3>' : '');
            foreach ((array) $sentences as $sentence) echo '<p>' . h($sentence) . '</p>';
            echo '</div>';
        }
        echo '</div></section>';
    };
    $section('chart', t('prv_game_h'), array_merge([t('prv_game'), t('prv_game_id')], privacy_places()));
    $section('signin', t('prv_site_h'), privacy_site_parts());
    if ($antifake) $section('admin', t('prv_af_h'), privacy_antifake_parts());
    // the fight log, where a server keeps fights (lib/fightlog.php)
    $fights = fl_privacy_paragraphs();
    if ($fights) $section('target', t('fl_privacy_h'), $fights);
    $contact = afpub_site()['contact'];
    $section('messages', t('af_privacy_ask_h'), array_merge([$contact !== '' ? t('af_privacy_contact_text', $contact) : t('af_privacy_contact_none')],
        $antifake ? [t('af_privacy_forget')] : [], [t('af_privacy_backups')]));
    page_foot();
}

// The networks an account without Steam is played from and the reports of lost accounts, for the time the game keeps them
// ([Accounts] AccountPlacesDays, 0 = the game writes none)
function privacy_places(): array
{
    if (!has_table('zs_web_account_reports')) return [];
    $days = array_map(static fn(int $sid): int => (int) (game_setting_value($sid, 'Accounts.AccountPlacesDays') ?? 365), array_keys(registered_servers()));
    $most = max([0, ...$days]);
    return array_merge($most > 0 ? [t('prv_places', $most)] : [], [t('prv_lost', max(365, $most))]);
}

// What the website itself keeps of an account: heading => sentences
function privacy_site_parts(): array
{
    $day = static fn(int $seconds): int => intdiv($seconds, 86400);
    $parts = [];
    if (community_ready()) {
        $kinds = array_keys(array_filter(['prv_k_rate' => true, 'prv_k_fav' => (bool) community_set('fav_enabled'), 'prv_k_list' => lists_on(),
            'prv_k_cmt' => comments_on('map') || comments_on('run'), 'prv_k_fr' => people_friends_on(), 'prv_k_fw' => follows_on()]));
        $parts[t('prv_posts_h')][] = t('prv_posts', implode(', ', array_map(static fn(string $k): string => t($k), $kinds)));
        if (uploads_ready()) $parts[t('prv_posts_h')][] = t('prv_uploads');
    }
    if (messages_on()) {
        $parts[t('prv_msg_h')][] = t('prv_msg');
        if (reports_on('message')) $parts[t('prv_msg_h')][] = t('prv_msg_report');
    }
    if (server_chat_published()) $parts[t('prv_chat_h')][] = t('prv_chat_public', LIVE_CHAT_DAYS);
    if (webchat_settings()['on'] && has_table('zs_web_chat_lines')) $parts[t('prv_chat_h')][] = t('prv_chat', WEBCHAT_KEEP_DAYS);
    if (array_filter(array_keys(registered_servers()), 'webcmd_ready')) $parts[t('prv_chat_h')][] = t('prv_commands');
    if (reports_on('comment') || reports_on('message')) $parts[t('prv_mod_h')][] = t('prv_report', CREP_KEEP_DAYS);
    if (community_ready()) $parts[t('prv_mod_h')][] = t('prv_log', COMMUNITY_LOG_DAYS);
    if (mail_ready() || mail_prefs_ready()) $parts[t('prv_mail_h')][] = t('prv_mail', mail_settings()['keep_days']);
    if (has_table('zs_web_login_events')) $parts[t('prv_login_h')][] = t('prv_login', $day(LOGIN_KEEP_SECONDS));
    if (community_ready()) $parts[t('prv_login_h')][] = t('prv_limits', COMMUNITY_EVENT_DAYS);
    $parts[t('prv_browser_h')] = [t('prv_cookies'),
        captcha_provider_ready() ? t('prv_captcha', CAPTCHA_PROVIDERS[captcha_options()['provider']][0]) : t('prv_outside_none')];
    return $parts;
}

// Whether the page tells of AntiFake: the panel is connected to it or was given a word for this page. config.php
// (privacy_antifake) says it for a site whose game servers have AntiFake without the panel.
function privacy_antifake(): bool
{
    $told = cfg('privacy_antifake');
    if (is_bool($told)) return $told;
    $site = afpub_site();
    return (string) cfg('antifake_file', '') !== '' || afpub_state() !== [] || $site['contact'] !== '' || $site['address_days'] > 0 || $site['visit_days'] > 0;
}

function privacy_antifake_parts(): array
{
    $site = afpub_site();
    $state = afpub_state();
    $arch = (int) ($state['arch_days'] ?? 0);
    // the periods of the game servers, else those of the panel's fields, where 0 says nothing (none known: said so, no
    // period guessed), and apart from them the website's archive (its own periods, or that it keeps no copy)
    $long = [];
    $limit = 0;
    foreach (['address_days' => ['af_privacy_keep_addresses', 'af_privacy_keep_addresses_always'], 'visit_days' => ['af_privacy_keep_visits', 'af_privacy_keep_visits_always']] as $k => [$for, $always]) {
        $days = $state[$k] ?? ($site[$k] ?: null);
        if ($days === null) continue;
        $long[] = $days > 0 ? t($for, $days) : t($always);
        $limit = max($limit, $days);
    }
    if (!$long) $long[] = t('af_privacy_keep_unknown');
    elseif ($limit > 0) $long[] = t('af_privacy_keep_why');
    $long[] = t('af_privacy_keep_names');
    if ($arch > 0) $long[] = t('af_privacy_archive', $arch, max((int) ($state['day_days'] ?? 0), $arch));
    elseif (array_key_exists('arch_days', $state)) $long[] = t('af_privacy_archive_none');
    return [t('af_privacy_what_h') => [t('af_privacy_what'), t('af_privacy_geo'), t('af_privacy_short')], t('af_privacy_why_h') => t('af_privacy_why'),
        t('af_privacy_long_h') => $long, t('af_privacy_who_h') => t($site['mask'] ? 'af_privacy_who' : 'af_privacy_who_open'), t('af_privacy_others_h') => t('af_privacy_others')];
}
