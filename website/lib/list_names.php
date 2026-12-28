<?php
// The names of maps a member pastes or sends as a text file for a list (lib/lists.php): a mapslist.txt, a CSV, JSON, links to
// the pages of maps, a message of a forum - read as they come.
declare(strict_types=1);

// the bytes of one paste (or file)
const LIST_NAMES_MAX = 262144;
// the names no map has that a message tells, and those the closest map is looked for
const LIST_NAMES_TOLD = 30;
const LIST_NAMES_NEAR = 20;

// The text of a paste or a file in UTF-8: by its byte order mark (Notepad's UTF-16 too), as UTF-8 when it is, else in the code
// page the game writes in ([General] SourceCodepage of the library, 1250 by default)
function list_names_text(string $bytes): string
{
    foreach (["\xFF\xFE" => 'UTF-16LE', "\xFE\xFF" => 'UTF-16BE', "\xEF\xBB\xBF" => 'UTF-8'] as $mark => $encoding) {
        if (str_starts_with($bytes, $mark)) return mb_convert_encoding(substr($bytes, strlen($mark)), 'UTF-8', $encoding);
    }
    if (mb_check_encoding($bytes, 'UTF-8')) return $bytes;
    require_once __DIR__ . '/antifake_codec.php';
    return af_cp_text($bytes, 1250);
}

// What $s may name, step by step barer: without a number or a bullet in front, without quotes and then brackets around it, the
// map of a link to its page or the last part of a path, without its extension. Names hold spaces, commas and brackets of their
// own, so every step may be the name already; the last one is what a report tells.
function list_name_forms(string $s): array
{
    $forms = [$s = trim($s)];
    $forms[] = $s = (string) preg_replace('/^(?:#?\d{1,5}[.):]|#\d{1,5}(?=\s)|\d{1,5}\s+[-–](?=\s)|[-*•·–>+]+)\s*(?=\S)/u', '', $s);
    foreach (['"\'`„”“’‘«»', '"\'`„”“’‘«»\[\](){}<>'] as $around) {
        $forms[] = $s = (string) preg_replace('/^[\s' . $around . ']+|[\s,;|' . $around . ']+$/u', '', $s);
        if (preg_match('~^[^\s,|]+[?&;]map=([^&#\s,;|"\'\[\]()<>]+)(?:[&#"\'\[\]()<>][^\s,|]*)?$~u', $s, $m)) $s = trim(urldecode($m[1]));
        // spaces only in the folders of a whole path: "maps/a maps/b" are two names
        elseif (preg_match('~^((?:[A-Za-z]:)?[/\\\\][^,;|:\t]*[/\\\\]|[^\s,;|:]*[/\\\\])([^/\\\\]+)$~u', $s, $m) && !preg_match('/\.(?:pms|smap)\b/i', $m[1])) $s = $m[2];
        $forms[] = $s;
        $forms[] = $s = (string) preg_replace('/\.(?:pms|smap)$/iu', '', $s);
    }
    return array_values(array_unique($forms));
}

// The maps $text names, each once and in its order: ['maps' => [lower-case name => name], 'unknown' => [what is no map]].
// $known: [lower-case name => name], all the maps there are. A line that is a map as a whole is that map; only another one is
// taken apart, first at commas, semicolons, tabs and |, a part without a map at its spaces. A line without any map is told whole.
function list_names_read(string $text, array $known): array
{
    // without the letters nobody sees; the & of a link copied from the source of a page
    $text = str_replace('&amp;', '&', (string) preg_replace('/[\x{00AD}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $text));
    $map = static function (string $s) use ($known): ?string {
        foreach (list_name_forms($s) as $form) {
            $low = mb_strtolower($form, 'UTF-8');
            if (isset($known[$low])) return $low;
        }
        return null;
    };
    $lines = [];
    $json = json_decode($text, true);
    if (is_array($json)) {
        array_walk_recursive($json, static function ($v) use (&$lines): void { if (is_string($v)) $lines[] = $v; });
    } else {
        $lines = preg_split('/\r\n|\r|\n/', $text);
    }
    $maps = $unknown = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '//')) continue;
        $left = [];
        $there = array_filter([$map($line)], 'is_string');
        if (!$there) {
            preg_match_all('/"[^"]*"|[^,;|\t"]+/u', $line, $parts);
            foreach ($parts[0] as $part) {
                $words = [$part];
                $hits = [$map($part)];
                if ($hits[0] === null) {
                    $split = preg_split('/\s+/u', $part, -1, PREG_SPLIT_NO_EMPTY);
                    $found = array_map($map, $split);
                    if (array_filter($found, 'is_string')) [$words, $hits] = [$split, $found];
                }
                foreach ($hits as $i => $low) {
                    if ($low !== null) $there[] = $low;
                    else $left[] = $words[$i];
                }
            }
            if (!$there) $left = [$line];
        }
        foreach ($there as $low) $maps[$low] = $known[$low];
        foreach ($left as $name) {
            $forms = list_name_forms($name);
            $name = list_clean((string) end($forms), 60, false);
            // the numbers and the signs beside the maps of a table are no names
            if (preg_match($there ? '/\p{L}/u' : '/[\p{L}\p{N}]/u', $name)) $unknown[mb_strtolower($name, 'UTF-8')] ??= $name;
        }
    }
    return ['maps' => $maps, 'unknown' => array_values($unknown)];
}

