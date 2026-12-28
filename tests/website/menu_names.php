<?php
// php tests/website/menu_names.php: a text that names a way through the menus ("Admin → Mail", "Konto → Prywatność") uses the
// names the menus show, in the texts of both languages and in the documents.
declare(strict_types=1);
require __DIR__ . '/whole_site.inc';

const DOCUMENTS = ['en' => ['README.md', 'INSTALL.md', 'REQUIREMENTS.md', 'STATISTICS.md', 'DEVELOPER_API.md', 'website/README.md', 'settings.example.ini', 'install.py',
    'website/config.sample.php', 'website/antifake.sample.php', 'website/tools/mail.sql', 'website/tools/community.sql', 'website/tools/antifake.sql', 'website/tools/antifake-site.sql'],
    'pl' => ['INSTALL-PL.md']];
// an arrow that is no way through the menus: a move, a change, a link that goes on
const NO_WAY = ['acc_move_server', 'tier_rev_set_done', 'af_pub_all'];

whole_site('owner', [1 => ['Climb', 'climb']], ['antifake_file' => 'here', 'rotation_dirs' => [1 => 'maps']],
    ['antifake.json' => ['own_view' => true, 'pub_visitors' => true], 'community.json' => ['mod_runs' => true], 'allmaps.json' => ['servers' => [1 => true], 'who' => 'all']]);
q('INSERT INTO zs_fight_state (server_id, enabled, fights) VALUES (1, 1, 5)');
foreach (['admin', 'account', 'moderate', 'antifake'] as $page) require_once ZS_ROOT . "/pages/$page.php";
db()->exec('CREATE TABLE zs_afpub_state (name TEXT, value INTEGER)');
db()->exec("INSERT INTO zs_afpub_state VALUES ('own', 1)");
foreach (['accounts', 'visits', 'profiles', 'own_asks', 'own'] as $t) db()->exec("CREATE TABLE zs_afpub_$t (x INTEGER)");
q('UPDATE zs_web_members SET rate_until = ?', [time() + 9999]);
$_GET = ['s' => '1', 't' => 'log'];

// the text $rest begins with one of $names, the whole word of it; returns what follows, or null
function after_name(string $rest, array $names): ?string
{
    usort($names, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
    foreach ($names as $name) if ($name !== '' && str_starts_with($rest, $name) && !preg_match('/^[\p{L}\d]/u', substr($rest, strlen($name)))) return substr($rest, strlen($name));
    return null;
}

$checked = 0;
// $strict: every arrow of the text is a way
$check = static function (string $text, string $where, array $first, array $texts, bool $strict) use (&$checked): void {
    $parts = explode('→', preg_replace('~ (?:→|->|>) ~u', '→', str_replace('**', '', $text)));
    $names = null;
    foreach ($parts as $i => $part) {
        if ($i > 0 && $names !== null) {
            $rest = after_name($part, $names);
            check($rest !== null, "$where: \"" . trim(mb_substr($part, 0, 40)) . '" is no name of the menu "' . $start . '"');
            $checked++;
            // a third name is a tab or a card of that page: at least a text of the website
            $names = $rest === '' ? $texts : null;
        }
        if ($names !== null || $i === count($parts) - 1) continue;
        foreach ($first as $start => $menu) if (str_ends_with($part, $start) && !preg_match('/[\p{L}\d]$/u', substr($part, 0, -strlen($start)))) {
            $names = $menu;
            break;
        }
        check($names !== null || !$strict, "$where: a way begins with the name of a menu: " . mb_substr($part, -40));
    }
};
foreach (['en', 'pl'] as $lang) {
    $GLOBALS['ZS_LANG'] = $lang;
    $texts = site_translations()[$lang];
    // the rotation's pages keep their texts beside the code
    $code = implode('', array_map('file_get_contents', array_merge(glob(ZS_ROOT . '/pages/*.php'), glob(ZS_ROOT . '/lib/*.php'))));
    preg_match_all($lang === 'en' ? "~rot_label\('([^'\\\\]+)'~" : "~rot_label\('[^'\\\\]+', ?'([^'\\\\]+)'~", $code, $m);
    $plain = array_values(array_unique(array_merge($texts, $m[1])));
    ob_start();
    page_moderate();
    preg_match_all('~<a class="admin-side-link[^>]*>.*?<span class="admin-side-text">([^<]*)</span>~s', (string) ob_get_clean(), $m);
    $moderation = array_map('html_entity_decode', $m[1]);
    check(count($moderation) > 8, 'the names of the moderation are found');
    $account = array_column(account_tab_list(community_viewer()), 0);
    // the lists of the website's short menu
    $site = [];
    foreach (site_groups(site_pages()) as [$name, $pages]) if ($name !== '') $site[$name] = array_values($pages);
    check(count($site) === 3 && in_array(t('nav_allmaps'), $site[t('nav_maps')], true) && in_array(t('fl_list_title'), $site[t('nav_server')], true), 'the lists of the menu are found');
    // the longest name first: "Player account" before "Account"
    $first = array_combine(array_map(static fn(string $a): string => t('af_menu_' . $a), array_keys(AF_TABS)),
        array_map(static fn(array $tabs): array => array_map(static fn(string $tab): string => t('af_tab_' . $tab), $tabs), AF_TABS)) + [t('nav_account') => $account, t('menu_person') => $account, t('mod_title') => $moderation, t('nav_admin') => array_column(panel_pages(), 0)] + $site;
    foreach ($texts as $key => $text) if (str_contains($text, ' → ') && !in_array($key, NO_WAY, true)) $check($text, "text $key ($lang)", $first, $plain, true);
    // a document has other arrows too; one in bold is a way
    foreach (DOCUMENTS[$lang] as $file) foreach (file(ZS_ROOT . '/../' . $file) as $n => $line) if (preg_match('~ (?:→|->|>) ~u', $line)) {
        $check($line, "$file:" . ($n + 1), $first, $plain, false);
        preg_match_all('~\*\*([^*]* → [^*]*)\*\*~', $line, $bold);
        foreach ($bold[1] as $way) $check($way, "$file:" . ($n + 1), $first, $plain, true);
    }
}
check($checked > 60, "the ways are found ($checked)");
echo "The names of the menus OK ($checked)\n";
