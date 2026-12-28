<?php
// php tests/website/list_names.php: the names of maps pasted or sent as a file for a list (lib/list_names.php). They are read
// in every form people have them in, in their order; a name with spaces or commas is one map; what the server does not have is
// named and the closest map offered; a list keeps the order of the paste, and a full one says what did not fit.
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
require ZS_ROOT . '/lib/list_names.php';
require ZS_ROOT . '/lib/allmaps.php';

function asset_dirs(string $kind, int $sid): array { return []; }
function registered_map_names(int $sid, array $names): array { return array_combine(array_map('mb_strtolower', $names), $names); }

$names = ['ctf_Ash', 'ctf_Kampf', 'Żaba', 'Dead Space', 'Dead', 'Foo, Bar', 'Map (v2)', '-=[x]=-', '1337', '1. Climb', 'a+b', "Devil's"];
$known = array_combine(array_map('mb_strtolower', $names), $names);
$read = static function (string $text) use ($known): array {
    $r = list_names_read($text, $known);
    return [implode('|', $r['maps']), implode('|', $r['unknown'])];
};
$reads = static function (string $want, string $text, string $what, string $unknown = '') use ($read): void { same([$want, $unknown], $read($text), $what); };

$reads('ctf_Kampf|ctf_Ash|Żaba', "ctf_Kampf\r\nCTF_ASH\rżaba\nctf_kampf\n", 'a line each, any line ends and letter case, each map once and in its order');
$reads('ctf_Ash|ctf_Kampf|Dead|Żaba', "ctf_Ash, ctf_Kampf;Dead\tŻaba", 'separators');
$reads('ctf_Ash|ctf_Kampf|Żaba', "ctf_Ash|ctf_Kampf  \u{A0}Żaba", 'the bar and spaces');
$reads('ctf_Ash|Dead Space|ctf_Kampf', "\"ctf_Ash\";\"Dead Space\";\"12\"\n['ctf_Kampf']", 'quotes and brackets');
$reads('ctf_Ash|Żaba|Foo, Bar', '["ctf_Ash", "maps\/\u017baba.pms", {"map": "Foo, Bar", "size": 5}]', 'JSON with its escapes');
$reads('ctf_Ash|ctf_Kampf', "[\n \"ctf_Ash\",\n \"ctf_Kampf\",\n", 'a piece of JSON');
$reads('ctf_Ash|ctf_Kampf|Żaba|Dead Space|Dead', "1. ctf_Ash\n2) ctf_Kampf\n#3 Żaba\n- Dead Space\n• Dead\n", 'numbers and bullets');
$reads('1. Climb|1337|-=[x]=-|a+b', "1. Climb\n1337\n-=[x]=-\n+ a+b", 'which a name may begin with itself');
$reads('ctf_Ash|ctf_Kampf|Dead Space|Map (v2)|Żaba', "ctf_Ash.pms\nmaps/ctf_Kampf.PMS\nC:\\Program Files\\Soldat\\maps\\Dead Space.pms\n(\"maps\\Map (v2).smap\")\n/srv/my maps/Żaba", 'extensions and paths');
$reads('ctf_Ash|ctf_Kampf|Dead|Żaba', "maps/ctf_Ash.pms, maps/ctf_Kampf.pms\nmaps/Dead maps/Żaba", 'several paths in a line');
$reads('ctf_Ash|Foo, Bar|Żaba|Dead Space', "https://stats.example/index.php?s=1&p=map&map=ctf_Ash\n1. http://x.test/?p=map&amp;map=Foo%2C+Bar&s=2 https://x.test/?map=%C5%BBaba#top\n[url=https://x.test/?map=Dead+Space]here[/url]", 'links to maps');
$reads('ctf_Ash', "// from the packer\n   //ctf_Kampf\nctf_Ash", 'comments');
$reads('Dead Space|Foo, Bar|Dead', "Dead Space\nFoo, Bar\nDead", 'a whole line that is a map wins');
$reads("Devil's|ctf_Ash", "Devil's, ctf_Ash", 'an apostrophe is no quote');
$reads('ctf_Ash', "7\tctf_Ash\t128\t-\t12:30\nctf_Foo ctf_Ash", 'the numbers beside a map are no names', 'ctf_Foo');
$reads('ctf_Ash', "these, words are; nothing\nctf_Ash and Kampf\n3. Nothing Here.pms\nNOTHING here\n---\n", 'a line without a map is told whole, once', 'these, words are; nothing|and|Kampf|Nothing Here');
$reads('', "\u{202E}x\u{200B} y", 'letters that hide or turn the text do not reach a page', 'x y');

