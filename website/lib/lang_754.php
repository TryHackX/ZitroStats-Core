<?php
// 7.5.4: the shared map files (the server with the lowest ID keeps every file of the shared servers, and the linking
// runs by itself: tools/map_share.py) and the record mark of a run (the record of now, or a former record).
declare(strict_types=1);

function lang_words_754(): array
{
    $en = [
        'mf_col_help' => 'Shared: the identical map files of the servers with this setting are kept on the disk once (hard links), and the lead server (the lowest ID) holds every file of them. Each server keeps working with its own folders.',
        'mf_help' => 'The servers with shared map files keep each identical file once, as hard links: a file of the same path and contents on another shared server becomes a link to the file of the lead server (the lowest ID), and the lead takes in, also as links, the files only the other servers have. So the folders of the lead hold every map file of the shared servers: a copy of its maps, textures and scenery-gfx folders is a copy of all of them. It works by itself, within a minute of a file coming to a shared server or of a server becoming shared. A file deleted on another server stays on the lead; one deleted on the lead comes back while another server still has it. A file of the same name with other contents stays on each server as it is (counted below).',
        'mf_effects' => 'After a linking that changed files, the server rebuilds once its map download and its archive of all maps (it reads its files again). Never overwrite a file in place in these folders (for example cp onto an existing file): that changes it on every server. Upload under a new name and rename it. To delete a map everywhere, delete it on the other servers first and on the lead last.',
        'mf_lead' => 'lead: holds every file of the shared servers',
        'mf_check_hint' => 'Counts the identical files, the space they would free and the files the lead lacks. Changes nothing (it reads every map file once).',
        'mf_link_hint' => 'Runs the linking now on every shared server (it also runs by itself): identical files become links to the files of the lead, and the lead takes in the files it lacks.',
        'mf_link_q' => 'Link the map files of the shared servers now? Identical files become hard links to the files of the lead server, and the lead takes in, as links, the files only the other servers have. It reads every map file once and may take a while.',
        'mf_n_files_lead' => 'files of the other servers: %s',
        'mf_n_only' => 'not on the lead yet: %s',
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
        'mf_col_help' => 'Wspólne: identyczne pliki map serwerów z tym ustawieniem są na dysku raz (hard linki), a serwer wiodący (najniższe ID) trzyma wszystkie ich pliki. Każdy serwer dalej działa na swoich folderach.',
        'mf_help' => 'Serwery ze wspólnymi plikami map trzymają każdy identyczny plik raz, jako hard linki: plik o tej samej ścieżce i treści na innym wspólnym serwerze staje się dowiązaniem do pliku serwera wiodącego (najniższe ID), a serwer wiodący przejmuje, też jako dowiązania, pliki, które mają tylko pozostałe serwery. Foldery wiodącego zawierają więc każdy plik map wspólnych serwerów: kopia jego folderów maps, textures i scenery-gfx to kopia wszystkich. Działa samo, do minuty po pojawieniu się pliku na wspólnym serwerze albo po ustawieniu serwera jako wspólnego. Plik usunięty na innym serwerze zostaje na wiodącym; usunięty na wiodącym wraca, dopóki ma go inny serwer. Plik o tej samej nazwie i innej treści zostaje na każdym serwerze bez zmian (liczony niżej).',
        'mf_effects' => 'Po połączeniu, które zmieniło pliki, serwer raz przebuduje paczkę rotacji i archiwum wszystkich map (przeczyta swoje pliki od nowa). W tych folderach nigdy nie nadpisuj pliku w miejscu (np. cp na istniejący plik): to zmienia go na wszystkich serwerach. Wgraj pod nową nazwą i zmień nazwę. Aby usunąć mapę wszędzie, usuń ją najpierw na pozostałych serwerach, a na wiodącym na końcu.',
        'mf_lead' => 'wiodący: trzyma wszystkie pliki wspólnych serwerów',
        'mf_check_hint' => 'Liczy identyczne pliki, miejsce, które by zwolniły, i pliki, których brakuje wiodącemu. Niczego nie zmienia (czyta raz każdy plik map).',
        'mf_link_hint' => 'Uruchamia łączenie teraz na każdym wspólnym serwerze (działa też samo): identyczne pliki stają się dowiązaniami do plików wiodącego, a wiodący przejmuje pliki, których mu brakuje.',
        'mf_link_q' => 'Połączyć teraz pliki map wspólnych serwerów? Identyczne pliki staną się hard linkami do plików serwera wiodącego, a wiodący przejmie, jako dowiązania, pliki, które mają tylko pozostałe serwery. To czyta raz każdy plik map i może chwilę potrwać.',
        'mf_n_files_lead' => 'plików pozostałych serwerów: %s',
        'mf_n_only' => 'jeszcze nie na wiodącym: %s',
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
