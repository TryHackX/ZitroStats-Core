<?php
declare(strict_types=1);
require __DIR__.'/../../website/lib/replay_frames.php';

function fixture(int $version, bool $compressed): string
{
    $raw = '';
    foreach ([0, 8, 24, 24, 40, 40, 64, 800, 816, 824, 840] as $i => $x) {
        $raw .= $i === 0 || $i === 7
            ? pack('CVVV', 0, $i + 10, $x, -24)
            : pack('Cvv', 1, $x - $previous, 0);
        $previous = $x;
        $raw .= pack('vvvC', 9, -17, 15, $i === 3 ? ZREP_SPAWN : 0);
        if ($version === 2) $raw .= pack('vv', -16, 23);
    }
    $body = $compressed ? gzcompress($raw) : $raw;
    return pack('a4vvVVCVV', 'ZREP', $version, (int)$compressed, 42, 1, 0, 10, 10)
        . str_repeat(chr(0), 8) . pack('vvV', 0, 0, 11) . chr(3).'map'.chr(4).'name'
        . pack('VV', strlen($raw), strlen($body)) . $body;
}

foreach ([1, 2] as $version) {
    foreach ([false, true] as $compressed) {
        $data = fixture($version, $compressed);
        $decoded = zrep_read_frames($data);
        if ($decoded === null || $decoded['count'] !== 11) throw new RuntimeException('count');
        $frames = iterator_to_array($decoded['frames']);
        $smooth = iterator_to_array(zrep_smoothed_frames(zrep_read_frames($data)['frames'], 11));
        if ($frames[0] !== [10,0,-3,9,-17,15,0] || $frames[10][0] !== 20 ||
            $smooth[3] !== $frames[3] || $smooth[7] !== $frames[7] ||
            $smooth[1][1] !== 1.25 || $smooth[5][1] !== 5.75 ||
            zrep_read_frames(substr($data,0,-1)) !== null) throw new RuntimeException('frame regression');
    }
}
echo "Replay stream v1/v2, raw/deflated and segment boundaries OK.\n";
