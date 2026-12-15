<?php
declare(strict_types=1);
require __DIR__.'/../../website/lib/lang.php';

// A translation may reorder positional arguments. Each argument must still have the same type.
function translation_arguments(string $message): array
{
    preg_match_all('/%%|%(?:(\d+)\$)?[+-]?[0-9]*(?:\.\d+)?([bcdeEfFgGosuxX])/', $message, $matches, PREG_SET_ORDER);
    $args = [];
    $next = 1;
    foreach ($matches as $match) {
        if ($match[0] === '%%') continue;
        $position = $match[1] === '' ? $next++ : (int)$match[1];
        $args[$position][$match[2]] = true;
    }
    ksort($args);
    return $args;
}

$words = site_translations();
$keys = array_unique(array_merge(array_keys($words['en']),array_keys($words['pl'])));
foreach ($keys as $key) {
    foreach (['en','pl'] as $language) {
        if (!isset($words[$language][$key]) || $words[$language][$key] === '') {
            throw new RuntimeException("Missing $language translation for $key");
        }
    }
    if (translation_arguments($words['en'][$key]) != translation_arguments($words['pl'][$key])) {
        throw new RuntimeException("Different format arguments for $key");
    }
}
// 7.6.0: array_replace_recursive overwrites an older word without a sound; the words of 7.6.0 add, never replace
$older = array_replace_recursive(lang_words(), lang_words_more(), lang_words_full(), lang_words_maps58(), lang_words_community(), lang_words_720(),
    lang_words_730(), lang_words_750(), lang_words_social(), lang_words_751(), lang_words_752(), lang_words_753(), lang_words_754(), lang_words_754w());
foreach (lang_words_760() as $language => $new) {
    foreach (array_keys($new) as $key) {
        if (isset($older[$language][$key])) throw new RuntimeException("7.6.0 overwrites the older $language word $key");
    }
}
// 7.7.0: the same for the words of 7.7.0 (lib/lang_770.php)
$older = array_replace_recursive($older, lang_words_760(), lang_words_761());
foreach (lang_words_770() as $language => $new) {
    foreach (array_keys($new) as $key) {
        if (isset($older[$language][$key])) throw new RuntimeException("7.7.0 overwrites the older $language word $key");
    }
}
// 7.10.0: the words of AntiFake (lib/lang_antifake.php) add, never replace, and each starts with af_
$older = array_replace_recursive($older, lang_words_770(), lang_words_mail(), lang_words_780(), lang_words_781(), lang_words_790());
foreach (lang_words_antifake() as $language => $new) {
    foreach (array_keys($new) as $key) {
        if (isset($older[$language][$key])) throw new RuntimeException("AntiFake overwrites the older $language word $key");
        // the one exception is the label of the menu group, named in PLAN.md 7.1
        if (strncmp($key, 'af_', 3) !== 0 && $key !== 'adm_group_antifake') throw new RuntimeException("The AntiFake word $key does not start with af_");
    }
}
// 7.12.2: the words of 7.12.2 (lib/lang_7122.php) add, never replace
$older = array_replace_recursive($older, lang_words_antifake(), lang_words_fightlog(), lang_words_7121());
foreach (lang_words_7122() as $language => $new) {
    foreach (array_keys($new) as $key) {
        if (isset($older[$language][$key])) throw new RuntimeException("7.12.2 overwrites the older $language word $key");
    }
}
echo count($keys), " translation keys and format arguments matched in English and Polish.\n";
