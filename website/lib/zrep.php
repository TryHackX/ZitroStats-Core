<?php
// The replay of a climb run (.zrep, written by the library: zs_climb_replay.pas).
//   'ZREP', version u16 (2; 1 without the speeds), flags u16 (1 = the frames are deflated)
//   run u32, account u32, mode u8, ticks u32, first tick u32, date f64 (days since 1899-12-30),
//   loads u16, saves u16, frames u32, map name and player name (u8 length + bytes),
//   the length of the frames before and after deflate (u32 each), the frames
// A frame: the ticks since the last one (u8; 0 = a full frame: tick u32, x i32, y i32, else dx i16,
// dy i16), x and y in 1/8 pixel; keys u16, aim x i16, aim y i16, state u8; from version 2 the speed
// vx i16, vy i16 in 1/256 pixel a tick.
declare(strict_types=1);

const TF_GROUND = 1;
const TF_CROUCH = 2;
const TF_PRONE = 4;
const TF_RIGHT = 8;
const TF_FLAG = 16;
const TF_SPAWN = 32;

// ['run', 'account', 'mode', 'ticks', 'start', 'loads', 'saves', 'map', 'player', 'frames' => [[tick, x, y, keys, ax, ay, state]]]
function zrep_decode(string $data): ?array
{
    $n = strlen($data);
    if ($n < 49 || substr($data, 0, 4) !== 'ZREP') {
        return null;
    }
    $h = unpack('vver/vflags/Vrun/Vaccount/Cmode/Vticks/Vstart', $data, 4);
    if ($h['ver'] < 1 || $h['ver'] > 2) {
        return null;
    }
    $fb = $h['ver'] >= 2 ? 11 : 7;
    $p = 25 + 8;
    $c = unpack('vloads/vsaves/Vcount', $data, $p);
    $p += 8;
    $l = ord($data[$p]);
    $map = substr($data, $p + 1, $l);
    $p += 1 + $l;
    if ($p >= $n) {
        return null;
    }
    $l = ord($data[$p]);
    $player = substr($data, $p + 1, $l);
    $p += 1 + $l;
    if ($p + 8 > $n) {
        return null;
    }
    $len = unpack('Vraw/Vpacked', $data, $p);
    $p += 8;
    $count = $c['count'];
    if ($len['raw'] > 64 * 1024 * 1024 || $count * 8 > $len['raw'] + 64) {
        return null;
    }
    $body = substr($data, $p, $len['packed']);
    if ($h['flags'] & 1) {
        $body = @gzuncompress($body, $len['raw'] + 16);
        if ($body === false) {
            return null;
        }
    }
    $raw = (string) $body;
    $rn = strlen($raw);
    $q = 0;
    $t = $x = $y = 0;
    $frames = [];
    for ($k = 0; $k < $count; $k++) {
        if ($q >= $rn) {
            return null;
        }
        $dt = ord($raw[$q]);
        $q++;
        if ($dt === 0) {
            if ($q + 12 > $rn) {
                return null;
            }
            $f = unpack('Vt/Vx/Vy', $raw, $q);
            $t = $f['t'] >= 0x80000000 ? $f['t'] - 0x100000000 : $f['t'];
            $x = $f['x'] >= 0x80000000 ? $f['x'] - 0x100000000 : $f['x'];
            $y = $f['y'] >= 0x80000000 ? $f['y'] - 0x100000000 : $f['y'];
            $q += 12;
        } else {
            if ($q + 4 > $rn) {
                return null;
            }
            $f = unpack('vdx/vdy', $raw, $q);
            $t += $dt;
            $x += $f['dx'] >= 0x8000 ? $f['dx'] - 0x10000 : $f['dx'];
            $y += $f['dy'] >= 0x8000 ? $f['dy'] - 0x10000 : $f['dy'];
            $q += 4;
        }
        if ($q + $fb > $rn) {
            return null;
        }
        $f = unpack('vkeys/vax/vay/Cst', $raw, $q);
        $q += $fb;
        $frames[] = [$t, $x / 8, $y / 8, $f['keys'], $f['ax'] >= 0x8000 ? $f['ax'] - 0x10000 : $f['ax'],
            $f['ay'] >= 0x8000 ? $f['ay'] - 0x10000 : $f['ay'], $f['st']];
    }
    return ['run' => $h['run'], 'account' => $h['account'], 'mode' => $h['mode'], 'ticks' => $h['ticks'], 'start' => $h['start'],
        'loads' => $c['loads'], 'saves' => $c['saves'], 'map' => $map, 'player' => $player, 'frames' => $frames];
}

// The way without the server's corrections, as the library smooths it (TapeSmoothed): a packet of
// the player's game a tick early or late is a step of nothing or two steps in the server's memory;
// a triangle of 7 ticks takes them out. A respawn, a gap or a jump over 40 pixels is never averaged.
function zrep_smooth(array $frames): array
{
    $n = count($frames);
    if ($n < 3) {
        return $frames;
    }
    $cut = [true];
    for ($k = 1; $k < $n; $k++) {
        $a = $frames[$k - 1];
        $b = $frames[$k];
        $cut[$k] = ($b[0] - $a[0] !== 1) || ($b[6] & TF_SPAWN) || abs($b[1] - $a[1]) > 40 || abs($b[2] - $a[2]) > 40;
    }
    $out = $frames;
    for ($k = 1; $k < $n - 1; $k++) {
        $h = 0;
        while ($h < 3 && $k - $h - 1 >= 0 && $k + $h + 1 <= $n - 1 && !$cut[$k - $h] && !$cut[$k + $h + 1]) {
            $h++;
        }
        if ($h === 0) {
            continue;
        }
        $sx = $sy = 0.0;
        $sw = 0;
        for ($j = $k - $h; $j <= $k + $h; $j++) {
            $w = $h + 1 - abs($j - $k);
            $sx += $w * $frames[$j][1];
            $sy += $w * $frames[$j][2];
            $sw += $w;
        }
        $out[$k][1] = $sx / $sw;
        $out[$k][2] = $sy / $sw;
    }
    return $out;
}