// The map whose name differs least from $name, by a letter or two (three in a long one); null when none is that close
function list_name_near(string $name, array $known): ?string
{
    // a letter as one byte: levenshtein() counts bytes
    $bytes = static fn(string $s): string => preg_match('/[\x80-\xFF]/', $s) ? (string) preg_replace('/[^\x00-\x7F]/u', '?', $s) : $s;
    $low = $bytes(mb_strtolower($name, 'UTF-8'));
    $least = min(3, intdiv(strlen($low), 4)) + 1;
    $near = null;
    foreach ($known as $key => $map) {
        $key = $bytes((string) $key);
        if (abs(strlen($key) - strlen($low)) >= $least) continue;
        $far = levenshtein($low, $key);
        if ($far < $least) [$least, $near] = [$far, $map];
    }
    return $near;
}

// "a, b, c and 5 more"
function list_names_line(array $names): string
{
    $more = count($names) - LIST_NAMES_TOLD;
    return implode(', ', array_slice($names, 0, LIST_NAMES_TOLD)) . ($more > 0 ? ' ' . t('ml_names_more', fmt_num($more)) : '');
}

function list_names_limit(): string { return fmt_num(intdiv(LIST_NAMES_MAX, 1024)) . ' KB'; }

// the names of the form of a list: its field and its file (without JavaScript the browser sends the file itself)
function list_names_posted(): string
{
    $text = is_string($_POST['names'] ?? null) ? list_names_text($_POST['names']) : '';
    $file = $_FILES['file'] ?? null;
    if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ($file['error'] !== UPLOAD_ERR_OK || (int) $file['size'] > LIST_NAMES_MAX || !is_uploaded_file((string) $file['tmp_name'])) {
            throw new CommunityRefusal(413, t('ml_names_big', list_names_limit()));
        }
        $text .= "\n" . list_names_text((string) file_get_contents((string) $file['tmp_name']));
    }
    if (strlen($text) > LIST_NAMES_MAX) throw new CommunityRefusal(413, t('ml_names_big', list_names_limit()));
    if (str_contains($text, "\0")) throw new CommunityRefusal(422, t('ml_names_no_text'));
    return $text;
}

// The maps named in $text into the member's list $id, or into a new one ($id 0, $title). What the server does not have is named
// in the message, and the page of the list offers the closest maps for a while (list_names_offers).
function list_add_names(array $viewer, int $id, string $text, string $title = '', bool $public = false): array
{
    lists_need_on();
    if (trim($text) === '') {
        if ($id !== 0) throw new CommunityRefusal(422, t('ml_names_empty'));
        $new = list_create($viewer, $title, $public);
        return ['id' => $new['id'], 'url' => list_url(['server_id' => server_id(), 'id' => $new['id']]), 'message' => $new['message']];
    }
    $known = lists_known_maps(server_id());
    $read = list_names_read($text, $known);
    if (!$read['maps']) throw new CommunityRefusal(422, t('ml_names_none', list_names_line($read['unknown'])));
    $out = list_add_many($viewer, $id, array_values($read['maps']), $title, $public, $read['unknown']);
    $near = [];
    foreach (array_slice($read['unknown'], 0, LIST_NAMES_NEAR) as $name) {
        if (($map = list_name_near($name, $known)) !== null) $near[] = [$name, $map];
    }
    $_SESSION['list_near'] = $near ? ['list' => $out['id'], 'at' => time(), 'names' => $near] : null;
    return $out;
}

