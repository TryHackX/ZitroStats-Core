<?php
declare(strict_types=1);

// The notifications a member receives and hears, by TYPE. A type is one row of Account -> Notifications and e-mail
// (receive it or not) and of Account -> Sounds (its sound); every kind of zs_web_notifications.kind
// belongs to one type (notify_type). The keys of the types are the keys of the sounds (lib/sounds.php SOUND_EVENTS):
// the seven events of 7.6.0 keep their names, so what a member chose then still holds.
//
// A type is received by default (1), only when the member asks for it (0), or always (2): a message (who may write is
// its own setting), what the moderation decided about the member, anything without a type of its own. The member's
// choices are one JSON object of the types it changed (zs_web_members.notify_prefs, NULL: every default); the switches
// of comments of 7.6.0 (cmt_notify) count while the JSON does not name the type, and are written with it.

// the sections of the rows, in their order: [icon, types]
const NOTIFY_SECTIONS = [
    'talk' => ['friends', ['message_friend', 'message', 'friend']],
    'comments' => ['comments', ['comment_reply', 'comment_mention', 'cmt_run', 'cmt_map', 'comment']],
    'mine' => ['star', ['rate_map', 'rate_run', 'rate_list', 'rate_player', 'fav_map', 'list_add']],
    'maps' => ['upload', ['up_done', 'up_removed', 'rot_added', 'rot_removed', 'rot_new']],
    'requests' => ['inbox', ['req_ok', 'req_no', 'req_failed', 'tier_set']],
    'runs' => ['finish', ['run_ok', 'run_no', 'my_beaten']],
    'follows' => ['following', ['fw_climb', 'fw_upload', 'fw_rank', 'fw_ach']],
    'moderation' => ['standing', ['sanction', 'moderation', 'reports']],
    'other' => ['notifications', ['notification']],
];
// type => 1 received unless switched off, 0 only when switched on, 2 always
const NOTIFY_DEFAULTS = [
    'message_friend' => 2, 'message' => 2, 'friend' => 1,
    'comment_reply' => 1, 'comment_mention' => 1, 'cmt_run' => 1, 'cmt_map' => 1, 'comment' => 1,
    'rate_map' => 1, 'rate_run' => 1, 'rate_list' => 1, 'rate_player' => 1, 'fav_map' => 1, 'list_add' => 1,
    'up_done' => 1, 'up_removed' => 1, 'rot_added' => 1, 'rot_removed' => 1, 'rot_new' => 0,
    'req_ok' => 1, 'req_no' => 1, 'req_failed' => 1, 'tier_set' => 1,
    'run_ok' => 1, 'run_no' => 1, 'my_beaten' => 1,
    'fw_climb' => 1, 'fw_upload' => 1, 'fw_rank' => 1, 'fw_ach' => 1,
    'sanction' => 2, 'moderation' => 2, 'reports' => 1,
    'notification' => 2,
];
// the comment types and the bits of zs_web_members.cmt_notify (lib/comments.php CMT_BITS) that also tell them
const NOTIFY_CMT_BITS = ['comment_reply' => 'reply', 'comment_mention' => 'mention', 'cmt_run' => 'mine', 'cmt_map' => 'mine', 'comment' => 'thread'];

// The type of a kind of notification ('notification' for a kind without a type of its own)
function notify_type(string $kind): string
{
    static $exact = [
        'pm' => 'message', 'fr_request' => 'friend', 'fr_accepted' => 'friend',
        'cmt_reply' => 'comment_reply', 'cmt_quote' => 'comment_reply', 'cmt_mention' => 'comment_mention',
        'cmt_run' => 'cmt_run', 'cmt_under_run' => 'cmt_run', 'cmt_map' => 'cmt_map', 'cmt_under_map' => 'cmt_map', 'cmt_thread' => 'comment',
        'rate_map' => 'rate_map', 'rate_run' => 'rate_run', 'rate_list' => 'rate_list', 'rate_player' => 'rate_player',
        'fav_map' => 'fav_map', 'fav_list' => 'fav_map', 'list_add' => 'list_add',
        'up_done' => 'up_done', 'up_removed' => 'up_removed', 'rot_added' => 'rot_added', 'rot_removed' => 'rot_removed', 'rot_new' => 'rot_new',
        'tier_set' => 'tier_set', 'run_ok' => 'run_ok', 'run_no' => 'run_no', 'my_beaten' => 'my_beaten',
        'fw_climb' => 'fw_climb', 'fw_upload' => 'fw_upload', 'fw_rank' => 'fw_rank', 'fw_ach' => 'fw_ach',
        'warn' => 'sanction', 'cmt_approved' => 'moderation', 'cmt_edited' => 'moderation', 'cmt_removed' => 'moderation', 'cmt_restored' => 'moderation',
        'pm_removed' => 'moderation', 'list_hide' => 'moderation', 'list_show' => 'moderation',
    ];
    if (isset($exact[$kind])) return $exact[$kind];
    foreach (['req_ok_' => 'req_ok', 'req_no_' => 'req_no', 'req_failed_' => 'req_failed', 'block_' => 'sanction', 'unblock_' => 'sanction',
        'mod_' => 'moderation', 'crep_' => 'reports'] as $prefix => $type) {
        if (str_starts_with($kind, $prefix)) return $type;
    }
    return 'notification';
}

