<?php
// The words of the page in English and Polish: t('key', ...) fills %s and %d like sprintf.
declare(strict_types=1);

function lang(): string
{
    return $GLOBALS['ZS_LANG'] ?? 'en';
}

// the language of the page: the one chosen now (?lang=, kept in a cookie), the kept one, the browser's, the site's
function lang_init(bool $remember = true): void
{
    if (isset($_GET['lang']) && in_array($_GET['lang'], ['en', 'pl'], true)) {
        $l = $_GET['lang'];
        if ($remember) setcookie('zslang', $l, ['expires' => time() + 365 * 86400, 'path' => base_path(), 'samesite' => 'Lax', 'httponly' => true]);
    } elseif (isset($_COOKIE['zslang']) && in_array($_COOKIE['zslang'], ['en', 'pl'], true)) {
        $l = $_COOKIE['zslang'];
    } else {
        $l = browser_language((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) ?? (string) cfg('language', 'en');
    }
    $GLOBALS['ZS_LANG'] = in_array($l, ['en', 'pl'], true) ? $l : 'en';
}

// Of the header Accept-Language: Polish or English, whichever the browser prefers, English for one that names only other
// languages; null when it names none (robots, the previews of links).
function browser_language(string $header): ?string
{
    $best = $other = null;
    $most = 0.0;
    foreach (explode(',', $header) as $part) {
        if (!preg_match('/^\s*([a-z]{2,8})(?:-[a-z0-9-]+)?\s*(?:;\s*q=([01](?:\.\d{0,3})?)\s*)?$/iD', $part, $m)) continue;
        $code = strtolower($m[1]);
        $q = (float) ($m[2] ?? 1);
        if (in_array($code, ['en', 'pl'], true) && $q > $most) [$best, $most] = [$code, $q];
        $other = 'en';
    }
    return $best ?? $other;
}

// The files of the words, one a topic: lib/lang_<topic>.php gives 'key' => [English, Polish]. A key stands in the file of the
// pages that use it, words of several parts of the website in lang_common.php.
const LANG_TOPICS = ['common', 'menu', 'maps', 'runs', 'player', 'server', 'commands', 'fightlog', 'teleports', 'account', 'lost', 'notifications', 'talk', 'sounds',
    'ratings_lists', 'requests', 'moderation', 'mail', 'panel_runs', 'panel_server', 'panel_status', 'panel_site', 'panel_game_settings', 'antifake'];

function t(string $key, ...$args): string
{
    static $words = null;
    $words ??= lang_words();
    $w = $words[$key][lang() === 'pl' ? 1 : 0] ?? $words[$key][0] ?? $key;
    return $args ? vsprintf($w, $args) : $w;
}

function lang_words(): array
{
    $words = [];
    foreach (LANG_TOPICS as $topic) $words += require __DIR__ . "/lang_$topic.php";
    return $words;
}

// the words by language, for the tests: ['en' => [key => text], 'pl' => [key => text]]
function site_translations(): array
{
    $texts = ['en' => [], 'pl' => []];
    foreach (lang_words() as $key => $word) foreach (['en', 'pl'] as $i => $l) if (isset($word[$i])) $texts[$l][$key] = $word[$i];
    return $texts;
}
