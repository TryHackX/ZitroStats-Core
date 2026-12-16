<?php
// php tests/website/fav_counter_json.php: 7.7.0 (audit WWW-30). With the counter of favourites hidden (Admin ->
// Community: fav_counter), the answer of a heart (a map: lib/community.php community_fav and pages/community.php; a
// list: lib/lists.php list_pin) carries no number either: the pages leave it out, and so does the JSON. The scripts
// (assets/app.js) change a number only when one comes. Read from the files: the functions need the whole site and its
// database.
declare(strict_types=1);

function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
function body(string $file, string $function): string
{
    $src = (string) file_get_contents(__DIR__ . '/../../website/' . $file);
    $at = strpos($src, 'function ' . $function . '(');
    if ($at === false) throw new RuntimeException("$function not in $file");
    $next = strpos($src, "\nfunction ", $at + 10);
    return substr($src, $at, $next === false ? null : $next - $at);
}

$fav = body('lib/community.php', 'community_fav');
check(str_contains($fav, "'count'=>community_counter_visible() ? community_fav_count(\$sid, \$target) : null"), 'a map\'s heart: the number only when the counter is shown');
$page = (string) file_get_contents(__DIR__ . '/../../website/pages/community.php');
check(str_contains($page, "+ (\$r['count'] === null ? [] : ['count'=>\$r['count'], 'count_text'=>community_count_text(\$r['count'])])")
    && !str_contains($page, "'count'=>\$r['count'], 'count_text'=>community_count_text(\$r['count']),"), 'its JSON: no number and no words of it when hidden');
$pin = body('lib/lists.php', 'list_pin');
check(preg_match("/if \\(community_counter_visible\\(\\)\\) \\{\\s*\\\$hearts = .*?\\\$out \\+= \\['hearts'=>\\\$hearts, 'hearts_text'=>fmt_num\\(\\\$hearts\\)\\];/s", $pin) === 1
    && !str_contains($pin, "\$out = ['on'=>\$on, 'hearts'=>"), 'a list\'s heart: the number of hearts only when the counter is shown');
$stats = body('lib/lists.php', 'list_stats');
check(str_contains($stats, "['heart', 'hearts', (int) \$l['pins'], t('ml_stat_hearts'), t('ml_hearts_word'), community_counter_visible()]"), 'the same rule as the pages');
$js = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../../website/assets/app.js'));
check(str_contains($js, "if (typeof j.count === 'number') {\n          document.querySelectorAll('[data-fav-count][data-fav-map]')")
    && str_contains($js, "if (typeof j.hearts_text === 'string')"), 'the scripts change a number only when one comes');
echo "Fav counter JSON OK\n";
