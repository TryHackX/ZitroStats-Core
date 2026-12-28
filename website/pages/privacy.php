<?php
// 7.10.0: ?p=privacy - what the game servers (AntiFake) and the website keep about the players, why, how long, who
// sees it and whom to write to (PLAN.md 8.6, WWW-35). No connection to AntiFake: the periods come from the switches
// of the panel (System -> Privacy of the panel) and the archive's periods from the public state the background worker
// writes (zs_afpub_state arch_days, day_days).
declare(strict_types=1);

require_once __DIR__ . '/../lib/antifake_public.php';

function page_privacy(): void
{
    $site = afpub_site();
    $state = afpub_state();
    $arch = (int) ($state['arch_days'] ?? 0);
    $days = (int) ($state['day_days'] ?? 0);
    page_head(t('af_privacy_title'), 'privacy', t('af_privacy_lead'));
    echo '<h1>' . site_icon('lock') . h(t('af_privacy_title')) . '</h1><p class="dim data-lead">' . h(t('af_privacy_lead')) . '</p>';
    $section = static function (string $icon, string $title, array $paragraphs): void {
        echo '<section class="card af-privacy"><h2>' . site_icon($icon) . h($title) . '</h2>';
        foreach ($paragraphs as $p) echo '<p>' . h($p) . '</p>';
        echo '</section>';
    };
    $section('database', t('af_privacy_what_h'), [t('af_privacy_what'), t('af_privacy_geo'), t('af_privacy_short')]);
    $section('search', t('af_privacy_why_h'), [t('af_privacy_why')]);
    // how long: the periods of the game servers as the panel states them (none stated: said so, no period guessed),
    // and apart from them the website's archive (its own periods, or that it keeps no copy)
    $long = [];
    if ($site['address_days'] > 0 || $site['visit_days'] > 0) {
        if ($site['address_days'] > 0) $long[] = t('af_privacy_keep_addresses', $site['address_days']);
        if ($site['visit_days'] > 0) $long[] = t('af_privacy_keep_visits', $site['visit_days']);
    } else {
        $long[] = t('af_privacy_keep_unknown');
    }
    $long[] = t('af_privacy_keep_why');
    if ($arch > 0) $long[] = t('af_privacy_archive', $arch, max($days, $arch));
    elseif (array_key_exists('arch_days', $state)) $long[] = t('af_privacy_archive_none');
    $section('clock', t('af_privacy_long_h'), $long);
    $section('admin', t('af_privacy_who_h'), [t($site['mask'] ? 'af_privacy_who' : 'af_privacy_who_open')]);
    $section('community', t('af_privacy_others_h'), [t('af_privacy_others')]);
    // 7.12.0: the fight log, where a server keeps fights (lib/fightlog.php)
    $fights = fl_privacy_paragraphs();
    if ($fights) $section('target', t('fl_privacy_h'), $fights);
    $contact = $site['contact'] !== '' ? t('af_privacy_contact_text', $site['contact']) : t('af_privacy_contact_none');
    $section('messages', t('af_privacy_ask_h'), [$contact, t('af_privacy_forget'), t('af_privacy_backups')]);
    page_foot();
}
