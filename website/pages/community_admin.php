<?php
// Admin: Community - the settings of favourites, ratings, limits and moderation, and the moderators (lib/community.php).
declare(strict_types=1);

// The settings form: [group => [key => kind]]; kind: bool, int or the name of a list of choices.
function community_form_fields(): array
{
    return [
        'cm_group_fav'=>['fav_enabled'=>'bool', 'fav_lists'=>'bool', 'fav_guest_login'=>'bool', 'fav_counter'=>'fav_counter', 'fav_limit'=>'int'],
        'cm_group_rate'=>['rate_maps'=>'bool', 'rate_runs'=>'bool', 'require_played'=>'bool', 'min_minutes'=>'int'],
        'cm_group_vis'=>['fav_default'=>'fav_default', 'rated_default'=>'rated_default', 'allow_public'=>'bool'],
        'cm_group_limits'=>['rate_min'=>'int', 'rate_hour'=>'int', 'rate_day'=>'int', 'fav_min'=>'int', 'fav_hour'=>'int', 'net_rate_hour'=>'int', 'net_fav_hour'=>'int'],
        'cm_group_detect'=>['detect'=>'bool', 'detect_action'=>'detect_action', 'detect_short_min'=>'int', 'detect_short_count'=>'int',
            'detect_long_hours'=>'int', 'detect_long_count'=>'int', 'detect_share'=>'int', 'hold_hours'=>'int'],
        'cm_group_mods'=>['mod_block'=>'bool', 'mod_max_days'=>'int', 'mod_rotation'=>'bool', 'mod_coop'=>'bool'],
        'cm_group_requests'=>['req_rotation'=>'bool', 'req_coop'=>'bool', 'req_day'=>'int', 'req_open'=>'int', 'notify'=>'bool'],
    ];
}

