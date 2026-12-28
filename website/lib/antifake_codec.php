<?php
// AntiFake Extended (2.1.1 and 2.2.0) read by the website: the records of the shared database (Engine = mysql) taken
// apart in PHP, byte for byte as the library writes them - an account (af_db_profiles.data) and a place
// (af_db_geo.data) - and their text, dates, plain names and the likeness of two names made the way the library makes
// them (PLAN.md 3.3). No iconv: the code pages are the tables of mysqlwire.pas. Pure functions without a database: the
// index (lib/antifake_index.php) builds on them, and tests/website/antifake_codec.php compares them with the fixtures
// the library itself writes (tests/website/fixtures/antifake/).
declare(strict_types=1);

require_once __DIR__ . '/antifake_similarity.php';

const AF_DATA_FORMAT = 6;           // the row 'format' of af_db_meta this reader knows (AF_DATA_FORMAT of AntiFake)
const AF_MAX_LIST = 100000;         // a list or a visit count above this is a damaged record (UnpackProfile)
const AF_MAX_VISITS = 200;          // the visits the library keeps of an account (MAX_VISITS_HARD, KeepNewestVisits)
const AF_RECORD_MIN = 341;          // index 4 + TBinaryProfile 200 + four list counts 16 + visit count 4 + TSteamInfo 117
const AF_OTHER_SIZE = 109;          // TBinaryOtherData
const AF_VISIT_SIZE = 92;           // TVisitEntry
const AF_STEAM_SIZE = 117;          // TSteamInfo
const AF_GEO_SIZE = 515;            // TGeoEntry
const AF_STEAM_BASE = 76561197960265728;
const AF_RECORDER_IP = '0.0.0.0';   // the address the demo recorder of a server plays from (F-25)
const AF_KIND_NAME = 0;             // the four lists of an account, in the order of the record (KIND_* of AntiFake)
const AF_KIND_STEAM = 1;
const AF_KIND_COMPUTER = 2;
const AF_KIND_ADDRESS = 3;
const AF_LINK_COMPUTER = 1;         // what two accounts have in common (LINK_* of af_profiles.inc)
const AF_LINK_ADDRESS = 2;
const AF_LINK_STEAM = 4;
const AF_LINK_NETWORK = 8;
const AF_DATE_NEVER = 2958465.0;    // TDateTime 9999-12-31: a date at or past it is no date (MyDate)

// Windows-1250 and Windows-1252, bytes 0x80..0xFF (mysqlwire.pas CP1250, CP1252): a byte Windows leaves undefined
// keeps its own code point, as in the library
const AF_CP1250 = [
    0x20AC, 0x0081, 0x201A, 0x0083, 0x201E, 0x2026, 0x2020, 0x2021, 0x0088, 0x2030, 0x0160, 0x2039, 0x015A, 0x0164, 0x017D, 0x0179,
    0x0090, 0x2018, 0x2019, 0x201C, 0x201D, 0x2022, 0x2013, 0x2014, 0x0098, 0x2122, 0x0161, 0x203A, 0x015B, 0x0165, 0x017E, 0x017A,
    0x00A0, 0x02C7, 0x02D8, 0x0141, 0x00A4, 0x0104, 0x00A6, 0x00A7, 0x00A8, 0x00A9, 0x015E, 0x00AB, 0x00AC, 0x00AD, 0x00AE, 0x017B,
    0x00B0, 0x00B1, 0x02DB, 0x0142, 0x00B4, 0x00B5, 0x00B6, 0x00B7, 0x00B8, 0x0105, 0x015F, 0x00BB, 0x013D, 0x02DD, 0x013E, 0x017C,
    0x0154, 0x00C1, 0x00C2, 0x0102, 0x00C4, 0x0139, 0x0106, 0x00C7, 0x010C, 0x00C9, 0x0118, 0x00CB, 0x011A, 0x00CD, 0x00CE, 0x010E,
    0x0110, 0x0143, 0x0147, 0x00D3, 0x00D4, 0x0150, 0x00D6, 0x00D7, 0x0158, 0x016E, 0x00DA, 0x0170, 0x00DC, 0x00DD, 0x0162, 0x00DF,
    0x0155, 0x00E1, 0x00E2, 0x0103, 0x00E4, 0x013A, 0x0107, 0x00E7, 0x010D, 0x00E9, 0x0119, 0x00EB, 0x011B, 0x00ED, 0x00EE, 0x010F,
    0x0111, 0x0144, 0x0148, 0x00F3, 0x00F4, 0x0151, 0x00F6, 0x00F7, 0x0159, 0x016F, 0x00FA, 0x0171, 0x00FC, 0x00FD, 0x0163, 0x02D9,
];
const AF_CP1252 = [
    0x20AC, 0x0081, 0x201A, 0x0192, 0x201E, 0x2026, 0x2020, 0x2021, 0x02C6, 0x2030, 0x0160, 0x2039, 0x0152, 0x008D, 0x017D, 0x008F,
    0x0090, 0x2018, 0x2019, 0x201C, 0x201D, 0x2022, 0x2013, 0x2014, 0x02DC, 0x2122, 0x0161, 0x203A, 0x0153, 0x009D, 0x017E, 0x0178,
];
// the letters of Latin Extended-A (U+0100..U+017F) as the closest plain letter (af_settings.inc LATIN_A_PLAIN)
const AF_LATIN_A_PLAIN = 'AaAaAaCcCcCcCcDdDdEeEeEeEeEeGgGgGgGgHhHhIiIiIiIiIiIiJjKkkLlLlLlL'
    . 'lLlNnNnNnnNnOoOoOoOoRrRrRrSsSsSsSsTtTtTtUuUuUuUuUuUuWwYyYZzZzZzs';