// What a paste would add, before anything is saved: the answer to the field (assets/app.js), a name that is close corrected with
// its button
function list_names_check(int $sid, string $text): string
{
    $known = lists_known_maps($sid);
    ['maps' => $maps, 'unknown' => $unknown] = list_names_read($text, $known);
    $html = '<p class="' . ($maps ? 'ok' : 'bad') . '">' . site_icon($maps ? 'check' : 'warning') . ' ' . h(t('ml_names_found', fmt_num(count($maps)))) . '</p>';
    if (!$unknown) return $html;
    $html .= '<p class="dim small">' . h(t('ml_names_missing', fmt_num(count($unknown)))) . '</p><ul>';
    foreach (array_slice($unknown, 0, LIST_NAMES_TOLD) as $i => $name) {
        $near = $i < LIST_NAMES_NEAR ? list_name_near($name, $known) : null;
        $html .= '<li><span>' . h($name) . '</span>' . ($near === null ? '' : ' <button type="button" class="btn small" data-ml-fix="' . h($name) . '" data-ml-with="' . h($near) . '" title="'
            . h(t('ml_names_fix', $near)) . '">' . h(t('ml_names_meant', $near)) . '</button>') . '</li>';
    }
    if (count($unknown) > LIST_NAMES_TOLD) $html .= '<li class="dim">' . h(t('ml_names_more', fmt_num(count($unknown) - LIST_NAMES_TOLD))) . '</li>';
    return $html . '</ul>';
}

// The names of the last paste into the member's list $l that are close to a map: a button adds it. $items: the maps on it
function list_names_offers(array $l, array $items): string
{
    $last = $_SESSION['list_near'] ?? null;
    if (!is_array($last) || $last['list'] !== (int) $l['id'] || $last['at'] < time() - 900) return '';
    $has = array_flip(array_column($items, 'target'));
    $html = '';
    foreach ($last['names'] as [$name, $map]) {
        if (isset($has[mb_strtolower($map, 'UTF-8')])) continue;
        $html .= '<li><span>' . h($name) . '</span> <form method="post" action="' . h(url(['s' => (int) $l['server_id'], 'p' => 'community'])) . '">' . csrf_field()
            . '<input type="hidden" name="op" value="listadd"><input type="hidden" name="list" value="' . (int) $l['id'] . '"><input type="hidden" name="map" value="' . h($map) . '">'
            . '<input type="hidden" name="back" value="' . h(community_here()) . '"><button type="submit" class="btn small">' . site_icon('plus') . h($map) . '</button></form></li>';
    }
    return $html === '' ? '' : '<section class="note info ml-names-told"><p>' . h(t('ml_names_offer')) . '</p><ul>' . $html . '</ul></section>';
}

// The field of the names with its file, in the form of a new list and of an own one (form[data-ml-names])
function list_names_field(): string
{
    return '<label><span>' . h(t('ml_names')) . '</span><textarea name="names" rows="7" spellcheck="false" autocapitalize="off" autocomplete="off" placeholder="ctf_Ash&#10;ctf_Kampf&#10;ctf_Laos"></textarea></label>'
        . '<div class="ml-names-told" data-ml-told aria-live="polite"></div><p class="dim small">' . h(t('ml_names_help')) . '</p>'
        . '<label class="dropzone low" data-dropzone="form">' . site_icon('upload') . '<span class="dropzone-text"><strong>' . h(t('ml_names_file')) . '</strong><small data-file-name>'
        . h(t('ml_names_file_note', list_names_limit())) . '</small></span><input type="file" name="file" accept=".txt,text/plain"></label>';
}

// the attributes of a form with that field: what assets/app.js says by itself
function list_names_attributes(): string
{
    return ' enctype="multipart/form-data" data-ml-names="' . LIST_NAMES_MAX . '" data-big="' . h(t('ml_names_big', list_names_limit())) . '" data-error="' . h(t('failed')) . '"';
}
