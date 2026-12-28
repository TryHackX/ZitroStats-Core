<?php
// php tests/website/translations.php: every word of the website in English and Polish with the same arguments; every word
// stands once in each language; every constant key the pages ask t() for is a word, and every word is asked for.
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
$web = __DIR__ . '/../../website/';
check(preg_match('/return array_replace_recursive\((.*?)\);\n/s', aft_source($web . 'lib/lang.php'), $list) === 1, 'the list of site_translations()');
preg_match_all('/lang_words\w*(?=\(\))/', $list[1], $functions);
$defined = [];
foreach (glob($web . 'lib/lang*.php') as $file) {
    preg_match_all('/^function (lang_words\w*)\(/m', aft_source($file), $found);
    $defined = array_merge($defined, $found[1]);
}
same([], array_diff($defined, $functions[0]), 'every function of words is in the list of site_translations()');
// A word that stands twice in a language: the later one wins without a sound (array_replace_recursive, or PHP itself inside
// one array), and a correction of the other one changes nothing.
$stands = [];
foreach (glob($web . 'lib/lang*.php') as $file) {
    foreach (preg_split('/^(?=function )/m', aft_source($file)) as $part) {
        if (!str_starts_with($part, 'function lang_words')) continue;
        $tokens = array_values(array_filter(token_get_all('<?php ' . $part), static fn($tk): bool => !is_array($tk) || $tk[0] !== T_WHITESPACE));
        foreach ($tokens as $i => $tk) {
            if (is_array($tk) && $tk[0] === T_CONSTANT_ENCAPSED_STRING && is_array($tokens[$i + 1]) && $tokens[$i + 1][0] === T_DOUBLE_ARROW) {
                $stands[substr($tk[1], 1, -1)][] = basename($file);
            }
        }
    }
}
unset($stands['en'], $stands['pl']);
foreach ($keys as $key) {
    check(count($stands[$key] ?? []) === 2, "$key does not stand once in each language: " . implode(', ', $stands[$key] ?? []));
}
// the words of AntiFake start with af_, but for the name of its group in the menu
foreach (lang_words_antifake() as $new) {
    foreach (array_keys($new) as $key) check(str_starts_with($key, 'af_') || $key === 'adm_group_antifake', "The AntiFake word $key does not start with af_");
}

// $asked: t('key') and both sides of t($x ? 'a' : 'b'); a key put together in the code ('af_tab_' . $x) is not constant.
// $named: every word of every text in the code. $begun: the beginnings of the keys put together, 'af_tab_' . $x or
// "af_tab_$x" anywhere, and t('nt_fav_map' . $x) without the "_" at its end only inside t().
$asked = $named = $begun = [];
foreach (array_merge([$web . 'index.php'], glob($web . 'lib/*.php'), glob($web . 'pages/*.php'), glob($web . 'tools/*.php')) as $file) {
    $source = aft_source($file);
    if (str_starts_with(basename($file), 'lang')) $source = implode('', preg_grep('/^function lang_words/', preg_split('/^(?=function )/m', $source), PREG_GREP_INVERT));
    $tokens = array_values(array_filter(token_get_all($source),
        static fn($tk): bool => !is_array($tk) || !in_array($tk[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    foreach ($tokens as $i => $tk) {
        if (is_array($tk) && in_array($tk[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
            $text = $tk[0] === T_CONSTANT_ENCAPSED_STRING ? substr($tk[1], 1, -1) : $tk[1];
            $named += array_fill_keys(preg_split('/\W+/', $text), true);
            if (($tokens[$i + 1] === '.' || $tk[0] === T_ENCAPSED_AND_WHITESPACE) && preg_match('/(?:^|\W)([a-z]\w*_)$/', $text, $m)) $begun[$m[1]] = true;
        }
        if (!is_array($tk) || $tk[0] !== T_STRING || $tk[1] !== 't' || $tokens[$i + 1] !== '('
            || in_array($tokens[$i - 1][0], [T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) continue;
        for ($j = $i + 2, $depth = 1; $depth > 0 && !($depth === 1 && $tokens[$j] === ','); $j++) {
            $part = $tokens[$j];
            if ($part === '(' || $part === '[') $depth++;
            elseif ($part === ')' || $part === ']') $depth--;
            elseif ($depth === 1 && is_array($part) && $part[0] === T_CONSTANT_ENCAPSED_STRING && in_array($tokens[$j - 1], ['(', '?', ':'], true)) {
                if (in_array($tokens[$j + 1], [')', ',', ':'], true)) $asked[substr($part[1], 1, -1)] = basename($file) . ':' . $part[2];
                if ($tokens[$j + 1] === '.') $begun[substr($part[1], 1, -1) . '_'] = true;
            }
        }
    }
}
foreach ($asked as $key => $where) {
    foreach (['en', 'pl'] as $language) check(isset($words[$language][$key]), "$where asks for $key, which is no $language word");
}
check(count($asked) > 2000, count($asked) . ' constant keys found in the pages');
$unused = [];
foreach ($keys as $key) {
    // pages/player.php puts the name of the game mode in front of these
    if (isset($named[$key]) || preg_match('/^(rambo|htf)_/', $key)) continue;
    for ($known = false, $p = strlen($key); !$known && ($p = strrpos(substr($key, 0, $p), '_')) !== false;) $known = isset($begun[substr($key, 0, $p + 1)]);
    if (!$known) $unused[] = $key;
}
same([], $unused, 'every word is asked for by a page');
echo count($keys), " translation keys and format arguments matched in English and Polish, ", count($asked), " of them asked for by name.\n";