// ---------------- code pages (mysqlwire.pas) ----------------

// the code point of a byte in a code page (CodePointOf): 1250 by its table, 1252 by its table up to 0x9F and as
// Latin-1 above, every other code page as the byte itself
function af_cp_point(int $b, int $codepage): int
{
    if ($b < 0x80) return $b;
    if ($codepage === 1250) return AF_CP1250[$b - 0x80];
    if ($codepage === 1252) return $b <= 0x9F ? AF_CP1252[$b - 0x80] : $b;
    return $b;
}

// a code point as UTF-8 the way PutUtf8 writes it (the tables have nothing above U+FFFF)
function af_utf8_char(int $cp): string
{
    if ($cp < 0x80) return chr($cp);
    if ($cp < 0x800) return chr(0xC0 | ($cp >> 6)) . chr(0x80 | ($cp & 0x3F));
    return chr(0xE0 | ($cp >> 12)) . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
}

// the byte -> UTF-8 map of the upper half of a code page, made once
function af_cp_map(int $codepage): array
{
    static $maps = [];
    if (!isset($maps[$codepage])) {
        $m = [];
        for ($b = 0x80; $b <= 0xFF; $b++) $m[chr($b)] = af_utf8_char(af_cp_point($b, $codepage));
        $maps[$codepage] = $m;
    }
    return $maps[$codepage];
}

// CodepageToUtf8: bytes of a code page as UTF-8; 65001 means the bytes are UTF-8 already (cleaned)
function af_cp_text(string $bytes, int $codepage): string
{
    if ($codepage === 65001) return af_clean_utf8($bytes);
    if ($bytes === '' || !preg_match('/[\x80-\xFF]/', $bytes)) return $bytes;
    return strtr($bytes, af_cp_map($codepage));
}

// Utf8SeqLen: the length of the valid UTF-8 sequence at $i, 0 when there is none (too long a form, a surrogate, past
// U+10FFFF or cut short)
function af_utf8_seq_len(string $s, int $i): int
{
    $b = ord($s[$i]);
    if ($b < 0x80) return 1;
    if (($b & 0xE0) === 0xC0) { $need = 1; $cp = $b & 0x1F; }
    elseif (($b & 0xF0) === 0xE0) { $need = 2; $cp = $b & 0x0F; }
    elseif (($b & 0xF8) === 0xF0) { $need = 3; $cp = $b & 0x07; }
    else return 0;
    if ($i + $need >= strlen($s)) return 0;
    for ($k = 1; $k <= $need; $k++) {
        $c = ord($s[$i + $k]);
        if (($c & 0xC0) !== 0x80) return 0;
        $cp = ($cp << 6) | ($c & 0x3F);
    }
    if (($need === 1 && $cp < 0x80) || ($need === 2 && $cp < 0x800) || ($need === 3 && $cp < 0x10000)
        || ($cp >= 0xD800 && $cp <= 0xDFFF) || $cp > 0x10FFFF) return 0;
    return $need + 1;
}

// CleanUtf8: every byte that is not part of a valid sequence becomes '?'
function af_clean_utf8(string $s): string
{
    if (preg_match('//u', $s)) return $s;
    $out = '';
    $n = strlen($s);
    for ($i = 0; $i < $n;) {
        $len = af_utf8_seq_len($s, $i);
        if ($len === 0) {
            $out .= '?';
            $i++;
        } else {
            $out .= substr($s, $i, $len);
            $i += $len;
        }
    }
    return $out;
}

// Utf8Left: at most $max characters of UTF-8 text
function af_utf8_left(string $s, int $max): string
{
    if (strlen($s) <= $max) return $s;
    $chars = 0;
    $n = strlen($s);
    for ($i = 0; $i < $n; $i++) {
        if ((ord($s[$i]) & 0xC0) !== 0x80 && ++$chars > $max) return substr($s, 0, $i);
    }
    return $s;
}

// the text a column of the library holds: MyStrMax(DbText(bytes), $max) - the code page of the names, cleaned, cut
function af_db_text(string $bytes, int $codepage, int $max): string
{
    return af_utf8_left(af_clean_utf8(af_cp_text($bytes, $codepage)), $max);
}

// the same for bytes the library writes as they are (a Steam id, an address): MyStrMax(bytes, $max)
function af_raw_text(string $bytes, int $max): string
{
    return af_utf8_left(af_clean_utf8($bytes), $max);
}

// Utf8ToCodepage: UTF-8 into a one-byte code page; a broken sequence and a letter the page lacks are '?'
function af_utf8_to_cp(string $s, int $codepage): string
{
    if ($codepage === 65001) return $s;
    static $back = [];
    if (!isset($back[$codepage])) {
        $m = [];
        for ($b = 0xFF; $b >= 0x80; $b--) $m[af_cp_point($b, $codepage)] = chr($b);   // the first byte wins
        $back[$codepage] = $m;
    }
    $out = '';
    $n = strlen($s);
    for ($i = 0; $i < $n;) {
        $b = ord($s[$i]);
        if ($b < 0x80) {
            $out .= $s[$i];
            $i++;
            continue;
        }
        if (($b & 0xE0) === 0xC0) { $need = 1; $cp = $b & 0x1F; }
        elseif (($b & 0xF0) === 0xE0) { $need = 2; $cp = $b & 0x0F; }
        elseif (($b & 0xF8) === 0xF0) { $need = 3; $cp = $b & 0x07; }
        else { $need = 0; $cp = 0; }
        $valid = $need > 0 && $i + $need < $n;
        for ($k = 1; $valid && $k <= $need; $k++) {
            if ((ord($s[$i + $k]) & 0xC0) !== 0x80) $valid = false;
        }
        if (!$valid) {
            $out .= '?';
            $i++;
            continue;
        }
        for ($k = 1; $k <= $need; $k++) $cp = ($cp << 6) | (ord($s[$i + $k]) & 0x3F);
        $i += $need + 1;
        $out .= $cp < 0x80 ? chr($cp) : ($back[$codepage][$cp] ?? '?');
    }
    return $out;
}

