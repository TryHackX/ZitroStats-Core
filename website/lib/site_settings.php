<?php
declare(strict_types=1);

function site_state_path(string $file): string
{
    return rtrim(cfg('data_dir') ?: ZS_ROOT.'/data', '/\\').DIRECTORY_SEPARATOR.$file;
}

// Write beside the destination so readers see either complete version.
function write_site_file(string $name, string $data): void
{
    $dest = site_state_path($name);
    $dir = dirname($dest);
    if (!is_dir($dir) || !is_writable($dir)) throw new RuntimeException('Website data directory is not writable');
    $tmp = tempnam($dir, 'zs-');
    if ($tmp === false) throw new RuntimeException('Cannot create temporary settings file');
    try {
        if (file_put_contents($tmp,$data) !== strlen($data) || !rename($tmp,$dest)) throw new RuntimeException('Cannot save website settings');
    } finally {
        if (is_file($tmp)) unlink($tmp);
    }
}

const SITE_THEMES = ['orange','blue','teal','violet'];

function site_theme(): string
{
    $file=site_state_path('theme.txt');
    $theme=is_file($file) ? trim((string)file_get_contents($file)) : 'orange';
    return in_array($theme,SITE_THEMES,true) ? $theme : 'orange';
}

function login_policy(): array
{
    $defaults = ['tries'=>LOGIN_TRIES,'window'=>LOGIN_WINDOW,'penalties'=>LOGIN_PENALTIES];
    return read_json_file(site_state_path('login-policy.json'), $defaults, 16) + $defaults;
}

function parse_login_policy(array $values): array
{
    $tries = filter_var($values['tries'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100]]);
    $window = filter_var($values['window'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1440]]);
    $text = $values['penalties'] ?? '';
    if (!$tries || !$window || !is_string($text) || strlen($text)>150) throw new InvalidArgumentException(t('policy_invalid'));
    $steps = [];
    $units = ['m'=>60,'h'=>3600,'d'=>86400];
    foreach (explode(',',strtolower($text)) as $step) {
        if (!preg_match('/^([1-9][0-9]{0,5})\s*([mhd])$/D',trim($step),$m)) throw new InvalidArgumentException(t('policy_invalid'));
        $seconds = (int)$m[1]*$units[$m[2]];
        if ($seconds <= (end($steps) ?: 0) || $seconds>365*86400 || count($steps)>=12) throw new InvalidArgumentException(t('policy_invalid'));
        $steps[] = $seconds;
    }
    return ['tries'=>$tries,'window'=>$window*60,'penalties'=>$steps];
}

function format_penalties(array $seconds): string
{
    return implode(', ',array_map(static function(int $s): string {
        if ($s%86400===0) return intdiv($s,86400).'d';
        if ($s%3600===0) return intdiv($s,3600).'h';
        return intdiv($s,60).'m';
    },$seconds));
}

function active_icons(): ?array
{
    $path = site_state_path('icon-pack.json');
    if (!is_file($path)) return null;
    $pack = json_decode((string)file_get_contents($path), true);
    return is_string($pack['hash'] ?? null) && preg_match('/^[a-f0-9]{64}$/D',$pack['hash']) && is_string($pack['label'] ?? null) ? $pack : null;
}

function change_icon_pack(?string $font, string $label = ''): void
{
    if ($font !== null) {
        $len = strlen($font);
        if ($len < 48 || $len > 1048576 || substr($font,0,4)!=='wOF2' ||
            !in_array(substr($font,4,4),["\x00\x01\x00\x00",'OTTO'],true)) throw new InvalidArgumentException(t('icons_invalid'));
        $meta = unpack('Nsize/ntables/nreserved/Nexpanded/Ncompressed',substr($font,8,16));
        if ($meta['size']!==$len || !$meta['tables'] || $meta['tables']>256 || $meta['reserved']!==0 ||
            $meta['expanded']<12+16*$meta['tables'] || $meta['expanded']>16777216 || !$meta['compressed'] || $meta['compressed']>$len-48) {
            throw new InvalidArgumentException(t('icons_invalid'));
        }
        $hash = hash('sha256',$font);
        $label = preg_match('/^(Free|Pro) [0-9]+\.[0-9]+\.[0-9]+$/D',$label) ? 'Font Awesome '.$label : 'Font Awesome';
    }
    $lock = fopen(site_state_path('icon-pack.lock'),'c');
    if (!$lock) throw new RuntimeException('Cannot open icon settings');
    try {
        if (!flock($lock,LOCK_EX)) throw new RuntimeException('Cannot lock icon settings');
        $old = active_icons();
        if ($font !== null) {
            write_site_file('icon-'.$hash.'.woff2',$font);
            write_site_file('icon-pack.json',json_encode(['hash'=>$hash,'label'=>$label],JSON_THROW_ON_ERROR));
        } elseif (is_file(site_state_path('icon-pack.json')) && !unlink(site_state_path('icon-pack.json'))) {
            throw new RuntimeException('Cannot reset icon pack');
        }
        if ($old && $old['hash'] !== ($hash ?? '') && is_file(site_state_path('icon-'.$old['hash'].'.woff2'))) unlink(site_state_path('icon-'.$old['hash'].'.woff2'));
    } finally { fclose($lock); }
}

function serve_icon_font(): void
{
    $pack = active_icons();
    if (!$pack || ($_GET['v'] ?? '') !== $pack['hash'] || !is_file($font = site_state_path('icon-'.$pack['hash'].'.woff2'))) {
        header('Cache-Control: no-store');
        http_response_code(404);
        return;
    }
    header('Cache-Control: public, max-age=31536000, immutable');
    if (isset($_GET['css'])) {
        header('Content-Type: text/css; charset=utf-8');
        echo '@font-face{font-family:"Font Awesome Site Solid";src:url("index.php?p=iconfont&v='.$pack['hash'].'") format("woff2");font-weight:900;font-display:block}'
            .'.fa-solid{--fa-family:"Font Awesome Site Solid","Font Awesome 7 Free"}';
        return;
    }
    header('Content-Type: font/woff2');
    readfile($font);
}

// 7.9.0: the seconds of a time in a tooltip (assets/app.js, data-sec-tip on the body): on unless an admin switched it
// off in Admin -> Settings -> Times
function sec_tips_on(): bool
{
    return (read_json_file(site_state_path('times.json'), [], 4)['seconds_tip'] ?? true) !== false;
}

function sec_tips_save(bool $on): void
{
    write_site_file('times.json', json_encode(['seconds_tip' => $on], JSON_THROW_ON_ERROR));
}
