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

const ZREP_SPAWN = 32;

// Validate the record boundaries before HTTP starts sending frames.
function zrep_read_frames(string $data): ?array
{
    $length = strlen($data);
    if ($length < 51 || substr($data, 0, 4) !== 'ZREP') return null;
    $version = unpack('vversion/vflags', $data, 4);
    if (!in_array($version['version'], [1, 2], true)) return null;
    $tail = $version['version'] === 2 ? 11 : 7;
    $count = unpack('Vcount', $data, 37)['count'];
    $pos = 41;
    // Both names are prefixed with a one-byte length.
    for ($i = 0; $i < 2; ++$i) {
        if ($pos >= $length) return null;
        $pos += 1 + ord($data[$pos]);
    }
    if ($pos + 8 > $length) return null;
    $sizes = unpack('Vraw/Vpacked', $data, $pos);
    $pos += 8;
    if ($count < 2 || $count > 180 * 60 * 60 + 1 || $sizes['packed'] > $length - $pos ||
        $sizes['raw'] < $count * (5 + $tail) || $sizes['raw'] > $count * (13 + $tail)) return null;
    $body = substr($data, $pos, $sizes['packed']);
    if ($version['flags'] & 1) $body = @gzuncompress($body, $sizes['raw']);
    if ($body === false || strlen($body) !== $sizes['raw']) return null;
    $offset = 0;
    for ($i = 0; $i < $count; ++$i) {
        if ($offset >= $sizes['raw']) return null;
        $offset += ($body[$offset] === "\0" ? 13 : 5) + $tail;
    }
    if ($offset !== $sizes['raw']) return null;
    return ['count'=>$count, 'frames'=>zrep_frames($body, $tail, $count)];
}

function zrep_frames(string $raw, int $tail, int $count): Generator
{
    $q = $t = $x = $y = 0;
    for ($k = 0; $k < $count; ++$k) {
        $dt = ord($raw[$q]);
        $q++;
        if ($dt === 0) {
            $f = unpack('Vt/Vx/Vy', $raw, $q);
            $t = $f['t'] >= 0x80000000 ? $f['t'] - 0x100000000 : $f['t'];
            $x = $f['x'] >= 0x80000000 ? $f['x'] - 0x100000000 : $f['x'];
            $y = $f['y'] >= 0x80000000 ? $f['y'] - 0x100000000 : $f['y'];
            $q += 12;
        } else {
            $f = unpack('vdx/vdy', $raw, $q);
            $t += $dt;
            $x += $f['dx'] >= 0x8000 ? $f['dx'] - 0x10000 : $f['dx'];
            $y += $f['dy'] >= 0x8000 ? $f['dy'] - 0x10000 : $f['dy'];
            $q += 4;
        }
        $f = unpack('vkeys/vax/vay/Cst', $raw, $q);
        $q += $tail;
        yield [$t, $x / 8, $y / 8, $f['keys'], $f['ax'] >= 0x8000 ? $f['ax'] - 0x10000 : $f['ax'],
            $f['ay'] >= 0x8000 ? $f['ay'] - 0x10000 : $f['ay'], $f['st']];
    }
}

// A seven-frame triangular filter, truncated symmetrically at a gap, respawn or jump.
function zrep_smoothed_frames(Generator $frames, int $count): Generator
{
    $window = $cut = [];
    for ($i = 0; $i < $count; ++$i) {
        unset($window[$i-4], $cut[$i-4]);
        while ($frames->valid() && $frames->key() <= $i + 3) {
            $k = $frames->key();
            $frame = $frames->current();
            $last = $window[$k-1] ?? null;
            $cut[$k] = !$last || $frame[0]-$last[0] !== 1 || ($frame[6] & ZREP_SPAWN) ||
                abs($frame[1]-$last[1]) > 40 || abs($frame[2]-$last[2]) > 40;
            $window[$k] = $frame;
            $frames->next();
        }
        $center = $window[$i];
        $h = 0;
        while ($h < 3 && $i-$h > 0 && $i+$h+1 < $count && !$cut[$i-$h] && !$cut[$i+$h+1]) ++$h;
        if ($h) {
            $sx = $sy = 0.0;
            for ($j = -$h; $j <= $h; ++$j) {
                $weight = $h + 1 - abs($j);
                $sx += $weight * $window[$i+$j][1];
                $sy += $weight * $window[$i+$j][2];
            }
            $center[1] = $sx / (($h+1) ** 2);
            $center[2] = $sy / (($h+1) ** 2);
        }
        yield $center;
    }
}