// the code page the library keeps places and Steam names in (ConsoleCodepage): 1250 when the names come in 1250
function af_console_cp(int $mysqlCodepage): int
{
    return $mysqlCodepage === 1250 ? 1250 : 1252;
}

// Utf8ToConsole of af_util.inc with GeoTextPlain = 0 (the default): UTF-8 from the web into the console's code page
function af_utf8_to_console(string $s, int $console): string
{
    $out = '';
    $n = strlen($s);
    for ($i = 0; $i < $n;) {
        $start = $i;
        $b = ord($s[$i]);
        $cp = -1;
        $extra = 0;
        if ($b < 0x80) $cp = $b;
        elseif (($b & 0xE0) === 0xC0) { $cp = $b & 0x1F; $extra = 1; }
        elseif (($b & 0xF0) === 0xE0) { $cp = $b & 0x0F; $extra = 2; }
        elseif (($b & 0xF8) === 0xF0) { $cp = $b & 0x07; $extra = 3; }
        if ($cp < 0 || $i + $extra >= $n) {
            $out .= $s[$i];   // not UTF-8 at all: the byte is what the console wants
            $i++;
            continue;
        }
        $broken = false;
        while ($extra > 0) {
            $i++;
            $c = ord($s[$i]);
            if (($c & 0xC0) !== 0x80) { $broken = true; break; }
            $cp = ($cp << 6) | ($c & 0x3F);
            $extra--;
        }
        if ($broken) {
            $out .= $s[$start];
            $i = $start + 1;
            continue;
        }
        $i++;
        $ch = '';
        if ($cp >= 0x80 && $cp !== 0xA0) {
            $ch = af_utf8_to_cp(substr($s, $start, $i - $start), $console);
            if (strlen($ch) !== 1 || $ch === '?') $ch = '';
        }
        if ($cp === 0xA0) {
            $out .= ' ';
        } elseif ($ch !== '') {
            $out .= $ch;
        } elseif ($console !== 1252 && $cp >= 0x80 && $cp <= 0x17F) {
            $out .= af_console_plain($cp);
        } elseif ($cp < 0x100) {
            $out .= chr($cp);
        } elseif ($cp <= 0x17F) {
            $special = [0x152 => "\x8C", 0x153 => "\x9C", 0x160 => "\x8A", 0x161 => "\x9A", 0x178 => "\x9F", 0x17D => "\x8E", 0x17E => "\x9E"];
            $out .= $special[$cp] ?? AF_LATIN_A_PLAIN[$cp - 0x100];
        } else {
            $out .= [0x2018 => "'", 0x2019 => "'", 0x201C => '"', 0x201D => '"', 0x2013 => '-', 0x2014 => '-', 0x2022 => '*',
                0x2026 => '...', 0x20AC => "\x80"][$cp] ?? '?';
        }
    }
    return $out;
}

// the plain letters of Utf8ToConsole for a letter of U+0080..U+017F the console's page lacks (not 1252)
function af_console_plain(int $cp): string
{
    if ($cp >= 0x100) return AF_LATIN_A_PLAIN[$cp - 0x100];
    if ($cp >= 0xC0 && $cp <= 0xC5) return 'A';
    if ($cp >= 0xC8 && $cp <= 0xCB) return 'E';
    if ($cp >= 0xCC && $cp <= 0xCF) return 'I';
    if (($cp >= 0xD2 && $cp <= 0xD6) || $cp === 0xD8) return 'O';
    if ($cp >= 0xD9 && $cp <= 0xDC) return 'U';
    if ($cp >= 0xE0 && $cp <= 0xE5) return 'a';
    if ($cp >= 0xE8 && $cp <= 0xEB) return 'e';
    if ($cp >= 0xEC && $cp <= 0xEF) return 'i';
    if (($cp >= 0xF2 && $cp <= 0xF6) || $cp === 0xF8) return 'o';
    if ($cp >= 0xF9 && $cp <= 0xFC) return 'u';
    return [0xC6 => 'AE', 0xC7 => 'C', 0xD0 => 'D', 0xD1 => 'N', 0xDD => 'Y', 0xDE => 'Th', 0xDF => 'ss', 0xE6 => 'ae',
        0xE7 => 'c', 0xF0 => 'd', 0xF1 => 'n', 0xFD => 'y', 0xFF => 'y', 0xFE => 'th'][$cp] ?? '?';
}

// KeptToConsole (af_util.inc): a text the library keeps (a Steam name) on its way out. Only a run that is UTF-8 in its
// shortest form and that the console can draw is converted - a name a version before 2.1.1 kept as raw UTF-8 - and
// every other byte stays (E-ogonek and Z-dot of 1250, CA AF, read as one letter no console has, stay two letters)
function af_text_kept(string $s, int $console): string
{
    $out = '';
    $n = strlen($s);
    for ($i = 0; $i < $n;) {
        $b = ord($s[$i]);
        $len = 0;
        $cp = 0;
        if (($b & 0xE0) === 0xC0) { $len = 2; $cp = $b & 0x1F; }
        elseif (($b & 0xF0) === 0xE0) { $len = 3; $cp = $b & 0x0F; }
        elseif (($b & 0xF8) === 0xF0) { $len = 4; $cp = $b & 0x07; }
        $ok = $len > 0 && $i + $len <= $n;
        for ($k = 1; $ok && $k < $len; $k++) {
            $c = ord($s[$i + $k]);
            if (($c & 0xC0) !== 0x80) $ok = false;
            else $cp = ($cp << 6) | ($c & 0x3F);
        }
        if ($ok) $ok = $len === 2 ? $cp >= 0x80 : ($len === 3 ? $cp >= 0x800 : $cp >= 0x10000);
        if ($ok) {
            $seq = substr($s, $i, $len);
            $c = af_utf8_to_console($seq, $console);
            $out .= $c === '?' ? $seq : $c;
            $i += $len;
        } else {
            $out .= $s[$i];
            $i++;
        }
    }
    return $out;
}