foreach (['UTF-8 with a mark' => "\xEF\xBB\xBFŻaba", 'UTF-16 of Notepad' => "\xFF\xFE" . mb_convert_encoding("Żaba", 'UTF-16LE', 'UTF-8'), 'the other UTF-16' => "\xFE\xFF" . mb_convert_encoding("Żaba", 'UTF-16BE', 'UTF-8'),
    'the code page of the game' => "\xAFaba", 'UTF-8' => 'Żaba'] as $what => $bytes) same('Żaba', list_names_text($bytes), $what);

$near = static fn(string $name): ?string => list_name_near($name, $known);
same(['ctf_Ash', 'ctf_Kampf', 'Dead Space', 'Żaba', '1337'], array_map($near, ['ctf_ahsh', 'ctf_Kampff', 'Dead_Space', 'Zaba', '1338']), 'the closest map');
same([null, null, null], array_map($near, ['ctf_Laos', 'xyz', 'Kampf']), 'none when the difference is not small');
$start = microtime(true);
$many = [];
for ($i = 0; $i < 8000; $i++) $many["ctf_map_$i"] = "ctf_Map_$i";
same(8000, count(list_names_read(implode("\n", $many), $many)['maps']), 'thousands of maps');
list_names_read(str_repeat("nothing of this is a map at all\n", 8000), $many);
check(microtime(true) - $start < 5, 'also quickly');

// ---------------- into a list ----------------
moderation_site('member', ['lists' => true, 'list_items_max' => 10]);
db()->exec('CREATE TABLE zs_maps (server_id INTEGER, name TEXT)');
foreach ($names as $name) q('INSERT INTO zs_maps VALUES (1, ?)', [$name]);
q("INSERT INTO zs_climb_maps (server_id, map_name) VALUES (1, 'kz_Tower'), (2, 'other_server')");
$viewer = community_viewer();
$new = list_add_names($viewer, 0, "Żaba\nctf_Kampf\nctf_Ashh\nkz_tower\nother_server\n", 'Hard');
same('List "Hard" created: 3 maps. Not on the server: ctf_Ashh, other_server.', $new['message'], 'what the server does not have is named');
$on = static fn(): array => array_column(list_items($new['id']), 'name');
same(['Żaba', 'ctf_Kampf', 'kz_Tower'], $on(), 'the order of the paste is the order of the list');
check(max(array_column(list_items($new['id']), 'created')) <= time(), 'the times that keep it lie before now');
$offers = list_names_offers(list_row($new['id']), list_items($new['id']));
check(str_contains($offers, 'name="map" value="ctf_Ash"') && substr_count($offers, '<form') === 1, 'the closest map is offered');
list_toggle($viewer, $new['id'], 'ctf_Ash', true);
same('', list_names_offers(list_row($new['id']), list_items($new['id'])), 'until it is on the list');
$more = list_add_names($viewer, $new['id'], "Dead, ctf_ash\n1337\nDead Space\n\"Foo, Bar\"\nMap (v2)\n-=[x]=-\na+b\n1. Climb");
same('Added to "Hard": 6 maps. Already on it: 1. A list holds at most 10 maps, no room for 2: a+b, 1. Climb.', $more['message'], 'what did not fit is named too');
same(['Żaba', 'ctf_Kampf', 'kz_Tower', 'ctf_Ash', 'Dead', '1337', 'Dead Space', 'Foo, Bar', 'Map (v2)', '-=[x]=-'], $on(), 'later maps come after the earlier ones');
check(str_starts_with(refusal(static fn() => list_add_names($viewer, $new['id'], "nowhere\nneither")), '422 None of these is a map of this server: nowhere, neither.'), 'nothing known: nothing saved');
same(['422 ' . t('ml_names_empty'), 'List "Empty" created.'], [refusal(static fn() => list_add_names($viewer, $new['id'], " \n")), list_add_names($viewer, 0, '', 'Empty')['message']], 'no names: only a new list may be empty');
check(str_starts_with(refusal(static fn() => list_add_names(['owner' => community_owner('steam:4')] + $viewer, $new['id'], 'ctf_Ash')), '404 '), "another member's list is not changed");

$_POST['names'] = str_repeat('a', LIST_NAMES_MAX + 1);
check(str_starts_with(refusal('list_names_posted'), '413 '), 'a paste has a limit');
$_POST['names'] = "PK\x03\x04\0\0";
same('422 ' . t('ml_names_no_text'), refusal('list_names_posted'), 'no file but a text');
$_POST['names'] = '';
$_FILES['file'] = ['error' => UPLOAD_ERR_INI_SIZE, 'size' => 0, 'tmp_name' => ''];
check(str_starts_with(refusal('list_names_posted'), '413 '), 'nor a file');
$html = list_names_check(1, "ctf_Ash\nctf_Kampff\n<b>");
check(str_contains($html, 'Maps found: 1') && str_contains($html, 'data-ml-fix="ctf_Kampff" data-ml-with="ctf_Kampf"') && str_contains($html, '<span>b</span>'), 'the page tells what a paste would add');
echo "Names of a list OK\n";