function notify_prefs_ready(): bool
{
    static $ok;
    try {
        return $ok ??= community_ready() && has_column('zs_web_members', 'notify_prefs');
    } catch (Throwable $e) {
        return $ok = false;
    }
}

// The types a member may switch, each 1 (received) or 0, from its row (or none: the defaults)
function notify_prefs_of(?array $member): array
{
    $raw = isset($member['notify_prefs']) && is_string($member['notify_prefs']) ? json_decode($member['notify_prefs'], true, 2) : null;
    $raw = is_array($raw) ? $raw : [];
    $bits = isset($member['cmt_notify']) && $member['cmt_notify'] !== null ? (int) $member['cmt_notify'] : null;
    $out = [];
    foreach (NOTIFY_DEFAULTS as $type => $def) {
        if ($def === 2) continue;
        if (array_key_exists($type, $raw) && in_array($raw[$type], [0, 1], true)) $out[$type] = $raw[$type];
        elseif ($bits !== null && isset(NOTIFY_CMT_BITS[$type])) $out[$type] = ($bits & CMT_BITS[NOTIFY_CMT_BITS[$type]]) ? 1 : 0;
        else $out[$type] = $def;
    }
    return $out;
}

// Whether a member (its row, or null: the defaults) receives a type
function notify_receives(?array $member, string $type): bool
{
    $def = NOTIFY_DEFAULTS[$type] ?? 2;
    return $def === 2 || (bool) (notify_prefs_of($member)[$type] ?? $def);
}

// Of the owners (hex) the ones that receive this kind: one query for all of them; an owner without a row of a member
// has the defaults
function notify_filter(array $owners, string $kind): array
{
    $type = notify_type($kind);
    $def = NOTIFY_DEFAULTS[$type] ?? 2;
    if ($def === 2 || !$owners) return $owners;
    $owners = array_values(array_unique(array_filter($owners, static fn($o) => is_string($o) && preg_match('/^[0-9A-Fa-f]{64}$/D', $o))));
    $cols = array_merge(has_column('zs_web_members', 'cmt_notify') ? ['cmt_notify'] : [], notify_prefs_ready() ? ['notify_prefs'] : []);
    if (!$cols || !$owners) return $owners;
    $rows = [];
    foreach (array_chunk($owners, 200) as $chunk) {
        foreach (rows('SELECT LOWER(HEX(owner)) AS o, ' . implode(', ', $cols) . ' FROM zs_web_members WHERE owner IN ('
            . implode(',', array_fill(0, count($chunk), 'UNHEX(?)')) . ')', $chunk) as $r) {
            $rows[(string) $r['o']] = $r;
        }
    }
    return array_values(array_filter($owners, static fn(string $o): bool => notify_receives($rows[strtolower($o)] ?? null, $type)));
}

// The members (hex owners) who switched on a type received only on their word (0), e.g. the new maps of a server
function notify_opted_in(string $type): array
{
    if ((NOTIFY_DEFAULTS[$type] ?? 2) !== 0 || !notify_prefs_ready()) return [];
    $out = [];
    // portions of 5000 by the number of the member (a stable order) until the last one: nobody past the first portion
    // is left out
    $after = 0;
    for ($round = 0; $round < 1000; $round++) {
        $part = rows("SELECT id, HEX(owner) AS o, notify_prefs FROM zs_web_members WHERE notify_prefs LIKE ? AND id > ? ORDER BY id LIMIT 5000", ['%"' . $type . '":1%', $after]);
        foreach ($part as $r) {
            if (notify_receives(['notify_prefs' => $r['notify_prefs']], $type)) $out[] = (string) $r['o'];
        }
        if (count($part) < 5000) break;
        $after = (int) $part[count($part) - 1]['id'];
    }
    return $out;
}

// The form of Account -> Notifications and e-mail saved: the types the form showed (nt_shown) from their boxes, the others as they were
// (a part of the site turned off keeps the member's choice for when it comes back)
function notify_prefs_save(array $viewer): void
{
    $shown = array_intersect(explode(',', post_str('nt_shown', 1000)), array_keys(NOTIFY_DEFAULTS));
    community_atomic(static function () use ($viewer, $shown): void {
        $m = social_lock_me($viewer);
        $prefs = notify_prefs_of($m);
        foreach ($shown as $type) {
            // the beaten times have a second switch (lib/follows.php), which changes with this one
            if (isset($prefs[$type]) && $type !== 'my_beaten') $prefs[$type] = isset($_POST['nt_' . $type]) ? 1 : 0;
        }
        $m = notify_prefs_store((int) $m['id'], $prefs) + $m;
        if (in_array('my_beaten', $shown, true) && follows_on()) follow_beaten_set($m, isset($_POST['nt_my_beaten']));
    });
}

