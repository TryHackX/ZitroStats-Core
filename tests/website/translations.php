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
echo count($keys), " translation keys and format arguments matched in English and Polish.\n";