// a text for a column only shown (a name, a place): every control character (C0, DEL, C1) a space. Keys keep the
// library's exact text, so two entries never fall together and no link appears that the game does not see.
function af_shown(string $utf8): string
{
    return preg_replace('/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', ' ', $utf8) ?? $utf8;
}

// ---------------- dates ----------------

// is a TDateTime a date: not NaN or infinite, after 1899-12-31, before 9999-12-31 (one rule with MyDate)
function af_date_ok(float $d): bool
{
    return is_finite($d) && $d > 1.0 && $d < AF_DATE_NEVER;
}

// the seconds of a TDateTime on the game server's own clock, counted as if it were UTC, or null for "never".
// FormatDateTime of Free Pascal rounds the value to the millisecond and then drops the milliseconds, so 12:00:00.6
// is 12:00:00: MyDate writes exactly that into the database (last_played), and the index must say the same.
function af_dt_unix(float $d): ?int
{
    if (!af_date_ok($d)) return null;
    $ms = (int) floor($d * 86400000.0 + 0.5);
    return intdiv($ms, 1000) - 25569 * 86400;
}

// MyDate of mysqlwire.pas: 'Y-m-d H:i:s' on the game server's wall clock, no time zone, or null for "never"
function af_dt(float $d): ?string
{
    $t = af_dt_unix($d);
    return $t === null ? null : gmdate('Y-m-d H:i:s', $t);
}

// a DATETIME of the game server's wall clock back to its seconds (as if it were UTC)
function af_unix(?string $dt): ?int
{
    if ($dt === null || $dt === '' || !preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $dt, $m)) return null;
    return gmmktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[3], (int) $m[1]);
}

// ---------------- the account record ----------------

function af_i32(string $data, int $off): int
{
    $v = unpack('V', $data, $off)[1];
    return $v >= 0x80000000 ? $v - 0x100000000 : $v;
}

// a text field without a length: up to its first zero byte
function af_field(string $data, int $off, int $size): string
{
    $s = substr($data, $off, $size);
    $z = strpos($s, "\0");
    return $z === false ? $s : substr($s, 0, $z);
}

// a text field with a length (the names, the Steam id, the computer and the address in use, every list entry): Len
// bytes of the field, at most its size, and up to a zero byte - what Copy() of the char array gives in Pascal
function af_counted(string $data, int $off, int $size, int $len): string
{
    if ($len <= 0) return '';
    return af_field($data, $off, min($len, $size));
}

// One account record (af_db_profiles.data) taken apart, every text as its raw bytes. Valid when its length is exactly
// 341 + 109 * (the entries of the four lists) + 92 * (the visits) with every count 0 to 100000 (PLAN.md 3.3); else
// ['ok' => false, 'error' => why]. The four counts of the profile that differ from the lists are a warning.
function af_unpack_profile(string $data): array
{
    $size = strlen($data);
    if ($size < AF_RECORD_MIN) return ['ok' => false, 'error' => 'short record (' . $size . ' bytes)'];
    $index = af_i32($data, 0);
    if ($index < 0) return ['ok' => false, 'error' => 'negative index'];
    $p = 4;
    $h = unpack('vname_len', $data, $p + 64) + unpack('vsteam_len', $data, $p + 98) + unpack('vhwid_len', $data, $p + 132)
        + unpack('vip_len', $data, $p + 158) + unpack('eregister_time/elast_played/Ptime_played/Ptime_spectator/v4c', $data, $p + 160);
    $head = [
        'name' => af_counted($data, $p, 64, $h['name_len']), 'name_len' => $h['name_len'],
        'steam' => af_counted($data, $p + 66, 32, $h['steam_len']), 'steam_len' => $h['steam_len'],
        'hwid' => af_counted($data, $p + 100, 32, $h['hwid_len']), 'hwid_len' => $h['hwid_len'],
        'ip' => af_counted($data, $p + 134, 24, $h['ip_len']), 'ip_len' => $h['ip_len'],
        'register_time' => $h['register_time'], 'last_played' => $h['last_played'],
        'time_played' => $h['time_played'], 'time_spectator' => $h['time_spectator'],
        'counts' => [$h['c1'], $h['c2'], $h['c3'], $h['c4']],
    ];
    $off = $p + 200;
    $lists = [];
    for ($kind = 0; $kind < 4; $kind++) {
        if ($off + 4 > $size) return ['ok' => false, 'error' => 'cut in list ' . $kind];
        $n = af_i32($data, $off);
        $off += 4;
        if ($n < 0 || $n > AF_MAX_LIST) return ['ok' => false, 'error' => 'absurd count in list ' . $kind];
        if ($off + $n * AF_OTHER_SIZE + (3 - $kind) * 4 + 4 + AF_STEAM_SIZE > $size) return ['ok' => false, 'error' => 'cut in list ' . $kind];
        $list = [];
        for ($q = 0; $q < $n; $q++, $off += AF_OTHER_SIZE) {
            $e = unpack('vlen/Cis_active/Cfirst_used/Clast_used/Plogins/Pspectator/Pplayed/efirst_date/elast_date', $data, $off + 64);
            $list[] = ['text' => af_counted($data, $off, 64, $e['len'])] + $e;
        }
        $lists[$kind] = $list;
    }
    if ($off + 4 > $size) return ['ok' => false, 'error' => 'cut before the visits'];
    $v = af_i32($data, $off);
    $off += 4;
    if ($v < 0 || $v > AF_MAX_LIST) return ['ok' => false, 'error' => 'absurd visit count'];
    if ($off + $v * AF_VISIT_SIZE + AF_STEAM_SIZE !== $size) {
        return ['ok' => false, 'error' => ($off + $v * AF_VISIT_SIZE + AF_STEAM_SIZE > $size ? 'cut' : 'extra bytes') . ' (' . $size . ' bytes)'];
    }
    $visits = [];
    for ($q = 0; $q < $v; $q++, $off += AF_VISIT_SIZE) {
        $e = unpack('estarted/Vseconds', $data, $off) + unpack('Cconfidence/Cflags/vservers', $data, $off + 88);
        if ($e['seconds'] >= 0x80000000) $e['seconds'] -= 0x100000000;
        $visits[] = ['started' => $e['started'], 'seconds' => $e['seconds'], 'ip' => af_field($data, $off + 12, 24),
            'name' => af_field($data, $off + 36, 32), 'hwid' => af_field($data, $off + 68, 16),
            'country' => af_field($data, $off + 84, 4), 'confidence' => $e['confidence'], 'flags' => $e['flags'],
            'servers' => $e['servers']];
    }
    $s = unpack('ecreated/efetched/Cvisible/Cvac_bans/Cgame_bans/Ccommunity_ban/Ctrade_ban/vdays_since_last_ban/vfiller', $data, $off + 92);
    $steam = ['steam_id' => af_field($data, $off, 24), 'persona' => af_field($data, $off + 24, 64),
        'country' => af_field($data, $off + 88, 4)] + $s;
    $warn = [];
    if ($index !== 0) $warn[] = 'index ' . $index;
    foreach ($head['counts'] as $kind => $c) {
        if ($c !== count($lists[$kind])) $warn[] = 'count ' . $kind;
    }
    return ['ok' => true, 'warn' => $warn, 'index' => $index, 'head' => $head, 'lists' => $lists, 'visits' => $visits, 'steam' => $steam];
}

