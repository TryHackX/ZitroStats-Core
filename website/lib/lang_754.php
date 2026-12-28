<?php
// 7.5.4: the shared map files (the server with the lowest ID keeps every file of the shared servers, and the linking
// runs by itself: tools/map_share.py) and the record mark of a run (the record of now, or a former record).
declare(strict_types=1);

function lang_words_754(): array
{
    $en = [
        'mf_n_files_lead' => 'files of the other servers: %s',
        'mf_n_adopted' => 'taken in now: %s',
        'mf_n_missing' => 'missing here, to take in: %s',
        'mf_n_case' => 'here under a name in other letters (left out): %s',
        'mf_n_fresh' => 'too new, taken in at the next run: %s',
        'mf_auto_run' => 'automatically',
        'mf_auto_paused' => 'automatic linking paused with Stop: "Link the files" resumes it',
        // the record mark of a run: the record of now, or a record beaten since
        'record_former' => 'Former record',
        'record_former_hint' => 'This run set the record of the map when it was saved; a faster run beat it since.',
        'record_now_hint' => 'The record of the map in this mode now.',
    ];
    $pl = [
        'mf_n_files_lead' => 'plików pozostałych serwerów: %s',
        'mf_n_adopted' => 'przejęto teraz: %s',
        'mf_n_missing' => 'brakuje tutaj, do przejęcia: %s',
        'mf_n_case' => 'jest tu pod nazwą innymi literami (pominięte): %s',
        'mf_n_fresh' => 'za świeże, przejdą przy następnym przebiegu: %s',
        'mf_auto_run' => 'automatycznie',
        'mf_auto_paused' => 'automatyczne łączenie wstrzymane przyciskiem Zatrzymaj: „Połącz pliki” je wznowi',
        'record_former' => 'Dawny rekord',
        'record_former_hint' => 'Ten run ustanowił rekord mapy, gdy go zapisano; później pobił go szybszy run.',
        'record_now_hint' => 'Obecny rekord mapy w tym trybie.',
    ];
    return ['en' => $en, 'pl' => $pl];
}
