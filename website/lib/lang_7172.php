<?php
declare(strict_types=1);

// 7.17.2: the column of the last finish of the Climb maps, maps of a package installed with missing files after a look,
// the map viewer of a submitted map
function lang_words_7172(): array
{
    $en = [
        'maps_last_finish' => 'Last finish',
        'maps_last_finish_tip' => 'When anyone last finished the map: every run of a logged-in player except rejected ones (PURE, SAVE and coop)',
    ];
    $pl = [
        'maps_last_finish' => 'Ostatnie ukończenie',
        'maps_last_finish_tip' => 'Kiedy ktoś ostatnio ukończył mapę: każdy run zalogowanego gracza oprócz odrzuconych (PURE, SAVE i coop)',
    ];
    return ['en' => $en, 'pl' => $pl];
}
