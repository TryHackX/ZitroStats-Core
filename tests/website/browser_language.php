<?php
// php tests/website/browser_language.php: a page speaks the language a visitor chose, else the one of the browser (Polish,
// or English for every other), else - robots and the previews of links name none - the one of the site.
declare(strict_types=1);
require __DIR__ . '/common.inc';
require __DIR__ . '/../../website/lib/lang.php';
function cfg(string $key, $default = null) { return $key === 'language' ? $GLOBALS['site'] : $default; }

foreach ([
    'pl-PL,pl;q=0.9,en-US;q=0.8,en;q=0.7' => 'pl',
    'PL' => 'pl',
    'en-US,en;q=0.9,pl;q=0.8' => 'en',
    'de-DE,de;q=0.9' => 'en',
    'pt-BR' => 'en',
    'de, pl;q=0.5, en;q=0.4' => 'pl',
    'pl;q=0.3, en;q=0.8' => 'en',
    'pl;q=0, de' => 'en',
    'plt' => 'en',
    '*' => null,
    '' => null,
    ';;,=' => null,
] as $header => $language) {
    same($language, browser_language((string) $header), 'the language of: ' . $header);
}

$page = static function (string $site, ?string $header, ?string $cookie = null, ?string $chosen = null): string {
    $GLOBALS['site'] = $site;
    $_SERVER = $header === null ? [] : ['HTTP_ACCEPT_LANGUAGE' => $header];
    $_COOKIE = $cookie === null ? [] : ['zslang' => $cookie];
    $_GET = $chosen === null ? [] : ['lang' => $chosen];
    lang_init(false);
    return lang();
};
same(['pl', 'en'], [$page('pl', null), $page('en', null)], 'no header: the language of the site');
same(['en', 'pl'], [$page('pl', 'en-GB'), $page('en', 'pl')], 'the browser before the site');
same(['pl', 'en'], [$page('en', 'en-GB', 'pl'), $page('pl', 'pl', 'en')], 'the choice kept in the cookie before the browser');
same(['en', 'pl'], [$page('pl', 'pl', 'pl', 'en'), $page('en', 'en', 'en', 'pl')], 'the choice of this address before all');
same(['pl', 'en'], [$page('en', 'pl', 'xx', 'yy'), $page('xx', null)], 'values that are no language are passed over');
echo "The language of the browser OK\n";