// The choices of a member written: only what differs from the defaults is kept. The switches of comments in cmt_notify
// follow (a type of comments on keeps its bit on, so lib/comments.php still finds the member). The columns as they are now.
function notify_prefs_store(int $id, array $prefs): array
{
    $set = array_filter($prefs, static fn(int $on, string $type): bool => $on !== NOTIFY_DEFAULTS[$type], ARRAY_FILTER_USE_BOTH);
    $bits = 0;
    foreach (NOTIFY_CMT_BITS as $type => $of) {
        if ($prefs[$type]) $bits |= CMT_BITS[$of];
    }
    $row = ['notify_prefs'=>$set ? json_encode($set, JSON_THROW_ON_ERROR) : null, 'cmt_notify'=>$bits === array_sum(CMT_BITS) ? null : $bits];
    q('UPDATE zs_web_members SET notify_prefs=?, cmt_notify=? WHERE id=?', [$row['notify_prefs'], $row['cmt_notify'], $id]);
    return $row;
}

// Whether a type can happen on this site now (a part the admin turned off has no row)
function notify_type_shown(string $type): bool
{
    switch ($type) {
        case 'message_friend': return messages_on() && people_friends_on();
        case 'message': return messages_on();
        case 'friend': return people_friends_on();
        case 'fw_climb': case 'fw_upload': case 'fw_rank': case 'fw_ach': case 'my_beaten': return follows_on();
        case 'comment_reply': case 'comment_mention': case 'comment': return (bool) community_set('cmt_maps') || (bool) community_set('cmt_runs');
        case 'cmt_run': return (bool) community_set('cmt_runs');
        case 'cmt_map': return (bool) community_set('cmt_maps') && uploads_ready();
        case 'rate_map': case 'up_done': case 'up_removed': case 'rot_added': case 'rot_removed': return uploads_ready();
        case 'rate_player': return social_ready('members') && (bool) community_settings()['player_rate_servers'];
        case 'fav_map': return (uploads_ready() && (bool) community_set('fav_enabled')) || lists_on();
        case 'rate_list': return lists_on();
        case 'list_add': return lists_on() && uploads_ready();
        case 'tier_set': return social_ready('tiers');
    }
    return true;
}

// Account -> Notifications and e-mail: a box for every type the member may switch, in its section (the form sends the
// folded ones too); the always received ones are named, ticked and locked. The sounds are chosen in Account -> Sounds.
function notify_prefs_card(array $viewer): string
{
    if (!notifications_ready() || !notify_prefs_ready()) return '';
    $prefs = notify_prefs_of($viewer['member'] ?? null);
    $prefs['my_beaten'] = follow_beaten_on($viewer['member'] ?? null) ? 1 : 0;
    $html = '<section class="card notify-prefs" id="notify-prefs"><h2>' . site_icon('notifications') . h(t('ntp_title')) . '</h2><p class="dim">' . h(t('ntp_help')) . '</p>'
        . '<form method="post" class="form privacy-form" action="' . h(url(['p'=>'talk'])) . '">' . csrf_field() . '<input type="hidden" name="op" value="nt_prefs">'
        . '<input type="hidden" name="back" value="' . h(community_here()) . '#notify-prefs">';
    $shown = [];
    $first = true;
    foreach (NOTIFY_SECTIONS as $section => [$icon, $types]) {
        $rows = '';
        foreach ($types as $type) {
            $def = NOTIFY_DEFAULTS[$type];
            if (in_array($type, ['message_friend', 'message', 'notification'], true) || !notify_type_shown($type)) continue;
            $always = $def === 2;
            if (!$always) $shown[] = $type;
            $rows .= '<label class="check' . ($always ? ' locked' : '') . '"><input type="checkbox" name="nt_' . $type . '" value="1"'
                . ($always || ($prefs[$type] ?? $def) ? ' checked' : '') . ($always ? ' disabled' : '') . '> <span><strong>' . h(t('snd_ev_' . $type)) . '</strong><small>'
                . h(t('ntp_' . $type . '_help')) . ($always ? ' ' . h(t('ntp_always')) : ($def === 0 ? ' ' . h(t('ntp_optin')) : '')) . '</small></span></label>';
        }
        if ($rows === '') continue;
        $html .= '<details class="privacy-parts"' . ($first ? ' open' : '') . '><summary>' . site_icon($icon) . h(t('ntp_sec_' . $section)) . '</summary><div class="privacy-part-grid">' . $rows . '</div></details>';
        $first = false;
    }
    $links = [];
    if (function_exists('sounds_on') && sounds_on()) $links[] = '<a href="' . h(url(['p'=>'account', 'tab'=>'sounds'])) . '">' . site_icon('volume') . h(t('ntp_sounds_link')) . '</a>';
    if (function_exists('mail_settings') && mail_settings()['enabled']) $links[] = '<a href="#mail-prefs">' . site_icon('messages') . h(t('ntp_mail_link')) . '</a>';
    // the types this form shows: only they change at the save (notify_prefs_save)
    return $html . '<input type="hidden" name="nt_shown" value="' . h(implode(',', $shown)) . '">'
        . ($links ? '<p class="small notify-prefs-links">' . implode(' · ', $links) . '</p>' : '')
        . '<button class="primary" type="submit">' . site_icon('save') . h(t('ntp_save')) . '</button></form></section>';
}
