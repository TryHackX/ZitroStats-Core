<?php
declare(strict_types=1);

function server_registry_path(): string
{
    $dir = $GLOBALS['ZS_CFG']['data_dir'] ?? '';
    return $GLOBALS['ZS_CFG']['server_registry_file'] ?? ($dir !== '' ? rtrim($dir,'/\\') : ZS_ROOT.'/data').'/servers.json';
}

function registered_servers(): array
{
    static $rows;
    if ($rows !== null) return $rows;
    $rows = [];
    foreach (($GLOBALS['ZS_CFG']['servers'] ?? [1=>'Server']) as $id=>$name) {
        $rows[(int)$id] = ['name'=>$name, 'mode'=>$GLOBALS['ZS_CFG']['server_modes'][$id] ?? 'mixed'];
    }
    foreach (read_json_file(server_registry_path()) as $id=>$row) {
        if (is_array($row) && isset($row['name'], $row['mode'])) $rows[(int)$id] = $row;
    }
    return $rows;
}

function combined_server_ids($value): array
{
    $registered = registered_servers();
    if ($value === 'all') return array_keys($registered);
    if (!is_string($value) || strlen($value) > 2048 || !preg_match('/^[1-9][0-9]{0,4}(?:,[1-9][0-9]{0,4})+$/D',$value)) return [];
    $ids = array_unique(array_map('intval',explode(',',$value)));
    if (count($ids)<2 || array_diff($ids,array_keys($registered))) return [];
    sort($ids,SORT_NUMERIC);
    return $ids;
}

function all_servers_view(): bool
{
    return ($_GET['s'] ?? '') === 'all' || (bool)combined_server_ids($_GET['s'] ?? '');
}

function selected_servers(): array
{
    $ids = combined_server_ids($_GET['s'] ?? '');
    return $ids ? array_intersect_key(registered_servers(),array_flip($ids)) : registered_servers();
}

function server_scope_param(): string
{
    $value = $_GET['s'] ?? '';
    if ($value === 'all') return 'all';
    $ids = combined_server_ids($value);
    return $ids ? implode(',',$ids) : (string)server_id();
}

// The kinds of server in the registry (7.3.0): climb and mixed (climb with fights) open the climb pages; the game types
// of Soldat the library counts and the mods played on them are servers of fights (kills, rounds, weapons). The kind
// names the server on the pages; the library itself reads the game type of every map.
const SERVER_MODE_GROUPS = [
    'climb' => ['climb', 'mixed'],
    'game' => ['dm', 'pm', 'tm', 'ctf', 'rm', 'inf', 'htf'],
    'mod' => ['tw', 'ttw', 'rscs'],
];

// the types in "game" stand in the order of the numbers the game gives them
const SERVER_MODE_NAMES = ['dm' => 'Deathmatch', 'pm' => 'Pointmatch', 'tm' => 'Teammatch', 'ctf' => 'Capture the Flag', 'rm' => 'Rambomatch',
    'inf' => 'Infiltration', 'htf' => 'Hold the Flag', 'tw' => 'Trenchwar', 'ttw' => 'Tactical Trenchwar'];

function server_modes(): array
{
    return array_merge(...array_values(SERVER_MODE_GROUPS));
}

function server_mode_label(string $mode): string
{
    if ($mode === 'climb') return 'Climb';
    if ($mode === 'mixed') return t('server_mode_mixed');
    return strtoupper($mode) . (isset(SERVER_MODE_NAMES[$mode]) ? ' · ' . SERVER_MODE_NAMES[$mode] : '');
}

// the server the page "Start here" is about: the first one with climbing, null without one
function start_server(): ?int
{
    foreach (registered_servers() as $id=>$row) if (in_array($row['mode'],SERVER_MODE_GROUPS['climb'],true)) return (int)$id;
    return null;
}

// what a pasted link of the start page or of a server says
function servers_description(array $names): string
{
    return t(count($names) === 1 ? 'servers_desc_one' : 'servers_desc', implode(', ',$names));
}

function server_mode(): string
{
    return registered_servers()[server_id()]['mode'] ?? 'mixed';
}

// the address players join a server at as the panel keeps it, "host:port" ('' for an empty field); null when it is none
function server_address_clean(string $text): ?string
{
    $text = trim($text);
    if ($text === '') return '';
    return strlen($text) <= 259 && preg_match('/^(?!.*\.\.)[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?:([1-9][0-9]{0,4})$/iD',$text,$m) && (int)$m[1] <= 65535 ? $text : null;
}

// the address of a server, '' when the admin gave none
function server_address(int $sid): string
{
    return server_address_clean((string)(registered_servers()[$sid]['address'] ?? '')) ?? '';
}

function save_server_entry(int $id, string $name, string $mode, int $edit=0, string $address=''): void
{
    $address = server_address_clean($address);
    if ($address === null) throw new InvalidArgumentException(t('invalid_address'));
    if ($id < 1 || $id > 65535 || $name === '' || mb_strlen($name) > 64 ||
        preg_match('/[[:cntrl:]]/u',$name) || !in_array($mode,server_modes(),true)) {
        throw new InvalidArgumentException(t('invalid_server'));
    }
    $file = server_registry_path();
    $lock = fopen($file.'.lock','c');
    if (!$lock) throw new RuntimeException('Server registry is not writable');
    $tmp = null;
    try {
        if (!flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock server registry');
        $rows = is_file($file) ? json_decode((string)file_get_contents($file),true,64,JSON_THROW_ON_ERROR) : [];
        $exists = isset($rows[$id]) || isset(($GLOBALS['ZS_CFG']['servers'] ?? [1=>'Server'])[$id]);
        if (($edit && ($edit !== $id || !$exists)) || (!$edit && $exists)) throw new InvalidArgumentException(t('server_collision'));
        $rows[$id] = ['name'=>$name,'mode'=>$mode]+($address === '' ? [] : ['address'=>$address]);
        $json = json_encode($rows,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $tmp = tempnam(dirname($file), 'servers-');
        if (!$tmp || file_put_contents($tmp,$json) !== strlen($json) || !rename($tmp,$file)) {
            throw new RuntimeException('Cannot save server registry');
        }
    } finally {
        if ($tmp && is_file($tmp)) unlink($tmp);
        fclose($lock);
    }
}