function admin_community(): void
{
    $target = ['p'=>'admin', 'a'=>'community'];
    $ready = community_ready();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = post_str('action', 16);
        $anchor = '';
        if (!csrf_ok()) {
            flash('bad', t('form_expired'));
        } elseif (!$ready) {
            flash('bad', t('community_off'));
        } else {
            try {
                if ($action === 'save') {
                    $values = [];
                    foreach (community_form_fields() as $fields) {
                        foreach ($fields as $key => $kind) $values[$key] = $kind === 'bool' ? isset($_POST[$key]) : post_str($key, 12);
                    }
                    community_save($values);
                    flash('ok', t('cm_saved'));
                    $anchor = '#settings';
                } elseif ($action === 'grant') {
                    flash('ok', community_grant((int) post_str('sid', 9), post_str('profile', 64)));
                    $anchor = '#moderators';
                } elseif ($action === 'revoke') {
                    $id = post_str('m', 10);
                    $m = ctype_digit($id) ? community_member_by_id((int) $id) : null;
                    if ($m === null || $m['role'] !== 'moderator') throw new CommunityRefusal(404, t('mod_no_member'));
                    q("UPDATE zs_web_members SET role='member' WHERE id=?", [(int) $m['id']]);
                    community_log(['admin', null, admin_name()], 'revoke', $m);
                    flash('ok', t('cm_revoked', (string) $m['display']));
                    $anchor = '#moderators';
                } else {
                    flash('bad', t('adm_bad_action'));
                }
            } catch (CommunityRefusal $e) {
                flash('bad', $e->getMessage());
            } catch (Throwable $e) {
                error_log('ZitroStats website: community settings: ' . $e->getMessage());
                flash('bad', t('failed'));
            }
        }
        redirect(url($target) . $anchor);
    }
    page_head(t('community_title'), 'admin');
    admin_tabs('community');
    echo '<h1>' . site_icon('community') . ' ' . h(t('community_title')) . '</h1>';
    if (!$ready) {
        echo '<section class="card"><p class="note">' . h(t('cm_not_ready')) . '</p><p class="dim small"><code>python3 install.py grants …</code></p></section>';
        page_foot();
        return;
    }
    $now = time();
    $n = row("SELECT (SELECT COUNT(*) FROM zs_web_members) AS members, (SELECT COUNT(*) FROM zs_web_favorites) AS favs,
        (SELECT COUNT(*) FROM zs_web_member_ratings WHERE state='counted') AS counted, (SELECT COUNT(*) FROM zs_web_member_ratings WHERE state='held') AS held,
        (SELECT COUNT(*) FROM zs_web_member_ratings WHERE state='hidden') AS hidden, (SELECT COUNT(*) FROM zs_web_members WHERE flagged_at>0) AS flagged,
        (SELECT COUNT(*) FROM zs_web_members WHERE rate_until>? OR fav_until>?) AS blocked", [$now, $now]);
    $tiles = [];
    foreach (['cm_members'=>'members', 'fav_title'=>'favs', 'state_counted'=>'counted', 'state_held'=>'held', 'state_hidden'=>'hidden',
                 'mod_tab_flagged'=>'flagged', 'mod_tab_blocks'=>'blocked'] as $label => $k) $tiles[t($label)] = fmt_num($n[$k]);
    if (requests_ready()) $tiles[t('mod_tab_requests')] = fmt_num((int) val("SELECT COUNT(*) FROM zs_web_requests WHERE state='open'"));
    echo '<section class="card"><h2>' . h(t('cm_overview')) . '</h2>' . stat_tiles($tiles) . '<p><a class="btn primary" href="' . h(url(['s'=>server_id(), 'p'=>'moderate'])) . '">' . site_icon('moderate') . h(t('mod_title'))
        . ((int) $n['held'] ? ' (' . (int) $n['held'] . ')' : '') . '</a></p>'
        // 7.2.0: the requests and the notifications have their own tables (tools/community.sql)
        . (!requests_ready() || !has_table('zs_web_notifications') ? '<p class="note">' . h(t('cm_requests_missing')) . ' <code>python3 install.py grants …</code></p>' : '')
        . '</section>';
    // moderators
    $mods = rows("SELECT id, display, home_sid, home_pid FROM zs_web_members WHERE role='moderator' ORDER BY display");
    echo '<section class="card" id="moderators"><h2>' . h(t('cm_moderators')) . '</h2><p class="dim">' . h(t('cm_moderators_help')) . '</p>';
    if ($mods) {
        echo '<ul class="cm-mods">';
        foreach ($mods as $m) {
            echo '<li><a href="' . h(url(['s'=>(int) $m['home_sid'] ?: server_id(), 'p'=>'player', 'id'=>(int) $m['home_pid']])) . '">' . h((string) $m['display']) . '</a>'
                . '<form method="post" action="' . h(url($target)) . '" data-confirm="' . h(t('cm_revoke_confirm', (string) $m['display'])) . '">' . csrf_field()
                . '<input type="hidden" name="action" value="revoke"><input type="hidden" name="m" value="' . (int) $m['id'] . '">'
                . '<button type="submit" class="small bad">' . site_icon('reject') . h(t('cm_revoke')) . '</button></form></li>';
        }
        echo '</ul>';
    } else {
        echo '<p class="dim">' . h(t('cm_no_mods')) . '</p>';
    }
    echo '<form method="post" class="form cm-grant" action="' . h(url($target)) . '">' . csrf_field() . '<input type="hidden" name="action" value="grant">'
        . '<div class="limit-grid"><label>' . h(t('list_server')) . '<select name="sid">';
    foreach (registered_servers() as $id => $srv) echo '<option value="' . (int) $id . '"' . ($id === server_id() ? ' selected' : '') . '>' . h($srv['name']) . '</option>';
    echo '</select></label><label>' . h(t('cm_profile')) . '<input name="profile" required maxlength="64" placeholder="' . h(t('cm_profile_ph')) . '"></label></div>'
        . '<button type="submit" class="primary">' . site_icon('add') . h(t('cm_grant')) . '</button></form></section>';
    // settings
    $s = community_settings();
    $ranges = community_ranges();
    $choices = community_choices();
    echo '<section class="card settings-card" id="settings"><h2>' . site_icon('settings') . ' ' . h(t('cm_settings')) . '</h2>'
        . '<form method="post" class="form settings-form" action="' . h(url($target)) . '">' . csrf_field() . '<input type="hidden" name="action" value="save">';
    foreach (community_form_fields() as $group => $fields) {
        echo '<fieldset class="cm-group"><legend>' . h(t($group)) . '</legend><div class="limit-grid">';
        foreach ($fields as $key => $kind) {
            $label = h(t('set_' . $key));
            if ($kind === 'bool') {
                echo '<label class="check"><input type="checkbox" name="' . $key . '" value="1"' . ($s[$key] ? ' checked' : '') . '> ' . $label . '</label>';
            } elseif ($kind === 'int') {
                [$lo, $hi] = $ranges[$key];
                echo '<label>' . $label . '<input type="number" name="' . $key . '" min="' . $lo . '" max="' . $hi . '" value="' . (int) $s[$key] . '" required></label>';
            } else {
                echo '<label>' . $label . '<select name="' . $key . '">';
                foreach ($choices[$kind] as $v) echo '<option value="' . h($v) . '"' . ($s[$key] === $v ? ' selected' : '') . '>' . h(t('opt_' . $kind . '_' . $v)) . '</option>';
                echo '</select></label>';
            }
        }
        echo '</div><p class="dim small">' . h(t('help_' . $group)) . '</p></fieldset>';
    }
    echo '<div><button class="primary">' . site_icon('save') . ' ' . h(t('settings_save')) . '</button></div></form></section>';
    page_foot();
}

// Makes the owner of a game profile (#id or an exact name on one server) a moderator.
function community_grant(int $sid, string $profile): string
{
    if (!isset(registered_servers()[$sid])) throw new CommunityRefusal(422, t('failed'));
    if (preg_match('/^#([1-9][0-9]{0,9})$/D', $profile, $m)) {
        $found = rows('SELECT profile_id, name FROM zs_players WHERE server_id=? AND profile_id=?', [$sid, (int) $m[1]]);
    } else {
        $found = rows('SELECT profile_id, name FROM zs_players WHERE server_id=? AND name=? LIMIT 2', [$sid, $profile]);
    }
    if (!$found) throw new CommunityRefusal(404, t('cm_no_profile'));
    if (count($found) > 1) throw new CommunityRefusal(409, t('cm_many_profiles'));
    $pid = (int) $found[0]['profile_id'];
    $identity = profile_identity($sid, $pid);
    if ($identity === null) throw new CommunityRefusal(422, t('cm_no_account'));
    $owner = community_owner($identity);
    $now = time();
    q("INSERT INTO zs_web_members (owner, display, home_sid, home_pid, role, created, last_seen) VALUES (UNHEX(?), ?, ?, ?, 'moderator', ?, ?)
        ON DUPLICATE KEY UPDATE role='moderator'", [$owner, mb_substr((string) $found[0]['name'], 0, 64), $sid, $pid, $now, $now]);
    $member = community_member_by_owner($owner);
    community_log(['admin', null, admin_name()], 'grant', $member, $sid);
    return t('cm_granted', (string) $found[0]['name']);
}
