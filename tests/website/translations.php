<?php
// php tests/website/translations.php: every word of the website in English and Polish with the same arguments; a file of
// words that comes later never replaces a word silently; every constant key the pages ask t() for is a word.
declare(strict_types=1);
require __DIR__.'/common.inc';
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
// array_replace_recursive replaces an older word without a sound, so the text on another page changes unnoticed. The
// functions in the order of site_translations(); the known second versions, each with the function that has it:
const WORDS_TWICE = [
    'lang_words_full' => ['nav_maps'],
    'lang_words_720' => ['help_cm_group_mods'],
    'lang_words_730' => ['search_ph'],
    'lang_words_752' => ['acc_link_help', 'acc_link_bad'],
    'lang_words_754' => ['mf_col_help', 'mf_help', 'mf_effects', 'mf_lead', 'mf_check_hint', 'mf_link_hint', 'mf_link_q', 'mf_n_only'],
    'lang_words_761' => ['snd_pre_help'],
    'lang_words_780' => ['webchat_queued', 'webchat_help', 'chat_lines_help_sent', 'webchat_gap', 'webchat_minute', 'webchat_server_minute', 'webchat_repeat',
        'snd_ev_comment', 'snd_admin_defaults', 'mail_cat_requests_help'],
    'lang_words_7121' => ['af_days_since'],
];
$web = __DIR__ . '/../../website/';
check(preg_match('/return array_replace_recursive\((.*?)\);\n/s', aft_source($web . 'lib/lang.php'), $list) === 1, 'the list of site_translations()');
preg_match_all('/lang_words\w*(?=\(\))/', $list[1], $functions);
$defined = [];
foreach (glob($web . 'lib/lang*.php') as $file) {
    preg_match_all('/^function (lang_words\w*)\(/m', aft_source($file), $found);
    $defined = array_merge($defined, $found[1]);
}
same([], array_diff($defined, $functions[0]), 'every function of words is in the list of site_translations()');
$older = ['en' => [], 'pl' => []];
foreach ($functions[0] as $function) {
    foreach ($function() as $language => $new) {
        foreach (array_keys(array_intersect_key($new, $older[$language])) as $key) {
            check(in_array($key, WORDS_TWICE[$function] ?? [], true), "$function replaces the older $language word $key");
        }
        $older[$language] += $new;
    }
}
// the words of AntiFake start with af_, but for the name of its group in the menu
foreach (lang_words_antifake() as $new) {
    foreach (array_keys($new) as $key) check(str_starts_with($key, 'af_') || $key === 'adm_group_antifake', "The AntiFake word $key does not start with af_");
}

// t('key') and both sides of t($x ? 'a' : 'b'); a key put together in the code ('af_tab_' . $x) is not constant
$asked = [];
foreach (array_merge([$web . 'index.php'], glob($web . 'lib/*.php'), glob($web . 'pages/*.php'), glob($web . 'tools/*.php')) as $file) {
    $tokens = array_values(array_filter(token_get_all(aft_source($file)),
        static fn($tk): bool => !is_array($tk) || !in_array($tk[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    foreach ($tokens as $i => $tk) {
        if (!is_array($tk) || $tk[0] !== T_STRING || $tk[1] !== 't' || $tokens[$i + 1] !== '('
            || in_array($tokens[$i - 1][0], [T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) continue;
        for ($j = $i + 2, $depth = 1; $depth > 0 && !($depth === 1 && $tokens[$j] === ','); $j++) {
            $part = $tokens[$j];
            if ($part === '(' || $part === '[') $depth++;
            elseif ($part === ')' || $part === ']') $depth--;
            elseif ($depth === 1 && is_array($part) && $part[0] === T_CONSTANT_ENCAPSED_STRING && in_array($tokens[$j - 1], ['(', '?', ':'], true)
                && in_array($tokens[$j + 1], [')', ',', ':'], true)) $asked[substr($part[1], 1, -1)] = basename($file) . ':' . $part[2];
        }
    }
}
foreach ($asked as $key => $where) {
    foreach (['en', 'pl'] as $language) check(isset($words[$language][$key]), "$where asks for $key, which is no $language word");
}
check(count($asked) > 2000, count($asked) . ' constant keys found in the pages');
echo count($keys), " translation keys and format arguments matched in English and Polish, ", count($asked), " of them asked for by name.\n";
