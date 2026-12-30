<?php
// What the moderators may do beside what every moderator does (the ratings, the reports, the log): the switches of the card
// "Rights of the moderators" (Admin -> Community), the same for every moderator. An admin may do everything.
declare(strict_types=1);

// The card: [group => [its icon, [the setting (lib/community.php) => the one it needs, '' = none]]]
const MOD_RIGHTS = [
    'packs' => ['submissions', ['mod_packs'=>'', 'mod_packs_yes'=>'mod_packs', 'mod_packs_swap'=>'mod_packs_yes', 'mod_packs_no'=>'mod_packs', 'mod_packs_off'=>'mod_packs',
        'mod_packs_del'=>'mod_packs']],
    'maps' => ['maps', ['mod_rotation'=>'', 'mod_unrotate'=>'', 'mod_coop'=>'', 'mod_tier'=>'', 'mod_runs'=>'']],
    'people' => ['account', ['mod_block'=>'', 'mod_max_days'=>'mod_block', 'mod_chat'=>'', 'mod_lists'=>'', 'cmt_mod'=>'', 'crep_mod_messages'=>'']],
    // the commands themselves: lib/webcmd.php WEBCMD_RIGHTS
    'game' => ['command', ['mod_cmd_kick'=>'', 'mod_cmd_say'=>'', 'mod_cmd_map'=>'']],
];

// the setting a right needs beside itself, '' = none
function mod_right_needs(string $right): string
{
    foreach (MOD_RIGHTS as [, $rights]) if (isset($rights[$right])) return $rights[$right];
    return '';
}

// the visitor may do what $right names: an admin always, a moderator while it and the ones it needs are on
function mod_may(string $right): bool
{
    if (is_admin()) return true;
    if ($right === '' || !community_ready() || community_role() !== 'moderator') return false;
    for (; $right !== ''; $right = mod_right_needs($right)) if (!community_set($right)) return false;
    return true;
}

// The rights as the card sent them ($default: as after the installation), for community_save
function mod_rights_posted(bool $default): array
{
    $out = [];
    foreach (MOD_RIGHTS as [, $rights]) {
        foreach ($rights as $key => $needs) {
            $was = community_defaults()[$key];
            $out[$key] = $default ? $was : (is_bool($was) ? isset($_POST[$key]) : post_str($key, 12));
        }
    }
    return $out;
}

// The card, in the rows of the settings under it. A switch that needs another one is dim while that one is off (panel.css)
function mod_rights_card(string $action): string
{
    $s = community_settings();
    $out = '<section class="card settings-card cm-settings cm-rights" id="rights"><h2>' . site_icon('moderate') . h(t('cm_group_mods')) . '</h2><p class="dim small cm-lead">'
        . h(t('help_cm_group_mods')) . '</p><form method="post" class="form cm-settings-form" action="' . h($action) . '">' . csrf_field() . '<input type="hidden" name="action" value="rights">';
    foreach (MOD_RIGHTS as $group => [$icon, $rights]) {
        $switches = '';
        foreach ($rights as $key => $needs) {
            $of = $needs === '' ? '' : ' data-needs="' . $needs . '"';
            if (is_bool($s[$key])) {
                $switches .= '<label class="check"' . $of . '><input type="checkbox" name="' . $key . '" value="1"' . ($s[$key] ? ' checked' : '') . '><span>' . h(t('set_' . $key)) . '</span></label>';
            } else {
                [$lo, $hi] = community_ranges()[$key];
                $switches .= '<label class="cm-inline"' . $of . '><span>' . h(t('set_' . $key)) . '</span><input type="number" name="' . $key . '" min="' . $lo . '" max="' . $hi . '" value="'
                    . (int) $s[$key] . '" required></label>';
            }
        }
        $out .= '<div class="cm-group" role="group" aria-labelledby="cm-right-' . $group . '"><div class="cm-group-about"><h3 id="cm-right-' . $group . '">' . site_icon($icon)
            . h(t('cm_right_' . $group)) . '</h3><p>' . h(t('help_cm_right_' . $group)) . '</p></div><div class="cm-group-controls"><div class="cm-switches">' . $switches . '</div></div></div>';
    }
    return $out . '<div class="cm-save"><button class="primary">' . site_icon('save') . h(t('cm_rights_save')) . '</button><button name="default" value="1" formnovalidate>'
        . site_icon('reset') . h(t('cm_rights_default')) . '</button></div></form></section>';
}
