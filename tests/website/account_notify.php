<?php
// php tests/website/account_notify.php: which notifications come and which of them by e-mail are chosen on one page of the
// account (p=account&tab=notify, pages/account.php). Its sections fold, and the form sends the folded ones too. Every way to
// the choice leads there, also from the page Privacy, where e-mails sent earlier lead. A sign-in leads back to every page of
// the account. While the website sends no notifications, the header leads to "My requests" in their place.
declare(strict_types=1);
require __DIR__ . '/whole_site.inc';

function drawn(callable $what, ...$args): string
{
    ob_start();
    $what(...$args);
    return (string) ob_get_clean();
}

$quiet = isset($argv[1]);
whole_site('player', [1 => ['Climb', 'climb'], 2 => ['RSCS', 'rscs']], [], ['community.json' => ['notify' => !$quiet]]);
require ZS_ROOT . '/pages/account.php';
require ZS_ROOT . '/pages/notifications.php';
require ZS_ROOT . '/pages/talk.php';
foreach (['zs_web_mail' => 'x', 'zs_web_mail_prefs' => 'owner, cats, server_id, profile_id, paused, lang', 'zs_mail_contacts' => 'server_id, profile_id, email'] as $table => $columns) db()->exec("CREATE TABLE $table ($columns)");
$_GET = ['s' => '1', 'p' => 'account'];
if ($quiet) {
    echo json_encode([array_map(static fn(array $l): array => [$l[0], $l[1]], person_links()), array_column(account_menu(account_tab_list(community_viewer())), 0)]);
    exit;
}

// ---------------- the page ----------------
$_SERVER['QUERY_STRING'] = 's=2&p=account&tab=notify';
$page = drawn('account_community', 'notify');
check(str_contains($page, '<h1>') && str_contains($page, 'id="notify-prefs"') && str_contains($page, 'id="mail-prefs"'), 'both choices stand on the page');
$form = explode('</form>', explode('id="notify-prefs"', $page)[1])[0];
$sections = array_slice(explode('<details', $form), 1);
check(count($sections) > 4 && str_contains($sections[0], ' open>') && substr_count($form, ' open>') === 1, 'the first section is open, the others fold');
preg_match_all('~<input type="checkbox" name="nt_(\w+)" value="1"[^>]*?( disabled)?>~', implode('', $sections), $boxes);
preg_match('~name="nt_shown" value="([^"]*)"~', $form, $shown);
$chosen = array_values(array_filter($boxes[1], static fn(string $type, int $i): bool => $boxes[2][$i] === '', ARRAY_FILTER_USE_BOTH));
same(explode(',', $shown[1] ?? ''), $chosen, 'the form names every choice of every section');
check(count($chosen) > 10 && !array_diff($chosen, array_keys(NOTIFY_DEFAULTS)), 'and they are types of notifications');
preg_match('~name="back" value="([^"]*)"~', $form, $back);
$_POST['back'] = html_entity_decode($back[1]);
same('/index.php?s=2&p=account&tab=notify#notify-prefs', talk_back(), 'the saved form comes back to its card, on the same server');

// ---------------- the ways to it ----------------
$link = 'href="' . h(url(['p' => 'account', 'tab' => 'notify']));
$privacy = drawn('account_community', 'privacy');
check(str_contains($privacy, $link) && !str_contains($privacy, 'name="nt_') && !str_contains($privacy, 'id="mail-prefs"'), 'Privacy leads to the page and has the choices no more');
check(str_contains(notifications_links(true), $link . '#notify-prefs"'), 'the list of notifications leads to it');
$sounds = drawn('account_community', 'sounds');
check(str_contains($sounds, h(t('snd_off_too')) . ' <a ' . $link . '#notify-prefs"'), 'the sounds say what a switched off notification does');
check(substr_count($sounds, '<details') > 4 && substr_count($sounds, ' open>') === 1, 'and fold the same way');
$event = array_key_first(array_filter(FOLLOW_TYPE, static fn(string $type): bool => NOTIFY_DEFAULTS[$type] !== 2));
check(str_contains(follow_off_note(['notify_prefs' => json_encode([FOLLOW_TYPE[$event] => 0])], [$event]), $link . '#notify-prefs"'), 'the note of a followed player');
foreach (['lib/mail.php' => 'p=account&tab=notify', 'pages/mail.php' => "'tab' => 'notify']) . '#mail-prefs'"] as $file => $way) {
    $source = aft_source(ZS_ROOT . "/$file");
    check(str_contains($source, $way) && !preg_match("~tab(=|' ?=> ?')privacy~", $source), "$file leads to it");
}

// ---------------- the return after a sign-in ----------------
foreach (array_keys(account_tab_list(community_viewer())) as $tab) {
    if ($tab === '' || in_array($tab, ACCOUNT_PAGES, true)) continue;
    $_GET = ['s' => '1', 'p' => 'account', 'tab' => $tab];
    same(['back' => 'account', 'tab' => $tab], player_destination(), "a sign-in leads back to the page $tab");
}

[$person, $account] = json_decode(whole_site_as(__FILE__, 'quiet'), true);
same(['My requests', '/index.php?s=1&p=requests'], $person['notifications'], 'without notifications the header leads to the requests');
check(in_array('My maps', $account, true) && !in_array('Notifications', $account, true), 'and the account has no list of them');
echo "The settings of notifications OK\n";
