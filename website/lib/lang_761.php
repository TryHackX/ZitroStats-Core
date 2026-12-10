<?php
declare(strict_types=1);

// 7.6.1: the menu of the moderation in groups, the library of the sounds as tiles with its limits and the drop field of
// an upload, the wake-up before a sound only as silence, and the figures that a reset of the server's statistics clears.
function lang_words_761(): array
{
    $en = [
        // the moderation's menu (pages/moderate.php moderate_menu)
        'mod_group_ratings' => 'Ratings', 'mod_group_decide' => 'To decide', 'mod_group_content' => 'Content', 'mod_group_accounts' => 'Accounts and log',
        // Admin -> Sounds: the upload
        'snd_drop' => 'Drop a sound here or click to choose one', 'snd_drop_types' => 'MP3, Ogg or WAV', 'snd_name_hint' => 'Empty: the name of the file',
        'snd_rules' => 'At most %s and %s s a file; %d sounds of your own (now %d), %s in all (now %s); every name is different.',
        'snd_php_cap' => 'PHP on this server takes at most %s at once (upload_max_filesize, post_max_size), so a larger file cannot be uploaded.',
        'snd_js_big' => 'Too big: at most %s.', 'snd_js_long' => 'Too long: at most %s s.',
        // Admin -> Sounds: the limits
        'snd_limits_title' => 'Limits', 'snd_lim_max_kb' => 'Largest file (KB)', 'snd_lim_max_s' => 'Longest sound (s)', 'snd_lim_max_count' => 'Sounds of your own',
        'snd_lim_total_mb' => 'All of them together (MB)', 'snd_limits_help' => 'For new uploads; the sounds in the library stay as they are.',
        'snd_limits_save' => 'Save the limits', 'snd_limits_saved' => 'The limits are saved.',
        'snd_limits_invalid' => 'Check the limits: each within its range, and all together at least the largest file.',
        'snd_total_full' => 'The sounds of your own would take more than %s together: delete one or raise the limit.',
        // Admin -> Sounds: the library
        'snd_play' => 'Play', 'snd_stop' => 'Stop', 'snd_edit' => 'Edit', 'snd_custom' => 'uploaded',
        // Account -> Sounds: the wake-up is silence only
        'snd_pre_help' => 'Some speakers and amplifiers (often over HDMI) wake up only when a sound starts and swallow its beginning. Then choose a wake-up of a second or two: silence you cannot hear plays first, and the device is awake when the sound comes.',
        // Admin -> Server data -> Resets: the figures a reset of every player or of the server's statistics clears
        'rs_srv_days' => 'Days of activity', 'rs_srv_since' => 'since %s',
        // the lists of favourites and ratings sorted by their heads (lib/community.php community_sort_th)
        'sort_avg_best' => 'Highest average', 'sort_avg_worst' => 'Lowest average', 'sort_toggle_help' => 'Click to sort by this column, again to reverse.',
    ];
    $pl = [
        'mod_group_ratings' => 'Oceny', 'mod_group_decide' => 'Do decyzji', 'mod_group_content' => 'Treści', 'mod_group_accounts' => 'Konta i dziennik',
        'snd_drop' => 'Upuść tu dźwięk albo kliknij, aby go wybrać', 'snd_drop_types' => 'MP3, Ogg lub WAV', 'snd_name_hint' => 'Puste: nazwa pliku',
        'snd_rules' => 'Najwyżej %s i %s s na plik; %d własnych dźwięków (teraz %d), razem %s (teraz %s); każda nazwa jest inna.',
        'snd_php_cap' => 'PHP na tym serwerze przyjmuje najwyżej %s naraz (upload_max_filesize, post_max_size), więc większego pliku nie da się wgrać.',
        'snd_js_big' => 'Za duży: najwyżej %s.', 'snd_js_long' => 'Za długi: najwyżej %s s.',
        'snd_limits_title' => 'Limity', 'snd_lim_max_kb' => 'Największy plik (KB)', 'snd_lim_max_s' => 'Najdłuższy dźwięk (s)', 'snd_lim_max_count' => 'Liczba własnych dźwięków',
        'snd_lim_total_mb' => 'Wszystkie razem (MB)', 'snd_limits_help' => 'Dotyczą nowych plików; dźwięki z biblioteki zostają, jakie są.',
        'snd_limits_save' => 'Zapisz limity', 'snd_limits_saved' => 'Zapisano limity.',
        'snd_limits_invalid' => 'Sprawdź limity: każdy w swoim zakresie, a wszystkie razem co najmniej tyle, ile największy plik.',
        'snd_total_full' => 'Własne dźwięki zajęłyby razem więcej niż %s: usuń któryś albo podnieś limit.',
        'snd_play' => 'Odtwórz', 'snd_stop' => 'Zatrzymaj', 'snd_edit' => 'Edytuj', 'snd_custom' => 'wgrany',
        'snd_pre_help' => 'Niektóre głośniki i wzmacniacze (często przez HDMI) budzą się dopiero, gdy zaczyna się dźwięk, i połykają jego początek. Wtedy wybierz rozbudzenie na sekundę lub dwie: najpierw leci niesłyszalna cisza, więc gdy przychodzi dźwięk, urządzenie już gra.',
        'rs_srv_days' => 'Dni aktywności', 'rs_srv_since' => 'od %s',
        'sort_avg_best' => 'Najwyższa średnia', 'sort_avg_worst' => 'Najniższa średnia', 'sort_toggle_help' => 'Kliknij, aby sortować według tej kolumny; ponownie, aby odwrócić.',
    ];
    return ['en' => $en, 'pl' => $pl];
}
