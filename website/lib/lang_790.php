<?php
declare(strict_types=1);

// 7.9.0: the seconds of a time in a tooltip (Admin -> Settings -> Times, assets/app.js) and the page of every name
// of a player (pages/player.php player_names_page)
function lang_words_790(): array
{
    $en = [
        'times_title' => 'Times',
        'times_help' => 'How the website shows the times of runs and records. The tooltip comes when the mouse rests on a time for a moment; touch screens have none.',
        'times_sec_tip' => 'Show a time in seconds in a tooltip (5:00.322 is 300.322 s)',
        'times_saved' => 'The settings of times are saved.',
        'names_all' => 'Every name (%s)',
        'names_most' => 'The %s names used longest',
        'names_none' => 'No name of this player is saved.',
    ];
    $pl = [
        'times_title' => 'Czasy',
        'times_help' => 'Jak strona pokazuje czasy przejść i rekordów. Podpowiedź pojawia się, gdy mysz chwilę spocznie na czasie; ekrany dotykowe jej nie mają.',
        'times_sec_tip' => 'Pokazuj czas w sekundach w podpowiedzi (5:00.322 to 300.322 s)',
        'times_saved' => 'Zapisano ustawienia czasów.',
        'names_all' => 'Wszystkie nicki (%s)',
        'names_most' => '%s najdłużej używanych nicków',
        'names_none' => 'Nie zapisano żadnego nicku tego gracza.',
    ];
    return ['en' => $en, 'pl' => $pl];
}
