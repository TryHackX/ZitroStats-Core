<?php
declare(strict_types=1);

// 7.8.1: the note on the review of a waiting run whose replay cannot show grenades, kits, grenade boxes and flags yet
// (lib/run_review.php run_demo_note)
function lang_words_781(): array
{
    $en = [
        'demo_wait_title' => 'The server demo has not reached the website yet',
        'demo_wait_text' => 'Until it does, the replay shows no grenades, kits, grenade boxes or flag movement. The server cuts the demo out once the map changes and sends it a few seconds later; the player loads it by itself and this note goes away.',
        'demo_wait_refresh' => 'Refresh',
        'demo_none_title' => 'This run has no server demo',
        'demo_none_text' => 'The server was not recording during the run: the replay will not show grenades, kits, grenade boxes or flag movement.',
    ];
    $pl = [
        'demo_wait_title' => 'Demo serwera jeszcze nie dotarło na stronę',
        'demo_wait_text' => 'Do tego czasu replay nie pokazuje granatów, apteczek, skrzynek z granatami ani ruchu flag. Serwer wycina demo po zmianie mapy i wysyła je kilkanaście sekund później; odtwarzacz wczyta je sam, a ta uwaga zniknie.',
        'demo_wait_refresh' => 'Odśwież',
        'demo_none_title' => 'Ten run nie ma demka serwera',
        'demo_none_text' => 'Serwer nie nagrywał podczas tego runu: replay nie pokaże granatów, apteczek, skrzynek z granatami ani ruchu flag.',
    ];
    return ['en' => $en, 'pl' => $pl];
}