// ProfileIsEmpty: an account with no name, Steam id, computer or address; the visits do not count
function af_profile_empty(array $rec): bool
{
    return !$rec['lists'][0] && !$rec['lists'][1] && !$rec['lists'][2] && !$rec['lists'][3];
}

// An account of a server's demo recorder (F-25; the part of IsRecorderAccount one record shows): no time played, no
// computer at all, at least one address and every address 0.0.0.0 (the one in use 0.0.0.0 or none), every visit from
// 0.0.0.0 without a computer. The name does not count; a real player never plays from 0.0.0.0.
function af_is_technical(array $rec): bool
{
    if ($rec['head']['time_played'] !== 0 || $rec['lists'][AF_KIND_COMPUTER] || $rec['head']['hwid'] !== '') return false;
    if (!$rec['lists'][AF_KIND_ADDRESS]) return false;
    foreach ($rec['lists'][AF_KIND_ADDRESS] as $e) {
        if ($e['text'] !== AF_RECORDER_IP) return false;
    }
    if ($rec['head']['ip'] !== '' && $rec['head']['ip'] !== AF_RECORDER_IP) return false;
    foreach ($rec['visits'] as $v) {
        if ($v['ip'] !== AF_RECORDER_IP || $v['hwid'] !== '') return false;
    }
    return true;
}

// KeepNewestVisits: the newest $keep visits in their order (of those that started at the cut, the last ones)
function af_keep_newest(array $visits, int $keep): array
{
    $n = count($visits);
    if ($keep <= 0 || $n <= $keep) return $visits;
    $top = array_fill(0, $keep, 0.0);
    $filled = 0;
    foreach ($visits as $v) {
        $s = $v['started'];
        if ($filled === $keep && $s <= $top[$keep - 1]) continue;
        if ($filled < $keep) $filled++;
        $j = $filled - 1;
        while ($j > 0 && $top[$j - 1] < $s) {
            $top[$j] = $top[$j - 1];
            $j--;
        }
        $top[$j] = $s;
    }
    $cut = $top[$keep - 1];
    $above = 0;
    foreach ($visits as $v) {
        if ($v['started'] > $cut) $above++;
    }
    $room = $keep - $above;
    $kept = [];
    for ($i = $n - 1; $i >= 0; $i--) {
        $s = $visits[$i]['started'];
        if ($s > $cut || ($s == $cut && $room > 0)) {
            if ($s == $cut) $room--;
            $kept[] = $visits[$i];
        }
    }
    return array_reverse($kept);
}

// The columns SharedRow of af_shared.inc writes beside the record (af_db_profiles name, steam, computer, address,
// last_played, time_played), made here from the record: --check-source compares the two (TEST-14). The name and the
// computer in the code page of the names, the Steam id and the address as their bytes; no Steam id is NULL.
function af_header_columns(array $rec, int $codepage): array
{
    $h = $rec['head'];
    return ['name' => af_db_text($h['name'], $codepage, 64), 'steam' => $h['steam'] === '' ? null : af_raw_text($h['steam'], 32),
        'computer' => af_db_text($h['hwid'], $codepage, 32), 'address' => af_raw_text($h['ip'], 46),
        'last_played' => af_dt((float) $h['last_played']), 'time_played' => (int) $h['time_played']];
}

// ---------------- the place record ----------------

// One place (af_db_geo.data, TGeoEntry): exactly 515 bytes, or null
function af_unpack_geo(string $data): ?array
{
    if (strlen($data) !== AF_GEO_SIZE) return null;
    $g = ['ip' => af_field($data, 0, 24), 'continent' => af_field($data, 24, 32), 'continent_code' => af_field($data, 56, 8),
        'country' => af_field($data, 64, 64), 'country_code' => af_field($data, 128, 8), 'region' => af_field($data, 136, 64),
        'city' => af_field($data, 200, 64), 'isp' => af_field($data, 264, 64), 'reverse_dns' => af_field($data, 328, 128),
        'zip' => af_field($data, 456, 16), 'timezone' => af_field($data, 472, 32)];
    return $g + unpack('Cis_mobile/Cis_proxy/Cis_hosting/elast_updated', $data, 504);
}

// ---------------- names and links ----------------

// PlainLetters + LowerCase + SanitizeString (af_profiles.inc) on the raw bytes of a name: the form names are searched
// and compared in - plain letters (UTF-8 and the Polish page both), lower case, no colour codes, digits read as the
// letters they stand for, no punctuation. ASCII only.
function af_name_plain(string $s): string
{
    static $cases = null;
    if ($cases === null) {
        $cases = [0x83 => 'f', 0x8A => 's', 0x9A => 's', 0x8C => 's', 0x9C => 's', 0x8E => 'z', 0x9E => 'z', 0x8F => 'z', 0x9F => 'z',
            0xA3 => 'l', 0xB3 => 'l', 0xA5 => 'a', 0xB9 => 'a', 0xAF => 'z', 0xBF => 'z', 0xC6 => 'c', 0xE6 => 'c', 0xC7 => 'c',
            0xE7 => 'c', 0xD0 => 'd', 0xF0 => 'd', 0xD1 => 'n', 0xF1 => 'n', 0xD8 => 'o', 0xF8 => 'o', 0xDD => 'y', 0xFD => 'y',
            0xFF => 'y', 0xDE => 't', 0xFE => 't', 0xDF => 's'];
        foreach ([[0xC0, 0xC5, 'a'], [0xE0, 0xE5, 'a'], [0xC8, 0xCB, 'e'], [0xE8, 0xEB, 'e'], [0xCC, 0xCF, 'i'], [0xEC, 0xEF, 'i'],
            [0xD2, 0xD6, 'o'], [0xF2, 0xF6, 'o'], [0xD9, 0xDC, 'u'], [0xF9, 0xFC, 'u']] as [$a, $b, $c]) {
            for ($x = $a; $x <= $b; $x++) $cases[$x] = $c;
        }
    }
    $plain = '';
    $n = strlen($s);
    for ($i = 0; $i < $n;) {
        $b = ord($s[$i]);
        $cp = $b;
        $extra = ($b & 0xE0) === 0xC0 ? 1 : (($b & 0xF0) === 0xE0 ? 2 : (($b & 0xF8) === 0xF0 ? 3 : 0));
        if ($extra > 0 && $i + $extra < $n) {
            $cp = $b & ($extra === 1 ? 0x1F : ($extra === 2 ? 0x0F : 0x07));
            for ($k = 1; $k <= $extra; $k++) {
                $c = ord($s[$i + $k]);
                if (($c & 0xC0) !== 0x80) {
                    $cp = $b;
                    $extra = 0;
                    break;
                }
                $cp = ($cp << 6) | ($c & 0x3F);
            }
        } else {
            $extra = 0;
        }
        $i += $extra + 1;
        if ($cp < 0x80) $plain .= chr($cp);
        elseif ($cp >= 0x100 && $cp <= 0x17F) $plain .= AF_LATIN_A_PLAIN[$cp - 0x100];
        elseif (isset($cases[$cp])) $plain .= $cases[$cp];
    }
    $plain = strtr($plain, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    $map = ['0' => 'o', '1' => 'i', '!' => 'i', '|' => 'i', '3' => 'e', '4' => 'a', '@' => 'a', '5' => 's', '$' => 's', '7' => 't',
        '8' => 'b', '9' => 'g'];
    $skip = '()[]{}<>_-."\'`~,;:/\\+=*&%#';
    $out = '';
    $n = strlen($plain);
    for ($i = 0; $i < $n; $i++) {
        $c = $plain[$i];
        if ($c === '^' && $i < $n - 1) {
            $i++;   // a colour code: the caret and the sign after it
            continue;
        }
        if (isset($map[$c])) $c = $map[$c];
        elseif (strpos($skip, $c) !== false) continue;
        if (($c >= 'a' && $c <= 'z') || ($c >= '0' && $c <= '9') || $c === ' ') $out .= $c;
    }
    return $out;
}

// SameText of the library: the same name, a to z in either case; no name at all is the same as nothing
function af_same_name(string $a, string $b): bool
{
    return $a !== '' && strcasecmp($a, $b) === 0;
}

// CalculateSimilarity of two plain names (af_name_plain): 0 when one is empty, else from the table the library's own
// arithmetic made (lib/antifake_similarity.php); past 64 letters (no name is that long) the same formula with a half
// rounded to the even number. Names of signs alone ("***") are both empty here: 100 for one and the same name ($same,
// af_same_name of the names as they are written), else 0
function af_similarity_plain(string $a, string $b, bool $same = false): int
{
    if ($a === '' && $b === '') return $same ? 100 : 0;
    if ($a === '' || $b === '') return 0;
    $len = max(strlen($a), strlen($b));
    $dist = levenshtein($a, $b);
    if ($len <= 64) return AF_SIMILARITY[$len][$dist];
    $x = (1.0 - ($dist / $len)) * 100.0;
    $f = floor($x);
    $r = $x - $f;
    return (int) ($r > 0.5 || ($r == 0.5 && fmod($f, 2.0) != 0.0) ? $f + 1 : $f);
}

// the same for two names as their raw bytes
function af_similarity(string $a, string $b): int
{
    return af_similarity_plain(af_name_plain($a), af_name_plain($b), af_same_name($a, $b));
}

// the same for two accounts (rows of afx_accounts with name and name_plain)
function af_accounts_similarity(array $a, array $b): int
{
    return af_similarity_plain((string) $a['name_plain'], (string) $b['name_plain'], af_same_name((string) $a['name'], (string) $b['name']));
}

// What the bans of an account's Steam profile (a row of afx_accounts) are worth: 'unknown' - Steam has not said yet
// whether there are any, so the zeros mean nothing; 'old' - known from an earlier answer, the last one did not say;
// '' - as Steam said
function af_bans_known(array $acc): string
{
    $unsure = (int) ($acc['bans_unsure'] ?? 0) === 1;
    if ((int) $acc['vac_bans'] + (int) $acc['game_bans'] + (int) $acc['community_ban'] + (int) $acc['trade_ban'] > 0) return $unsure ? 'old' : '';
    return $unsure || ($acc['steam_fetched'] ?? null) === null ? 'unknown' : '';
}

// LinkScoreOf (af_steam.inc): computer 60, Steam 60, address 25, network 10 only without the address, and when the
// names count, a likeness of 90 or more 30, of 75 or more 15, of 60 or more 6; at most 100. [score, signals]
function af_link_score(int $bits, bool $named, int $similarity): array
{
    $score = 0;
    $signals = 0;
    foreach ([[AF_LINK_COMPUTER, 60], [AF_LINK_STEAM, 60], [AF_LINK_ADDRESS, 25]] as [$bit, $points]) {
        if ($bits & $bit) {
            $score += $points;
            $signals++;
        }
    }
    if (($bits & AF_LINK_NETWORK) && !($bits & AF_LINK_ADDRESS)) {
        $score += 10;
        $signals++;
    }
    if ($named) {
        $points = $similarity >= 90 ? 30 : ($similarity >= 75 ? 15 : ($similarity >= 60 ? 6 : 0));
        if ($points) {
            $score += $points;
            $signals++;
        }
    }
    return [min(100, $score), $signals];
}

// Net24Of (af_settings.inc): "83.24.17.9" -> "83.24.17.", an address that is not four numbers stays whole
function af_net24(string $ip): string
{
    $p = -1;
    for ($k = 0; $k < 3; $k++) {
        $p = strpos($ip, '.', $p + 1);
        if ($p === false) return $ip;
    }
    return substr($ip, 0, $p + 1);
}

// The forms one Steam account is written in: S1885850061 (the game, AntiFake, zs_players.site_steam) and
// 76561199846115789 (SteamID64), as SteamToId64 and Id64ToSteam of af_match.inc read them; [] for no Steam account
function af_steam_forms(string $s): array
{
    $t = trim($s);
    if ($t !== '' && ($t[0] === 'S' || $t[0] === 's')) $t = substr($t, 1);
    $t = ltrim($t, '0');
    // a whole number of Int64 (TryStrToInt64), above zero
    if ($t === '' || !preg_match('/^\d{1,19}$/D', $t) || (strlen($t) === 19 && strcmp($t, '9223372036854775807') > 0)) return [];
    $v = (int) $t;
    if ($v < AF_STEAM_BASE) $v += AF_STEAM_BASE;
    $forms = ['S' . ($v - AF_STEAM_BASE), (string) $v];
    return $v > AF_STEAM_BASE ? $forms : [(string) $v];
}

// ---------------- the patterns of time and days of a pair (PLAN.md 3.7, WWW-22, WWW-48) ----------------
// Hints of the website, not results of AntiFake: they never change the score of a pair. Pure functions: the worker
// writes them into afx_links, the panel counts them live for one account, its hints and the candidates by place.

const AF_PATTERN_MIN = 60;          // a visit shorter than this takes no part (mostly the trace of a correction)
const AF_PATTERN_TOLERANCE = 120;   // two visits overlapping by this or more: played at the same time
const AF_PATTERN_GAP = 600;         // a visit starting at most this long after the other's end: a switch of account
const AF_PATTERN_DAYS = 365;        // the window of the days of a pair
const AF_PATTERN_LABEL_DAYS = 14;   // the labels need a window at least this long
const AF_PATTERN_LABEL_EACH = 3;    // ... and each account this many days of its own

// The visits of one account for the patterns, from rows of afa_visits (or afx_visits: no last_seen): [[start, end]]
// sorted by start (the game clock as seconds), only visits of 60 seconds or more; the end is last_seen when the worker
// saw the visit grow, else start + seconds. days: the days a visit of 60 s or more started on; short: the days only a
// shorter one started on.
function af_pattern_visits(array $rows): array
{
    $visits = [];
    $days = [];
    $short = [];
    foreach ($rows as $r) {
        $start = af_unix((string) $r['started']);
        if ($start === null) continue;
        $seconds = (int) $r['seconds'];
        $day = gmdate('Y-m-d', $start);
        if ($seconds < AF_PATTERN_MIN) {
            $short[$day] = true;
            continue;
        }
        $end = $start + $seconds;
        $seen = isset($r['last_seen']) ? af_unix((string) $r['last_seen']) : null;
        if ($seen !== null && $seen > $end) $end = $seen;
        $visits[] = [$start, $end];
        $days[$day] = true;
    }
    usort($visits, static fn(array $x, array $y): int => $x[0] <=> $y[0] ?: $x[1] <=> $y[1]);
    foreach (array_keys($days) as $d) unset($short[$d]);
    return ['visits' => $visits, 'days' => $days, 'short' => $short];
}

// The switches of account and the time played together of two lists of af_pattern_visits(): a visit starting at most
// 10 minutes after the latest end of the other account's earlier visits, or overlapping it by less than 2 minutes, is
// a switch; every pair of visits overlapping by 2 minutes or more is time played together.
function af_pair_times(array $va, array $vb): array
{
    $handovers = 0;
    foreach ([[$va, $vb], [$vb, $va]] as [$mine, $other]) {
        $j = 0;
        $n = count($other);
        $lastEnd = null;
        foreach ($mine as [$s, $e]) {
            while ($j < $n && $other[$j][0] <= $s) {
                $lastEnd = $lastEnd === null ? $other[$j][1] : max($lastEnd, $other[$j][1]);
                $j++;
            }
            if ($lastEnd === null || $lastEnd - $s >= AF_PATTERN_TOLERANCE) continue;
            if ($s - $lastEnd <= AF_PATTERN_GAP) $handovers++;
        }
    }
    $overlaps = 0;
    $longest = 0;
    foreach ($vb as [$s, $e]) $longest = max($longest, $e - $s);
    $lo = 0;
    $n = count($vb);
    foreach ($va as [$s, $e]) {
        while ($lo < $n && $vb[$lo][0] < $s - $longest) $lo++;
        for ($k = $lo; $k < $n && $vb[$k][0] < $e; $k++) {
            if (min($e, $vb[$k][1]) - max($s, $vb[$k][0]) >= AF_PATTERN_TOLERANCE) $overlaps++;
        }
    }
    return ['handovers' => min(65535, $handovers), 'overlaps' => min(65535, $overlaps)];
}

// The days of a pair in the window [$from, $to] (days as 'Y-m-d' => true, af_pattern_visits()): days both played,
// days only one did, how often the account changes in the order of the days only one of them played, and the days
// skipped because there was nothing but play shorter than a minute.
function af_pair_days(array $daysA, array $daysB, array $shortA, array $shortB, string $from, string $to): array
{
    $out = ['days_both' => 0, 'days_a' => 0, 'days_b' => 0, 'day_turns' => 0, 'days_skipped' => 0, 'days_from' => $from];
    $all = array_keys($daysA + $daysB + $shortA + $shortB);
    sort($all, SORT_STRING);
    $last = '';
    foreach ($all as $d) {
        $d = (string) $d;
        if ($d < $from || $d > $to) continue;
        $a = isset($daysA[$d]);
        $b = isset($daysB[$d]);
        if ($a && $b) {
            $out['days_both']++;
        } elseif ($a || $b) {
            $who = $a ? 'a' : 'b';
            $out[$who === 'a' ? 'days_a' : 'days_b']++;
            if ($last !== '' && $last !== $who) $out['day_turns']++;
            $last = $who;
        } else {
            $out['days_skipped']++;
        }
    }
    foreach (['days_both', 'days_a', 'days_b', 'day_turns', 'days_skipped'] as $k) $out[$k] = min(65535, $out[$k]);
    return $out;
}

// The labels of the days of a pair: [] below 14 days of window; 'never' (no shared day, each account 3 days or more)
// with 'after' (one stopped, the other began: one change) or 'turns' (two changes or more)
function af_days_labels(int $both, int $a, int $b, int $turns, int $windowDays): array
{
    if ($windowDays < AF_PATTERN_LABEL_DAYS || $both > 0 || $a < AF_PATTERN_LABEL_EACH || $b < AF_PATTERN_LABEL_EACH) return [];
    return $turns >= 2 ? ['never', 'turns'] : ($turns === 1 ? ['never', 'after'] : ['never']);
}

// the first day of the window of a pair: a year back from today, not before the data of either account begins
function af_pattern_from(string $today, string ...$starts): string
{
    $from = gmdate('Y-m-d', (int) af_unix($today . ' 00:00:00') - (AF_PATTERN_DAYS - 1) * 86400);
    foreach ($starts as $s) {
        if ($s !== '' && $s > $from) $from = $s;
    }
    return $from;
}

// The patterns of one pair from two accounts' af_pattern_visits() and the days their data begins ('' = whole):
// the columns of afx_links (handovers ... days_skipped, days_from)
function af_pair_patterns(array $pa, array $pb, string $today, string $startA = '', string $startB = ''): array
{
    $from = af_pattern_from($today, $startA, $startB);
    $edge = (int) af_unix($from . ' 00:00:00');
    $cut = static fn(array $v): array => array_values(array_filter($v, static fn(array $x): bool => $x[0] >= $edge));
    return af_pair_times($cut($pa['visits']), $cut($pb['visits'])) + af_pair_days($pa['days'], $pb['days'], $pa['short'], $pb['short'], $from, $today);
}

// ---------------- the periods of the days (afa_totals: 1 a day, 2 a week from Monday, 3 a month) ----------------

// the first day of the period of $kind that holds $day
function af_period_first(int $kind, string $day): string
{
    $t = (int) af_unix($day . ' 00:00:00');
    if ($kind === 2) return gmdate('Y-m-d', $t - ((int) gmdate('N', $t) - 1) * 86400);
    if ($kind === 3) return gmdate('Y-m-01', $t);
    return $day;
}

// the last day of the period that starts on $first: a week its Sunday, a month its last day, a day itself
function af_period_last(int $kind, string $first): string
{
    $t = (int) af_unix($first . ' 00:00:00');
    if ($kind === 2) return gmdate('Y-m-d', $t + 6 * 86400);
    if ($kind === 3) return gmdate('Y-m-t', $t);
    return $first;
}
