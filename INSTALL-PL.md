# ZitroStats — instalacja publicznego wydania

[English installation and upgrade guide](INSTALL.md)

## ZitroStats 7.20.0

Na Windows użyj dołączonej biblioteki `zitrostats_dll.dll`, na Linuxie i386
`zitrostats_dll.so`. Instalator kopiuje obie do katalogu skryptu.
Przy aktualizacji zatrzymaj usługę, wykonaj kopię skryptu i prywatnej konfiguracji,
wymień bibliotekę i `main.pas`, zaktualizuj kod WWW i uruchom usługę.
Zachowaj własne `settings.ini`, pliki konfiguracji WWW i katalog danych.

Zapis lokalny działa bez SQL. Instalator może utworzyć bazę MariaDB i osobne konta gry oraz strony. Potrzebujesz działającej usługi MariaDB, dostępu administratora bazy i modułu PyMySQL (`python3-pymysql` na Debianie albo `py -3 -m pip install PyMySQL` na Windows).

**Nowa instalacja.** Utwórz bazę poleceniem gry. Uruchom grę, aby biblioteka utworzyła tabele wybranego trybu, a następnie zainstaluj stronę z osobnym kontem SQL.

```sh
python3 install.py game /srv/soldat/climb --mode climb --server-id 1 --mysql-primary --live --db-setup create --database soldat_stats --user zitrostats
python3 install.py web /var/www/soldatstats --mode climb --server-id 1 --server-name Climb --data-dir /var/lib/zitrostats/web --assets /srv/soldat/climb --public-url https://stats.example.org --db-setup existing --database soldat_stats --user zitroweb
```

**Starsza instalacja.** Zrób kopię bazy i danych gry. Zatrzymaj grę i uruchom `python3 install.py upgrade-game /srv/soldat/climb` z rozpakowanej aktualizacji. Pozostaw dotychczasowe `settings.ini`, silnik zapisu i ServerID. Po starcie sprawdź liczbę profili i kilka zapisanych wyników. Aby odświeżyć uprawnienia istniejącej strony, użyj jej obecnej nazwy bazy i konta:

```sh
python3 install.py database --db-setup existing --role web --database soldat_stats --user zitroweb
```

Tryb `create` wymaga nowej nazwy. Tryb `existing` wymaga istniejącej bazy. Dla konta gry wybierz `--role game`. Przy istniejącym koncie podaj jego obecne hasło. Na Debianie możesz połączyć instalator przez `--db-socket /run/mysqld/mysqld.sock` jako użytkownik systemowy uprawniony do logowania w MariaDB. Przy połączeniu zdalnym instalator weryfikuje certyfikat serwera. Opcje połączenia instalatora są niezależne od połączenia gry. Jeśli sam zarządzasz kontami SQL, możesz nadal wygenerować uprawnienia dla strony poleceniem `install.py grants`. [Instrukcja angielska](INSTALL.md#let-the-installer-prepare-mariadb)

Do odtwarzania z grafiką gry wskaż w `--assets` katalog własnej instalacji
Soldat zawierający `gostek-gfx`, `objects`, `anims`, `weapons-gfx` i `sparks-gfx`.
Mapy i scenerie mogą pochodzić z osobnego katalogu serwera. Publiczna paczka
zawiera bezpłatny font Font Awesome, a własny pakiet Pro można wgrać w panelu.

Przy aktualizacji obsługi paczek map wymień razem `tools/map_rotation.py`,
`tools/map_assets.py` i `tools/map_share.py`, następnie uruchom ponownie proces obsługujący rotację.
Sprawdzi on również paczki, które już czekają na decyzję. Panel wymaga osobnego
potwierdzenia podmiany pliku PMS. Kopię poprzedniej wersji i sposób jej
przywrócenia opisuje [instrukcja obsługi maplisty](INSTALL.md#map-rotation-and-map-packages).

Nowe nagrania SOLO z geometrią mapy pozwalają filtrować historię po przejściu
przez ścianę i przedłużonym przekroczeniu prędkości. Są to wskazówki do
weryfikacji. W szczegółach runa administrator może zmienić oznaczenie lub
ponownie sprawdzić teleport po respawnie. Takie decyzje nie zmieniają czasu ani rankingu.
Starsze trasy bez klasyfikacji nie wchodzą do filtra sprawdzonych tras.

W panelu **Ochrona logowania** można włączyć Turnstile, hCaptcha lub reCAPTCHA v2
oddzielnie dla adminów i graczy. Zarejestruj domenę u dostawcy, podaj klucze
i sprawdź logowanie w drugiej przeglądarce. W PHP ustaw `allow_url_fopen`,
w konfiguracji strony publiczny adres HTTPS i prywatny `data_dir` poza katalogiem WWW.
Jeżeli utracisz dostęp po zmianie kluczy, administrator systemu może przenieść
`captcha.json` poza `data_dir`, aby wyłączyć test do czasu poprawienia ustawień.

Przykład instalacji Climb na Windows w PowerShell:

```powershell
py -3 install.py game "C:\SoldatServer" --server-id 1 --mode climb --mysql-primary --live
```

Paczka zawiera skrypt Soldat Script Core 3, bibliotekę dla serwerów 32-bit Windows i Linux, źródła oraz stronę WWW z panelem. Instalator wymaga Pythona 3.9 lub nowszego. Oba komponenty można zainstalować na różnych komputerach. W Windows użyj polecenia `py -3` zamiast `python3`.

## Aktualizacja z 7.19.0 do 7.20.0

Zmieniają się strona, proces rotacji map i serwer archiwów. Biblioteka, `main.pas` i ustawienia gry są te same co w 7.19.0, więc serwery gry działają dalej bez restartu. Z 7.18.0 lub starszej najpierw wcześniejsze sekcje.

1. Jako właściciel bazy wykonaj jeszcze raz SQL strony (`install.py database --db-setup existing --role web` albo ręcznie `tools/community.sql`): dodaje `zs_web_lists.official`, oznaczenie listy serwera. Bez tej kolumny strona działa, brakuje tylko oznaczenia.
2. Wymień pliki strony. Uruchom ponownie proces poczty (`zitrostats-mail`), proces AntiFake (`zitrostats-antifake`) i serwer archiwów (`zitrostats-pack`), jeśli ich używasz: serwer archiwów ze starszego wydania odmawia wysłania archiwum rotacji. Przeładuj PHP-FPM.
3. Dopiero potem wymień `tools/map_rotation.py` i `tools/map_assets.py` i uruchom ponownie procesy rotacji map. Gdy strona widzi folder gry (`asset_dirs`, `server_asset_dirs`), dopisz do polecenia procesu `--no-archive` (przykład jest w [instrukcji angielskiej](INSTALL.md#map-rotation-and-map-packages)): proces usunie `rotation.zip`, który potrafi zajmować setki megabajtów i powstaje od nowa przy każdym starcie gry, a strona utworzy archiwum w chwili wysyłania.
4. Otwórz raz **Maplistę**. Strona pierwszy raz czyta pliki map w tle i pokazuje, ile już przeczytała; potem ZIP jest gotowy.
5. Tylko wtedy, gdy na serwerach gry działa AntiFake, a strona nie ma panelu AntiFake: ustaw `'privacy_antifake' => true` w `config.php`, żeby strona **Polityka prywatności** nadal mówiła, co zapisuje AntiFake.

**Menu.** Jest teraz krótkie: **Start**, **Mapy**, **Runy**, **Rankingi** i **Serwer**, a pozostałe strony są w listach pod nimi. Pełne menu przywraca **Panel → Funkcje strony → Menu strony**; wybór działa dla wszystkich, także w panelu, na telefonie i w koncie. Część stron ma nową nazwę albo nowe miejsce:

| Było | Jest |
|---|---|
| Wszystkie mapy | **Mapy → Archiwum map** |
| Climberzy, Gracze, Bronie, Sezony | **Rankingi** |
| Dema | **Serwer → Odtwarzacz dem** |
| Zacznij tutaj, Ostatnie walki, Ostatnio odwiedzający (linki na innych stronach) | **Serwer** |
| Panel: Ustawienia | **Panel → Funkcje strony** (grupa Strona) |
| Panel: Mapy, Historia | **Panel → Mapy climb**, **Panel → Historia decyzji** (grupa Gra) |
| Panel, grupa AntiFake: Ustawienia, System | **Panel → Ustawienia AntiFake**, **Panel → System AntiFake** |
| Moderacja (ikona u góry) | dla admina **Panel → Moderacja** (grupa Do zrobienia); moderator nadal ma ikonę |
| Konto gracza, strona Prywatność: wybór powiadomień i e-maili | **Konto gracza → Powiadomienia i e-mail** |
| Prywatność (stopka) | **Polityka prywatności** |

**Co się zmienia dla graczy.** Karta **Teraz na serwerze** pokazuje obok siebie mapę, graczy i czat, a kliknięcie obrazka otwiera szybki podgląd mapy. Listę map można zrobić, wklejając nazwy albo wybierając plik tekstowy, a każdy serwer pokazuje swoją obecną listę map, zawsze aktualną, jako ZIP i TXT. „Twój czas pobity” przychodzi tylko za runy zrobione po Twoim, a wiele naraz jako jedna wiadomość.

**Co się zmienia dla administracji.** Paczki map można zatwierdzać jedną po drugiej, a strona sama pokazuje odpowiedź gry. Powód decyzji zawsze dociera do autora. **Stan systemu** prowadzi z każdej kolejki do strony, na której coś czeka. Publiczną listę można zrobić listą serwera (**Oznacz jako listę serwera** na jej stronie), a linię czatu gry można zdjąć ze strony.

## Aktualizacja z 7.18.0 do 7.19.0

Zmieniają się biblioteka gry, `main.pas`, strona i dwa narzędzia serwera (konsola pokazuje `[ZitroStats] 7.19.0 started`). API skryptu zostaje 30, nie ma nowych tabel ani kolumn, a stary `settings.ini` działa bez zmian. Z 7.17.2 lub starszej najpierw wcześniejsze sekcje.

1. Zatrzymaj serwer gry. Wymień `main.pas` i bibliotekę (`zitrostats_dll.dll` w Windows, `zitrostats_dll.so` w Linuksie) z tego samego wydania, usuń `main.psb`, jeśli jest, uruchom serwer i sprawdź linię `[ZitroStats] 7.19.0 started` (linia `WARNING: the library` oznacza, że pliki są z różnych wydań).
2. Wymień pliki strony. Uruchom ponownie proces poczty (`zitrostats-mail`) i proces AntiFake (`zitrostats-antifake`), bo wczytują kod strony, i przeładuj PHP-FPM. Zalogowanie trwa teraz dobę: ustaw `session.gc_maxlifetime = 86400` także w `php.ini` albo daj stronie własny `session.save_path`, bo Debian czyści domyślny katalog według wartości z `php.ini`.
3. Jeśli ich używasz, wymień `tools/server_monitor.py` i `tools/climb_wr_webhook.py`; jednostka monitora potrzebuje `TimeoutStartSec=240`.
4. Przy `Engine = mysql-primary` zrób nową kopię (`/zs_backup`): kopiom ze starszych wydań może brakować tego, co zmieniło się w trakcie ich zapisu.
5. Jeśli chcesz, dopisz do `[Climb]` klucz `ReplayKeepDays` (0-3650 dni, 0 = zawsze, tak jest domyślnie): raz dziennie znikają powtórki i wycięte dema starszych runów, oprócz najlepszych czasów, rekordów mapy, runów czekających na decyzję i odrzuconych.

**Co się zmienia dla graczy.** Powtórka każdego ukończonego runu na Climbie zostaje, więc gdy lepszy run zostanie odrzucony, wraca poprzedni. Kto jest na serwerze, czyta, co stało się z jego runem, z powodem i czasem, który teraz się liczy, a po wolniejszym ukończeniu miejsce, które zachowuje. Gdy konto trzyma jeszcze zerwane połączenie, statystyki włączają się same kilka sekund po jego zniknięciu. W rundach survival bez drużyn ostatni żywy gracz wygrywa także wtedy, gdy reszta wyszła. Czat na żywo na stronie zachowuje ostatnie linie po zmianie mapy i po restarcie, najwyżej przez siedem dni.

**Co się zmienia dla administracji.** `/climb_delrun <run>` i `/climb_cp clear` najpierw pokazują, co zniknie, a działają z `yes` na końcu. `/climb_type`, `/climb_tier`, `/climb_ranked` i `/climb_mintime` przyjmują tylko całą nazwę mapy. `/climb_ghost` mówi, na co czeka duch. Raport dzienny wymienia grupę kont raz, a nie codziennie; pierwszy raport po aktualizacji pokaże grupy, które dotąd pomijał. **Panel → Dane serwera → Scal konta** pokazuje oba konta, zanim cokolwiek połączy. Pliki w `Example-configs/` zawierają tylko to, czego potrzebuje dany rodzaj serwera: przepisz ich linie do swojego `settings.ini` zamiast go zastępować.

## Aktualizacja z 7.17.2 do 7.18.0

Zmieniają się biblioteka gry, `main.pas`, strona i proces rotacji map (konsola pokazuje `[ZitroStats] 7.18.0 started`). API skryptu zostaje 30, strona dostaje jedną nową kolumnę, a stary `settings.ini` działa bez zmian. Z 7.17.0 i 7.17.1 kroki są te same; z 7.16.1 lub starszej najpierw wcześniejsze sekcje.

1. Zatrzymaj serwer gry. Wymień `main.pas` i bibliotekę (`zitrostats_dll.dll` w Windows, `zitrostats_dll.so` w Linuksie) z tego samego wydania, usuń `main.psb`, jeśli jest, uruchom serwer i sprawdź linię `[ZitroStats] 7.18.0 started` (linia `WARNING: the library` oznacza, że pliki są z różnych wydań).
2. Jako właściciel bazy wykonaj jeszcze raz SQL strony (`install.py database --db-setup existing --role web` albo ręcznie `tools/community.sql`): dodaje `zs_web_uploads.hidden`, dzięki czemu można usunąć odrzucone paczki map ze swojej listy.
3. Wymień pliki strony; `robots.txt`, `assets/icon.svg` i `pages/start.php` są nowe. Przeładuj PHP-FPM.
4. Wymień `tools/map_rotation.py` i `tools/map_assets.py` każdego procesu rotacji, dopisz do części `[Service]` jego jednostki `LimitAS=640M`, `MemoryMax=768M` i `MemorySwapMax=0`, wykonaj `systemctl daemon-reload` i uruchom procesy ponownie.
5. Przejdź przez **Pierwsze ustawienia w panelu** (niżej): adres dla graczy, łatwe mapy strony **Zacznij tutaj**, język i roboty, gdy strona stoi w podkatalogu.
6. Jeśli chcesz, dopisz do `settings.ini` nowe klucze. Każdy można pominąć:

| Sekcja | Klucz | Domyślnie | Co robi |
| :--- | :--- | :--- | :--- |
| `[Climb]` | `WelcomeMaps` | puste (wyłączone) | łatwe mapy rozdzielone przecinkami albo spacjami: gdy nikt nie gra, serwer czeka na jednej z nich |
| `[Climb]` | `WelcomeAfterMinutes` | `5` | po tylu minutach bez gracza w drużynie (0 = wyłączone) |
| `[Messages]` | `StarterMapsUrl` | puste | adres paczki ZIP z mapami na początek; widzi go gracz, którego gra rozłączyła się, żeby pobrać mapę |
| `[General]` | `ShortVisitDays` | `0` (wyłączone) | `short-visits.log` przechowuje przez tyle dni wiersz o każdej wizycie krótszej niż 3 minuty |
| `[Webhook]` | `Events` z `players` | wyłączone | wiadomość, gdy ktoś gra na serwerze, na którym nikogo nie było; razem z `PlayersAfterSeconds`, `PlayersPauseMinutes`, `PlayersIgnore`, `PlayersNames` i `ServerAddress` |

**Co się zmienia dla graczy.** Bieg na Climbie zaczyna się od pierwszego klawisza: stanie na starcie nie kosztuje czasu, spadanie ze startu dalej się liczy, a stare rekordy zostają. Pierwszy bieg po zmianie mapy i po wejściu na serwer zaczyna się we właściwym miejscu i jest mierzony. Nowe osoby nie tracą konta, gdy wyjdą po kilku próbach. `!topdayby`, `!topweekby`, `!topmonthby` i `!topseasonby` układają ranking okresu według wybranych metryk. `!zitro` pokazuje tematy, `!zitro map` znajduje komendy o mapach, a `!zitro all` pokazuje wszystkie komendy strona po stronie. Jedyny gracz na mapie może na niej zostać po ukończeniu: R, zanim mapa się zmieni. Strona otwiera się w języku przeglądarki i ma osobną stronę dla nowych osób.

**Co się zmienia dla administracji.** Samo `!mode` nie kończy już biegu i nie kasuje zapisów. `!climbtop` przyjmuje tryb, stronę i gracza. Paczka map spakowana w nietypowy sposób jest od razu odrzucana z powodem, a paczka, która dwa razy przerwie sprawdzanie, odpada na stałe. W Linuksie baza, która zniknie w połowie operacji, nie zatrzyma już serwera gry.

## Aktualizacja z 7.17.1 do 7.17.2

Zmieniają się strona i worker rotacji map; biblioteka gry i `main.pas` zostają 7.17.0 (konsola dalej pokazuje `[ZitroStats] 7.17.0 started`), bez SQL, baza i `settings.ini` bez zmian. Z 7.17.0 najpierw następna sekcja.

1. Wymień `tools/map_rotation.py` każdego workera rotacji (`tools/map_assets.py` i `tools/map_share.py` są takie jak w 7.17.1) i uruchom workery ponownie.
2. Wymień pliki strony; `website/lib/lang_7172.php` i `tests/website/map_check_7172.php` są nowe. Przeładuj PHP-FPM.

**Co się zmienia.** Mapa, której paczce brakuje używanego przez nią pliku (tekstury, krawędzi albo obrazu scenerii, którego nie ma też serwer), nie powoduje już odrzucenia paczki: paczka czeka na decyzję, karta mapy wymienia brakujące pliki, a moderator może wybrać mapę do maplisty albo tylko jej pliki i potwierdzić **Zainstaluj wybrane mapy bez brakujących plików**; mapa trafia na serwer bez nich, także na inne serwery zaznaczone przy paczce (plik kolidujący z zainstalowanym dalej zatrzymuje mapę). Podgląd mapy z paczki pokazuje w miejscu brakującej tekstury albo krawędzi domyślną teksturę gry (`textures/default.bmp` i `textures/edges/default.bmp` serwera). Lista map Climb ma kolumnę **Ostatnie ukończenie**: datę i godzinę najnowszego runa mapy (PURE, SAVE i coop; każdy run zalogowanego gracza oprócz odrzuconych), z sortowaniem. Paczka, którą worker 7.17.1 odrzucił z powodu braków, straciła ZIP razem z odrzuceniem: trzeba ją wysłać ponownie.

## Aktualizacja z 7.17.0 do 7.17.1

Zmieniają się strona i worker rotacji map; biblioteka gry i `main.pas` zostają 7.17.0 (konsola dalej pokazuje `[ZitroStats] 7.17.0 started`), bez SQL, baza i `settings.ini` bez zmian.

1. Wymień `tools/map_rotation.py` i `tools/map_assets.py` każdego workera rotacji (z `tools/map_share.py`, bez zmian) i uruchom workery ponownie.
2. Wymień pliki strony; `tests/website/map_check_7171.php` jest nowy. Przeładuj PHP-FPM.

**Co się zmienia.** Paczka map z Map Packera (`Soldat_MapPack.zip`) albo spakowana razem z własnym folderem przechodzi: foldery liczą się bez względu na wielkość liter i wewnątrz folderu paczki (`Soldat_MapPack/Maps/X.PMS` trafia do `maps/X.pms`), rozszerzenie mapy zmienia się na `.pms`, a pliki, które nie są mapą ani obrazem gry (README, listy packera, raport `missing/`), są pomijane i wypisane, zamiast odrzucać paczkę. Bajty za waypointami mapy, których gra nie czyta, już jej nie odrzucają: są obcinane przy instalacji. Paczka odrzucona przez sprawdzenie podaje plik, którego dotyczy powód (po polsku na polskiej stronie), nosi nazwy swoich map i można ją usunąć przyciskiem **Usuń z listy**; sama znika z listy po tygodniu. Każda paczka ma własny numer, więc wiele paczek o nazwie `Soldat_MapPack.zip` nigdy się nie miesza.

## Aktualizacja z 7.16.1 do 7.17.0

Zmieniają się biblioteka gry, `main.pas` i strona (konsola pokazuje `[ZitroStats] 7.17.0 started`); API skryptu 30, bez SQL, baza i `settings.ini` bez zmian. Z 7.15.1 i 7.16.0 kroki są te same; z 7.15.0 lub starszej najpierw wcześniejsze sekcje.

1. Zatrzymaj serwer gry, wymień `main.pas` i bibliotekę (`zitrostats_dll.dll` w Windows, `zitrostats_dll.so` w Linuksie) z tego samego wydania, uruchom go i sprawdź linię `[ZitroStats] 7.17.0 started`.
2. Wymień pliki strony; `tests/website/tele_boost_7170.php` jest nowy. Przeładuj PHP-FPM.

Najpierw gry: biblioteka starsza niż 7.17.0 odrzuca cały zestaw ze strefą boost z kierunkiem, więc kierunki ustawiaj dopiero, gdy wszystkie serwery Climb mają 7.17.0.

**Co się zmienia.** Każda część strefy boost może działać tylko w jedną stronę: poziom **w obie strony**, **tylko w lewo** albo **tylko w prawo**, pion **w obie strony**, **tylko w górę** albo **tylko w dół**. Część z jednym kierunkiem mnoży się tylko, gdy gracz leci w tę stronę (co najmniej 0,5 px/tick); inaczej zostaje bez zmian, więc strefa **tylko w górę** wzmacnia skok, a nie dociska spadania. Gdy żadna część się nie zmienia, nic się nie dzieje. `!tplist` i `/showtele` dopisują do `B` znak `<`, `>`, `^` lub `v`, a karta edytora i podgląd mapy pokazują strzałkę.

## Aktualizacja z 7.16.0 do 7.16.1

Zmieniają się tylko biblioteka gry i `main.pas` (konsola pokazuje `[ZitroStats] 7.16.1 started`); strona zostaje 7.16.0, API skryptu 30, bez SQL. Zatrzymaj serwer gry, wymień `main.pas` i bibliotekę z tego samego wydania, uruchom go.

**Co się zmienia.** Strefa boost potwierdza zdarzenie wzdłuż kierunku prędkości, którą nadała (7.16.0 brało kąt wyrzutu, 0 stopni, w prawo): boost zjedzony przez lag gracza idzie ponownie jak przy wyrzucie, także w lewo i w górę, a powolny boost w górę nie jest ponawiany przez to, że grawitacja go hamuje.

## Aktualizacja z 7.15.1 do 7.16.0

Zmieniają się biblioteka gry, `main.pas` i strona (konsola pokazuje `[ZitroStats] 7.16.0 started`); API skryptu zostaje 30, baza i `settings.ini` bez zmian. Procesy rotacji map zostają jak w 7.13.0, AntiFake zostaje 2.3.0. Z 7.15.0 najpierw wykonaj **Aktualizację z 7.15.0 do 7.15.1** (jej SQL); z 7.13.0 lub 7.14.0 jeszcze wcześniej aktualizację do 7.15.0.

1. Zatrzymaj serwer gry, wymień `main.pas` i bibliotekę (`zitrostats_dll.dll` na Windows, `zitrostats_dll.so` na Linuxie) z tego samego wydania, uruchom go i sprawdź linię `[ZitroStats] 7.16.0 started` (linia `WARNING: the library` znaczy, że pochodzą z różnych wydań).
2. Wymień pliki strony; nowy jest `tests/website/tele_boost_7160.php`. Przeładuj PHP-FPM.

Najpierw gra: biblioteka starsza niż 7.16.0 odrzuca cały zestaw ze strefą boost, więc publikuj strefy boost dopiero, gdy każdy serwer Climb ma 7.16.0.

**Co się zmienia.** Strefy boost na mapach Climb. Edytor teleportów ma **+ Boost**: wyrzut w trybie **boost**, który mnoży całą prędkość gracza wchodzącego w strefę, w którąkolwiek stronę leci - w poziomie jednym mnożnikiem, w pionie drugim (każdy x0,0-x4,0; x1,0 zostawia tę część bez zmian, poniżej x1,0 ją hamuje) - raz przy wejściu albo klawiszem tele, z zasadą flagi i ochroną jak każdy wyrzut i z limitem 11 px/tick na oś jak one. Gracz, który prawie stoi (poniżej 0,5 px/tick), nie dostaje nic. `!tplist` pokazuje strefę boost z `B` zamiast kąta (`x1.5/1.2`, gdy mnożniki się różnią), `/showtele` i podgląd mapy opisują ją słowem `boost`, a jej zdarzenie w runie liczy się jako oficjalny skok jak u wyrzutu.

## Aktualizacja z 7.15.0 do 7.15.1

Zmienia się tylko strona (`ZS_WEB_VERSION` w `lib/bootstrap.php` to `7.15.1`); biblioteka gry, `main.pas` i procesy rotacji map zostają jak w 7.15.0.

1. Wymień pliki strony; nowy jest `tests/website/comments_links_7151.php`.
2. Jako właściciel bazy nałóż ponownie SQL strony (`install.py database --db-setup existing --role web` albo ręcznie `tools/community.sql`): dodaje `zs_web_comments.link_check`. Do tego czasu strona nie pokazuje nic z nowego sprawdzania.
3. Zrestartuj proces poczty (`zitrostats-mail`) i proces AntiFake (`zitrostats-antifake`), które wczytują kod strony, i przeładuj PHP-FPM.

**Co się zmienia.** Ikona moderacji w menu liczy każdą kolejkę, która czeka na decyzję: oceny wstrzymane przez wykrywanie (Podejrzane), prośby, zgłoszenia komentarzy i wiadomości, runy, gdy decydują o nich moderatorzy (`mod_runs`), oraz komentarze z linkami do innych stron; kliknięcie otwiera pierwszą kolejkę, w której coś czeka. Komentarz z linkiem do innej strony (to, co edytor rysuje jako link, nie link do adresu samej strony) pokazuje się od razu i czeka na sprawdzenie: **Moderacja → Komentarze → Z linkami** wymienia takie komentarze, czekające najpierw, każdy z przyciskiem **Link w porządku**; zatwierdzenie albo usunięcie komentarza też liczy się jako sprawdzenie. Poprawka autora, która dodaje adres, czeka ponownie; komentarze moderatorów nie wymagają sprawdzenia. Panel → Społeczność → Komentarze wyłącza sprawdzanie (`cmt_link_check`). Komentarze wstrzymane przez moderację wstępną dalej liczą się tylko w menu moderacji.

## Aktualizacja z 7.13.0 lub 7.14.0 do 7.15.0

Zmieniają się biblioteka, `main.pas` i strona (konsola pokazuje `[ZitroStats] 7.15.0 started`); API skryptu zostaje 30. Z 7.13.0 obejmuje to zmiany 7.14.0 (niżej), które nie zmieniały bazy. Procesy rotacji map i serwer archiwów zostają jak w 7.13.0; AntiFake 2.3.0 to osobne wydanie i działa tak samo z 7.14.0 i 7.15.0.

1. Wymień pliki strony; `lib/lang_7150.php` jest nowy. Strona runu pokazuje postęp względem pobitego rekordu (po checkpointach albo po pięciu częściach drogi na mapie bez nich), własne czasy mapy i runy gracza pokazują typowy czas (medianę 10 ostatnich zatwierdzonych ukończeń), mapa cieplna ma jedną skalę i ponumerowane najgorętsze pola, mapa z dziennikiem walk pokazuje odległości i strefy ostatniego trafienia, aktywność AntiFake pokazuje powroty nowych kont i to, czy czas rośnie przez więcej wizyt, czy dłuższe, przegląd łączy małe kraje, Moje dane AntiFake zaczynają się od Mojego tygodnia, a Panel → Stan systemu ma podgląd limitów.
2. Jako właściciel bazy zastosuj ponownie SQL strony (`install.py database --db-setup existing --role web` albo ręcznie `tools/community.sql`): dodaje `zs_web_members.af_week`, wybór Mojego tygodnia w Prywatności. Do tego czasu Mój tydzień pokazuje ostatnie 7 dni, a Prywatność nie ma tego wyboru.
3. Tylko z 7.13.0: uruchom ponownie proces indeksu AntiFake (`systemctl restart zitrostats-antifake`), jak przy 7.14.0.
4. Zatrzymaj serwer gry, wymień razem `zitrostats_dll.dll` lub `zitrostats_dll.so` i `main.pas`, uruchom go. Przy włączonym `[MySQL]` pierwsza kopia na stronę dodaje do `zs_climb_runs` cztery kolumny (`prev_run`, `prev_best`, `prev_splits`, `auto_splits`), tak jak wcześniejsze wersje dodawały swoje. Run zapisuje postęp od następnego rekordu osobistego; wcześniejsze runy go nie mają. Nowe komendy: `!mytimes recent [save|coop]`, `/zs_mirror`, `/zs_matrixpreview [dni] [dni mapy]`.

## Aktualizacja z 7.13.0 do 7.14.0

Zmieniają się biblioteka, `main.pas` i strona (konsola pokazuje `[ZitroStats] 7.14.0 started`); baza nie (bez nowych tabel i kolumn), API skryptu zostaje 30. Procesy rotacji map, serwer archiwów i AntiFake zostają jak w 7.13.0.

1. Wymień pliki strony; `lib/lang_7140.php` i `pages/system.php` są nowe. Panel → Stan systemu pokazuje na jednej stronie dziennik walk, AntiFake (serwery i archiwum), decyzje wykonane przez grę, kolejki, powtórki i dema runów, pocztę i wspólne pliki map. Panel → Mapy climb pokazuje trudność sugerowaną przez grę (progi: gracze i próby) z przyciskiem „Zastosuj zaznaczone”; historia rekordów mapy podaje, jak długo każdy rekord się utrzymał.
2. Uruchom ponownie proces indeksu AntiFake (`systemctl restart zitrostats-antifake`): po zmianie reguł powiązań panel pokazuje, że pary się przeliczają, dopóki proces tego nie zrobi.
3. Zatrzymaj serwer gry, wymień razem `zitrostats_dll.dll` lub `zitrostats_dll.so` i `main.pas`, uruchom go. Nowe komendy: `!mapinfo attempts`, `!routeinfo`, `!coopme <run> <run>`, `!session rate`, `/climb_pending age`, `/zs_perf delta`, `/zs_backups plan` i `/zs_fightbudget`. Pierwszego dnia miesiąca nowy sezon zaczyna się przed dziennym bilansem, a bilans nigdy nie sprowadza punktów sezonu poniżej 0; odrzucony lub usunięty run zabiera „Record Breaker”, gdy gracz nie ma innego zatwierdzonego rekordu.

## Aktualizacja z 7.12.4 do 7.13.0

Zmieniają się biblioteka, `main.pas`, strona i instalator (konsola pokazuje `[ZitroStats] 7.13.0 started`); baza strony dostaje tabelę `zs_web_tele_sets`, a konto strony uprawnienia do niej. Procesy rotacji map i serwer archiwów zostają jak w 7.12.3.

1. Wymień pliki strony; `lib/tele.php`, `lib/lang_7130.php`, `pages/tele.php`, `assets/tele-editor.js` i `tools/tele.sql` są nowe. Do kroków 2 i 3 strona nie pokazuje nic z teleportów.
2. Jako właściciel bazy nadaj jeszcze raz SQL i uprawnienia strony (`install.py grants`, jak w części o ręcznym przygotowaniu SQL w instrukcji angielskiej, albo `install.py database --db-setup existing --role web`). `tools/tele.sql` tworzy `zs_web_tele_sets` (wersje obiektów każdej mapy), dodaje `payload` do `zs_climb_decisions`, gdy go brakuje, oraz rodzaje `tele` i `telefix` do `zs_web_requests.kind` (`ALTER TABLE`, więc potrzebny jest właściciel); konto strony dostaje `SELECT`, `INSERT`, `UPDATE` i `DELETE` na `zs_web_tele_sets`. Plik można uruchomić ponownie.
3. Zatrzymaj każdą grę strony - Climb i pozostałe - gdy nie ma na niej graczy, uruchom `upgrade-game` (ręcznie: wymień `zitrostats_dll.dll` / `zitrostats_dll.so` i `main.pas` oraz usuń `main.psb`) i uruchom ją ponownie; biblioteka i `main.pas` działają tylko razem (API skryptu 30). Pierwszy start serwera Climb dodaje kontem gry `tele_set` i `tele_state` do `zs_climb_maps`, `teles`, `pads`, `tele_set` i `tele_events` do `zs_climb_runs` oraz `payload` do `zs_climb_decisions`, jeśli nie zrobił tego krok 2.
4. Uruchom ponownie proces poczty (`zitrostats-mail`) i proces w tle AntiFake (`zitrostats-antifake`), które wczytują kod strony, a potem przeładuj PHP-FPM.
5. Nowe klucze `[Climb]` mogą nie być wpisane w `settings.ini`: działają wartości domyślne z tabeli (opisuje je `settings.example.ini`). Teleporty wymagają `[Bridges] MemoryReads = 1`, ustawienia domyślnego.

| Klucz | Domyślnie | Zakres | Co robi |
|---|---|---|---|
| `Tele` | `1` | `0`-`1` | teleporty i wyrzuty map |
| `TeleKey` | `changeweapon` | `throw`, `changeweapon`, `flagthrow` | klawisz obiektów uruchamianych klawiszem; nie ten sam co `SaveKey` |
| `TeleWindowTicks` | `30` | 5-120 | najkrótsze czekanie na potwierdzenie ruchu |
| `TeleRetryTicks` | `8` | 2-40 | po tylu tickach (i pingu gracza) gracz wciąż przy źródle dostaje ruch jeszcze raz |
| `TeleRetries` | `2` | 0-2 | najwyżej tyle razy |
| `TeleConfirmTicks` | `3` | 1-20 | ticki przy wyjściu, które potwierdzają ruch |
| `TeleTolerance` | `16` | 4-64 | piksele, które jeszcze liczą się jako „na miejscu” |
| `TeleTextLayer` | `40` | 1-254 | pierwsza warstwa WorldText `!showtele` |
| `TeleTextLayers` | `156` | 2-156 | ile warstw używa, dwie na punkt - kropka i napis (domyślnie 40-195: 78 punktów naraz, przy większej liczbie najbliższe); inne skrypty też mogą używać warstw |
| `TeleCmdSeconds` | `5` | 0-60 | odstęp między dwoma `!showtele` albo `!tplist` jednego gracza |

**Co się zmienia.** Teleporty (tunele) i wyrzuty na mapach Climb. Admin rysuje je na stronie mapy (**Edytuj teleporty**): tunel prowadzi od wejścia (koło, kwadrat, prostokąt albo wielokąt) do wyjścia, w jedną stronę albo w obie (`A1`/`A2`), zachowując prędkość albo ją mnożąc (0-4); wyrzut nadaje prędkość wzdłuż swojego kąta (0,5-11 pikseli na tick) albo ją mnoży (0-4). Każdy obiekt działa po wejściu albo klawiszem `TeleKey`, dla każdego gracza, tylko z flagą albo tylko bez flagi, i ma **ochronę po wyjściu** (0-5 s, domyślnie 1 s): działa znowu dla gracza, gdy ten wyjdzie z jego kształtu i minie tyle sekund; lądowanie w drugim końcu tunelu dwukierunkowego liczy się jako bycie w nim. Członkowie strony zgłaszają zestaw albo poprawkę (**Zaproponuj teleporty**, **Zgłoś poprawkę**; jeden dzienny limit dla obu, ustawiany w **Panel → Społeczność**); admin otwiera zgłoszenie w edytorze i publikuje je - jeśli chce, z resetem rekordów mapy i nowym czasem minimalnym - albo odrzuca z powodem. Gra dostaje opublikowaną wersję jako decyzję `tele_set` (obiekty w `payload`; `tele_off` je wyłącza), trzyma ją w `climb-teles.txt` w `DataPath` i wykonuje ruchy w `main.pas` przez `Move` i `SetVelocity`: czeka na potwierdzenie tak długo, jak wymaga ping gracza, i ponawia ruch, który nie dotarł; potwierdzony ruch nie jest skokiem dla `MaxStepPixels`. `!showtele` pokazuje graczowi obiekty przez 30 s, a `!tplist` ich miejsca; `/tele_off`, `/tele_on` i `/tele_reload` są dla adminów. Strona rysuje obiekty w podglądzie mapy, w powtórkach i na mapie na żywo (z ustawieniami w dymku), zaznacza ruchy na osi czasu powtórki, oznacza mapy z obiektami (filtr **Tele** na listach) i runy z inną wersją, a w **Panel → Dane serwera** liczy ruchy każdej gry.

## Aktualizacja z 7.12.3 do 7.12.4

Zmienia się tylko strona. Biblioteka, `main.pas`, procesy rotacji map, baza danych i jej uprawnienia oraz ustawienia gry zostają jak w 7.12.3 (konsola dalej pokazuje `[ZitroStats] 7.12.3 started`).

1. Wymień pliki strony; `lib/lang_7124.php` jest nowy. Nie ma SQL do uruchomienia ani nowych uprawnień do nadania.
2. Uruchom ponownie proces w tle AntiFake (`zitrostats-antifake`), który wykonuje nowe zadanie archiwum, a potem przeładuj PHP-FPM. Serwerów gry nie trzeba uruchamiać ponownie.

**Co się zmienia.** Przełącznik **Czasy w sekundach** stoi w wierszu tytułu strony, po prawej stronie tytułu (na telefonie pod nim), ze stoperem i napisem przy każdej szerokości; ten sam wiersz dzielą przyciski przy tytułach innych stron (zarządzanie runem, historia rotacji, rejestr, moderacja, walki, panel AntiFake). W **Panel → Poczta** pole adresu testowego i jego przycisk są w jednym wierszu i mają tę samą wysokość, a pole pokazuje przykładowy adres. Maplista używa wyszukiwarki innych list, a karty graczy Climb zaczynają się od lewej jak inne listy kart. Na stronie mapy każdy wiersz tablicy PURE i SAVE ma przycisk, który otwiera w oknie wszystkie runy tego gracza na mapie: domyślnie w trybie tablicy albo we wszystkich trybach (z runami COOP drużyn, w których gracz był), domyślnie we wszystkich stanach (odrzucone z plakietką), od najszybszego, od najnowszego albo wg numeru, po 25 na stronę, z PB gracza i stratą do niego oraz linkiem do powtórki. Adres dostaje `&runs=<konto>`: Wstecz zamyka okno, Dalej otwiera je ponownie, udostępniony adres otwiera stronę z oknem, a bez JavaScriptu link pokazuje listę w tablicy. W panelu AntiFake ostrzeżenie o kontach z historią przyciętą przed początkiem archiwum ma przycisk **Akceptuj znane luki** (pyta ponownie o hasło admina); ostrzeżenie nie wraca, dopóki nie znajdzie się nowa luka, a **System AntiFake → Indeks** pokazuje, kto i kiedy je zaakceptował, z przyciskiem **Cofnij akceptację**.

## Aktualizacja z 7.12.2 do 7.12.3

Zmieniają się biblioteka, `main.pas`, strona i narzędzia (konsola pokazuje `[ZitroStats] 7.12.3 started`). Baza danych i jej uprawnienia zostają jak w 7.12.0.

1. Zatrzymaj każdą grę, gdy nie ma na niej graczy (albo przy restarcie), uruchom `upgrade-game` (ręcznie: wymień `zitrostats_dll.dll` / `zitrostats_dll.so` i `main.pas` oraz usuń `main.psb`) i uruchom ją ponownie; biblioteka i `main.pas` działają tylko razem.
2. Wymień pliki strony; `lib/lang_7123.php` jest nowy. Nie ma SQL do uruchomienia ani nowych uprawnień do nadania.
3. Uruchom ponownie proces w tle AntiFake (`zitrostats-antifake`), proces poczty (`zitrostats-mail`), procesy rotacji map i serwer archiwów (`zitrostats-pack`), a potem przeładuj PHP-FPM.

**Co się zmienia.** Poprawki z audytu całego kodu. Limit przechowywania, który jest błędny, pusty albo spoza zakresu (`[FightLog] KeepDays` i `MaxSizeMB`, nieznany klucz w `[FightLog]`, `BackupKeep`, `BackupDays`, `MatrixPruneDays`, `MatrixMapPruneDays`, `[Climb] DemoKeepDays`), nie jest już przycinany do granicy: nic nie jest usuwane do czasu poprawki, konsola podaje klucz, a `/zs_status` pokazuje wstrzymanie. `/zs_reload` zostawia poprzednie poprawne limity i odmawia zmiany `[MySQL] ServerID`, `Host`, `Port` albo `Database`, która wymaga restartu (użytkownik i hasło mogą się zmienić). Zalecany jest AntiFake 2.2.1; jego nowy `antifake.pas` wymaga jego nowej biblioteki, więc wymień oba razem.

## Aktualizacja z 7.12.1 do 7.12.2

Zmienia się tylko strona. Biblioteka, `main.pas`, proces rotacji map, proces w tle AntiFake i jego ustawienia, baza danych i ustawienia gry zostają jak w 7.12.0 (konsola dalej pokazuje `[ZitroStats] 7.12.0 started`).

1. Wymień pliki strony; `pages/my-requests.php` i `lib/lang_7122.php` są nowe. Nie ma SQL do uruchomienia ani nowych uprawnień do nadania; procesu rotacji map ani procesu w tle AntiFake (`zitrostats-antifake`) nie trzeba uruchamiać ponownie.

**Co się zmienia.** Kolumna **Ostatni rekord** na liście map Climb idzie za rekordem, który admin wybiera w **Panel → Funkcje strony → Czasy**: PURE, a gdy go brak – SAVE (domyślnie); tylko PURE; tylko SAVE; SAVE, a gdy go brak – PURE; nowszy z PURE i SAVE (jak w 7.12.1) albo lepszy czas z PURE i SAVE, przy równych PURE – jedyna opcja, która porównuje czasy. Przy dacie jest dopisek PURE albo SAVE, domyślne sortowanie idzie za wyborem, a mapy bez tego rekordu są na końcu. Prośby o mapy przechodzą ze strony powiadomień na własną stronę **Moje prośby**, obok Powiadomień w menu konta: każda prośba wysłana albo poparta z konta, najnowsze najpierw, w każdym stanie, po 20 na stronę, z filtrem stanu; otwartą można wycofać, rozpatrzone zostają jako historia (przyciski **Usuń** i **Usuń rozpatrzone** z 7.12.1 znikają). Powiadomienie o decyzji prowadzi na tę stronę i można je usunąć jak każde inne. Znaczniki zapisane przez te przyciski (wiersze `zs_web_notifications` rodzaju `req_hide`) od razu znikają z powiadomień, a usuwa je cogodzinne sprzątanie strony. W panelu AntiFake listy **Multikont** są w karcie jak pozostałe listy, zabarwiony wiersz ma 8 px odstępu między krawędzią koloru a tekstem, a daty na listach nie łamią się w środku.

## Aktualizacja z 7.12.0 do 7.12.1

Zmienia się tylko strona. Biblioteka, `main.pas`, proces rotacji map, proces w tle AntiFake i jego ustawienia, baza danych i ustawienia gry zostają jak w 7.12.0 (konsola dalej pokazuje `[ZitroStats] 7.12.0 started`).

1. Wymień pliki strony. Nie ma SQL do uruchomienia ani nowych uprawnień do nadania; procesu rotacji map ani procesu w tle AntiFake (`zitrostats-antifake`) nie trzeba uruchamiać ponownie.

**Co się zmienia.** Paczki map serwerów ze wspólnymi plikami map (**Panel → Serwery → Pliki map**): strona każdego wspólnego serwera i widok wszystkich serwerów przyjmują paczkę. Trafia ona do sprawdzenia na serwer prowadzący wspólnych plików (najniższe ID, ten, który trzyma wszystkie pliki), a o tym, kto może ją wysłać, decydują zasady wysyłania tego serwera; widok kilku serwerów, których paczki trafiają na różne serwery, pyta, dokąd ją wysłać. Gdy serwer prowadzący zatwierdza paczkę, pozostałe wspólne serwery są już zaznaczone i dostają jej mapy jako twarde dowiązania do jego plików. Zasady wysyłania i nadesłane mapy innego wspólnego serwera mówią o tym i prowadzą do tych serwera prowadzącego. Lista map Climb pokazuje, kiedy padł ostatni rekord każdej mapy (nowszy z PURE i SAVE), i domyślnie zaczyna od najnowszych; pozostałe sortowania zostają. Każde powiadomienie można usunąć osobno, a rozpatrzoną prośbę (zatwierdzoną, odrzuconą albo nieudaną) można usunąć z listy **Twoje prośby**, jedną albo wszystkie naraz; poparcie, które policzyła, zostaje. **Moje dane AntiFake** podają, kiedy przygotowano odpowiedź i do kiedy jest ważna, pozwalają poprosić ponownie w ramach 3 próśb na godzinę (z liczbą pozostałych albo godziną następnej) i pokazują nazwy i wizyty konta stronami. W panelu AntiFake wyszukiwarka w **Ustawieniach** ma odstęp od karty pod nią; **Multikonta → Do sprawdzenia** nazywają trzy liczby kolumny **Dni** (razem · A · B), mówią, że data pod nimi to pierwszy dzień okna pary (nie archiwum), i pokazują ostatnią grę A i B jako dni z godziną w podpowiedzi; **System AntiFake → Dziennik** opisuje słowami przełączniki strony i prośby graczy o ich własne dane.

## Aktualizacja z 7.11.0 do 7.12.0

Zmieniają się biblioteka, `main.pas`, strona i instalator; ustawienia gry dostają sekcję `[FightLog]` (domyślnie wyłączoną). Proces rotacji map zostaje jak w 7.11.0.

1. Wymień pliki strony. Strona pokazuje dziennik walk dopiero tam, gdzie gra założyła jego tabele, a jej konto może je czytać, więc może iść pierwsza.
2. Zatrzymaj każdą grę, uruchom `upgrade-game` (ręcznie: wymień `zitrostats_dll.dll` / `zitrostats_dll.so` i `main.pas` oraz usuń `main.psb`) i uruchom ją ponownie; konsola pokazuje `[ZitroStats] 7.12.0 started`. Nic więcej się nie zmienia, dopóki dziennik walk jest wyłączony.
3. Aby zachować walki serwera dla strony, dodaj `[FightLog]` do jego `settings.ini` jak w `settings.example.ini`: `Enabled = 1`, `KeepDays` (1-365, domyślnie 90), `MaxSizeMB` (64-16384, domyślnie 256), `TeamKills` i `OnlyCounted`, i uruchom tę grę ponownie. Wymaga kopii do SQL (`[MySQL] Engine = mirror` albo `mysql` / `mysql-primary` z `WebsiteTables = 1`); na serwerze `[Climb]` z `CountCombatStats = 0` zostaje wyłączony, a konsola mówi dlaczego. Pierwsze przejście kopii zakłada `zs_fights`, `zs_fight_state` i `zs_fight_accounts` kontem gry, które ma już do tego prawa (`CREATE`, `ALTER`, `INDEX`, `DELETE`).
4. Zaplanuj miejsce na dysku: dziennik mieści się w `MaxSizeMB` razem z indeksami i wolnym miejscem tabeli (najstarsze walki odchodzą, gdy liczony rozmiar dojdzie do 70% tej wartości). Mniejsze `MaxSizeMB` albo `KeepDays` usuwa najstarsze walki na zawsze przy następnym przejściu, więc przed zmniejszeniem zrób świeży zrzut bazy strony. Plik tabeli sam się nie zmniejsza: miejsce usuniętych walk zajmują następne (`OPTIMIZE TABLE zs_fights`, ręcznie, oddaje je i potrzebuje tyle wolnego miejsca, ile zajmuje tabela).
5. Po pierwszym przejściu z włączonym dziennikiem nadaj uprawnienia strony jeszcze raz jako właściciel bazy (`install.py grants` albo `install.py database --db-setup existing --role web`): konto strony dostaje `SELECT` do `zs_fights`, `zs_fight_state` i `zs_fight_accounts` i nic więcej na nich. Uprawnienia obejmują tylko istniejące tabele, więc uruchomienie przed tym przejściem nic nie daje, a do tego czasu strona nie pokazuje dziennika walk.
6. Kopie: zrzut bazy strony może pominąć wiersze `zs_fights` (`mariadb-dump --ignore-table=<baza>.zs_fights <baza>`, a po nim do tego samego pliku `mariadb-dump --no-data <baza> zs_fights` dla pustej tabeli); `zs_fight_state` i `zs_fight_accounts` są małe i idą w całości. Po odtworzeniu z takiego zrzutu dziennik zaczyna od zera: biblioteka widzi pustą tabelę i liczy go od nowa, a numery walk rosną dalej. Odtworzenie kopii statystyk (`/zs_restore`) nie cofa tego, co dziennik już zrobił ze swoimi walkami: walki usunięte resetem wszystkich graczy albo serwera zostają usunięte, a scalone albo zresetowane konta zostają z tym, co dostały.

**Co się zmienia.** Z `[FightLog] Enabled = 1` każda śmierć gracza z ręki gracza - przeciwnika, członka drużyny (`TeamKills = 1`) albo zabójcy, który wyszedł, gdy trafienie mówi, kim był - trafia do bazy strony z tym, co pokazuje o niej `!lastfight`: trafienia w obie strony ze strefą, odległością, czasem lotu i oceną uniku, zabójstwa i notatki, asysty, boty biorące udział i punkty; śmierci od bota, od świata i z własnej ręki nie są zapisywane. Zapis powstaje, gdy rekord się zamyka (po `[LastFight] AfterSeconds`, przy odrodzeniu, gdy gracz wychodzi, gdy licznik ticków serwera zaczyna od nowa, przy zatrzymaniu); wątek gry nigdy nie czeka na bazę: kopia do SQL zapisuje do 200 walk na przejście, a gdy bazy nie ma, trzyma do 2000 oczekujących (ponad to najstarsza liczy się jako utracona). Przy `Engine = mysql` walka czeka do 10 minut na numer nowego konta ze wspólnej bazy. Scalenia kont i resety gracza, wszystkich graczy albo serwera obejmują już zapisane walki, porcjami, także po ponownym uruchomieniu. `/zs_status` pokazuje liczbę walk w dzienniku, jego rozmiar, najstarszą i utracone. `!lastfight` i wiersze po śmierci są jak dotąd; z `[LastFight] Enabled = 0` śmierci są dalej rejestrowane dla dziennika. `!fixflag` i `!fixflags` to dwie inne nazwy `!resflag`: to samo głosowanie, ten sam przełącznik (`[MapVote] FlagResetCommand`) i zasady; `!zitro` pokazuje je obok niej na mapach Capture the Flag i Infiltration.

**Na stronie.** Gdzie serwer zachowuje walki, jego strona ma kartę **Ostatnie walki** i ich listę (`?p=fights`): od najnowszej, po 30 na stronę, bez zabójstw drużynowych, chyba że się o nie poprosi, z filtrem broni. Strona walki (`?p=fight&id=N`) pokazuje to, co `!lastfight` w grze: ofiarę, zabójcę, broń, strefę, odległość, lot pocisku i unik, punkty, asysty i czas życia, a pod nimi trafienia sekunda po sekundzie w obie strony ze strefami, obrażeniami, zdrowiem, odległością, lotem, prędkością i unikiem, zabójstwa i notatki HUD oraz to, kto trafił ofiarę i kogo trafiła ofiara. Profil gracza ma kartę **Walki** (jego śmierci i zabójstwa, z filtrami przeciwnika i broni). Gracz, który w prywatności ukrywa statystyki albo aktywność, jest w każdej walce ukrytym graczem dla wszystkich, także dla administracji; strona **Polityka prywatności** mówi, co dziennik trzyma i jak długo. **Panel → Dane serwera** pokazuje, co dziennik zawiera (walki, liczony rozmiar wobec `MaxSizeMB`, najstarszą, utracone), a **Panel → Ustawienia gry** ma sekcję `[FightLog]` i ostrzega przed mniejszym `KeepDays` albo `MaxSizeMB` (najstarsze walki odchodzą na zawsze) i przed wyłączeniem dziennika. Strony wysyłają `noindex` i odpowiadają jednemu adresowi najwyżej 120 razy na minutę.

## Aktualizacja z 7.10.1 do 7.11.0

Zmieniają się strona i instalator. Biblioteka, `main.pas`, proces rotacji map i ustawienia gry zostają jak w 7.10.1 (konsola dalej pokazuje `[ZitroStats] 7.9.0 started`).

1. Nadaj uprawnienia strony jako właściciel bazy (`install.py grants` albo `install.py database --db-setup existing --role web`). `tools/antifake-site.sql` dodaje w bazie strony dwie tabele **Moich danych AntiFake** (`zs_afpub_own_asks`, `zs_afpub_own`); konto strony może tylko wstawić prośbę i czytać odpowiedzi; ponowne uruchomienie niczego nie zmienia.
2. Tam, gdzie AntiFake jest podłączony, nadaj jego uprawnienia jeszcze raz (`install.py antifake` albo SQL z `install.py antifake-grants`): konto procesu w tle dostaje prawa do dwóch nowych tabel. Uprawnienia konta panelu się nie zmieniają.
3. Wymień pliki strony i uruchom ponownie proces w tle AntiFake (`systemctl restart zitrostats-antifake`; przy cogodzinnym zadaniu Windows nowe pliki weźmie następne uruchomienie).
4. Ustawienia i decyzje z panelu wymagają AntiFake Extended 2.2.0 na serwerach gry z `[Website] WebSettings = 1` (ustawienia) i `WebVerdicts = 1` (decyzje) w ich `settings.ini`, czytanymi przy starcie serwera gry; bez nich panel mówi, dlaczego przyciski są wyłączone. Od 7.11.0 limity przechowywania (dni i liczniki `Retention`, `Visits` i `Geo` w AntiFake) zmienia się w **Panel → Ustawienia AntiFake**: przed pierwszym skróceniem zrób świeży zrzut bazy AntiFake.

**Co się zmienia.** **Panel → Ustawienia AntiFake** zmienia ustawienia AntiFake z panelu przez prośby AntiFake 2.2.0: siedem limitów przechowywania wspólnych dla wszystkich serwerów bazy (po jednej wartości, którą każdy serwer gry wpisuje do swojego `settings.ini` przy najbliższej wymianie; dostępne tylko wtedy, gdy każdy serwer gry ma 2.2.0, odpowiada i ma w użyciu `WebSettings = 1`; wartość, która trzyma mniej, wymaga „Rozumiem” i mówi, co zachowa archiwum strony), ustawienia jednego albo wszystkich serwerów naraz, krok sprawdzenia, ponowne hasło, historię z odpowiedzią serwera gry w języku strony i „Cofnij”, ustawienia, których panel nie zmienia (sekrety tylko jako ustawione albo nie), i usunięcie z listy serwera, którego już nie ma. Każda zmiana to prośba, którą serwer gry sprawdza własną listą, zakresami i progiem; zostawia stary plik jako kopię i odpowiada. **Multikonta** dostają przyciski decyzji (ta sama osoba, rodzina, ignoruj, wyczyść; bez hasła, z wpisem w dzienniku, najwyżej 120 na administratora na godzinę), widocznej na każdym serwerze gry i w indeksie, oraz zakładkę **Grupy** (konta połączone parami wartymi uwagi). **Aktywność → Dni** pokazuje też wykres jednego serwera. **System AntiFake → Dla graczy** włącza **Moje dane AntiFake** (domyślnie wyłączone): zalogowany gracz prosi, a proces w tle przygotowuje na 10 minut to, co gra pozwala graczowi widzieć o jego własnych kontach powiązanych przez Steam, z adresami w masce. Publiczna lista ostatnio odwiedzających nazywa serwery według mapowania z panelu, własne słowa procesu w tle w **System AntiFake → Indeks** są pokazywane w języku strony, skrócone archiwum prosi o drugą zgodę z własnym powodem (co usunie pierwsze sprzątanie), a pole wyboru obok dwuwierszowego opisu zachowuje swój rozmiar.

## Aktualizacja z 7.10.0 do 7.10.1

Zmienia się tylko strona. Biblioteka, `main.pas`, proces rotacji map, proces w tle AntiFake i jego ustawienia, baza danych i ustawienia gry zostają jak w 7.10.0 (konsola dalej pokazuje `[ZitroStats] 7.9.0 started`).

1. Wymień pliki strony. Nie ma SQL do uruchomienia ani nowych uprawnień do nadania; procesu w tle AntiFake (`zitrostats-antifake`) nie trzeba uruchamiać ponownie.

**Co się zmienia.** Strony AntiFake w panelu. Ramka ostrzeżeń (Przegląd, System) ma pod sobą taki sam odstęp jak każda inna ramka, zamiast stykać się z blokiem pod nią. Powód, dla którego serwer wstrzymuje przycinanie danych, jest podany w języku strony: AntiFake publikuje go po angielsku, **System AntiFake → Połączenie** pokazuje dodatkowo oryginalne słowa AntiFake, a powód nieznany panelowi jest nazwany wprost. **Gracze** dostają kolumnę **Komputer** obok **Steam**: obie zamaskowane, dopóki pełny widok jest wyłączony, każda wartość to przycisk, który pokazuje konta używające tego samego konta Steam albo komputera (przez POST i token sesji, wartość nigdy nie trafia do adresu; filtry listy zostają; wpis w dzienniku jak przy szukaniu po adresie), a wyszukiwanie „wszędzie”, które znajdzie komputer, trafia do dziennika jako szukanie po komputerze. Wizyty i ostatnio odwiedzający pokazują komputer każdej wizyty, a lista Graczy w pełnym widoku zapisuje się w dzienniku (**gracze z pełnymi danymi**). Dwuliterowy kod kraju pokazuje w podpowiedzi nazwę kraju po polsku albo po angielsku, a listy krajów w filtrach podają nazwy.

## Aktualizacja z 7.9.0 do 7.10.0

Zmieniają się strona, instalator i monitor serwera. Biblioteka, `main.pas`, proces rotacji map i ustawienia gry zostają jak w 7.9.0 (konsola nadal pokazuje `[ZitroStats] 7.9.0 started`).

1. Nadaj uprawnienia strony kontem właściciela bazy (`install.py grants` albo `install.py database --db-setup existing --role web`). `tools/antifake-site.sql` zakłada w bazie strony zbiór publiczny AntiFake (`zs_afpub_*`, pusty, dopóki nie napełni go proces w tle AntiFake), a konto strony dostaje do niego `SELECT`; ponowne uruchomienie niczego nie zmienia.
2. Wymień pliki strony. Bez AntiFake nic więcej się nie zmienia: grupa **AntiFake** panelu mówi, że AntiFake nie jest podłączony.
3. Aby podłączyć AntiFake Extended (gry na `[MySQL] Engine = mysql`, jedna wspólna baza), wykonaj kroki z [AntiFake w panelu administratora](#antifake-w-panelu-administratora): tabele i trzy konta (`install.py antifake`), plik panelu i `antifake_file` w `config.php`, plik procesu w tle i jego usługa. Zainstaluj 7.10.0 przed AntiFake 2.2.0: panel czyta 2.1.1 i 2.2.0 tak samo, a gdy AntiFake 2.2.0 wystartuje na grach, uruchom `install.py antifake` (albo SQL z `install.py antifake-grants`) jeszcze raz – konta dostaną wtedy prawa do tabel, które dodaje 2.2.0 (`af_web_*`).
4. `tools/server_monitor.py`, tam gdzie działa, ostrzega także, gdy indeks AntiFake stoi dłużej niż 10 minut i gdy archiwum wizyt jest wstrzymane; wymień plik, jednostka zostaje.

**Co się zmienia.** Panel administratora dostaje grupę **AntiFake**: przegląd; graczy z wyszukiwaniem po nazwie, dawnej nazwie, podobnej nazwie, Steamie, komputerze, adresie albo numerze konta; kartę konta (nazwy, konta Steam, komputery i adresy z datami, wizyty, kalendarz dni gry i konta z nim powiązane); multikonta (pary ze wspólnym komputerem, kontem Steam albo adresem, to, jak układają się ich czasy gry i dni, kandydaci według miejsca); aktywność (ostatnie wizyty, odwiedzający, dni, lokalizacje) i system (połączenie, indeks, archiwum, przełączniki, dziennik). Konto ma numer, który pokazuje gra (`/statusa`). Adresy, komputery i konta Steam są zamaskowane, dopóki administrator nie poprosi o pełny widok ponownym hasłem, a każdy taki wgląd, każde szukanie po wartości i każda zmiana przełącznika trafia do dziennika, którego panel nie może zmienić. Proces w tle prowadzi indeks danych AntiFake, kopię każdej wizyty przez 12 miesięcy (AntiFake trzyma 200 najnowszych) i dni aktywności przez 400 dni. Publiczna strona **Polityka prywatności** (`?p=privacy`, odnośnik w stopce) mówi graczom, co jest przechowywane, po co, jak długo i do kogo pisać; lista **Ostatnio odwiedzający** pozostaje wyłączona, dopóki administrator nie włączy jej w **System AntiFake → Dla graczy**, i pomija graczy, którzy ukrywają swoją aktywność. Zmiana ustawień AntiFake i rozstrzyganie par z panelu przyjdą w kolejnej wersji.

## Aktualizacja z 7.8.1 do 7.9.0

Zmieniają się biblioteka, `main.pas` i strona. Proces rotacji map, baza danych i ustawienia gry zostają jak w 7.8.1.

1. Wymień pliki strony. Nie ma nowych uprawnień do nadania.
2. Zatrzymaj każdą grę, uruchom `upgrade-game` (albo ręcznie wymień `zitrostats_dll.dll` / `zitrostats_dll.so` i `main.pas` i usuń `main.psb`) i uruchom ją ponownie; konsola pokaże `[ZitroStats] 7.9.0 started`. Gra z biblioteką 7.8.1 działa z nową stroną.

**Co się zmienia.** Na serwerze Climb, który nie liczy walki (`[Climb] CountCombatStats = 0`), polecenia rankingu punktów pokazują ranking wspinaczki: `!toppoints`, `!topp`, `!topi`, `!topid`, `!topme`, `!topo` i `!zs_search` punkty i miejsca PURE z `!climbtop`; `!rank`, `!status` i powitanie zawsze miejsce PURE, a obok miejsce w trybie mapy, gdy je ma; `!topday`, `!topweek` i `!topmonth` wspinaczy dnia, tygodnia i miesiąca. Polecenia walki i rankingu umiejętności mówią, że serwer liczy wspinaczkę, `/bal`, `/mix` i `/swap` nikogo tam nie przenoszą, a `/move` przenosi gracza tylko do widzów albo do drużyny wspinaczy. Równe punkty wspinaczki są wszędzie ułożone jak na stronie (najpierw więcej rekordów PURE, potem starsze konto, z miejscami 1, 2, 3), a lista wspinaczy na stronie układa je tak samo. `!activity` liczy czas gry także na serwerze Climb, a karta `!climb` liczy mapy, rekordy i miejsca w top 3 jak profil na stronie. Odpowiedzi są jaśniejsze na każdym serwerze: `!topseason` z numerem trwającego sezonu go pokazuje, strona poniżej 1 to pierwsza strona, `!matchup` i `!matrix` pokazują pojedynki broni z tą samą bronią, `?` i `~` przy czasie mają objaśnienie, `!topmapsby pure desc` działa jak `puredesc`, a `!race` i `!trail` bez powtórki rekordu odpowiadają jedną linią. Na stronie czas po chwili pokazuje w dymku swoje sekundy (5:00.322 to 300.322 s; wyłącza to **Panel → Funkcje strony → Czasy**), profil gracza wymienia dziesięć najczęściej używanych nicków, a wszystkie na osobnej stronie (z sortowaniem, po 25 na stronę), a profil na serwerze Climb pokazuje czas gry, pierwszą i ostatnią wizytę, nicki i osiągnięcia jak na serwerze bez Climba.

## Aktualizacja z 7.8.0 do 7.8.1

Zmieniają się biblioteka, `main.pas` i strona. Proces rotacji map, baza danych i ustawienia gry zostają jak w 7.8.0.

1. Wymień pliki strony. Nie ma nowych uprawnień do nadania.
2. Zatrzymaj każdą grę, uruchom `upgrade-game` (albo ręcznie wymień `zitrostats_dll.dll` / `zitrostats_dll.so` i `main.pas` i usuń `main.psb`) i uruchom ją ponownie; konsola pokaże `[ZitroStats] 7.8.1 started`. Gra z biblioteką 7.8.0 działa z nową stroną, ale demo runu z Climba trafia na stronę dopiero przy cogodzinnym pełnym przebiegu lustra SQL.

**Co się zmienia.** Demo runu z Climba, wycięte z demka serwera po zmianie mapy, trafia na stronę zaraz po zapisaniu (w ciągu kilku sekund), a nie dopiero przy następnym cogodzinnym pełnym przebiegu lustra SQL. Sprawdzanie oczekującego runu (**Admin** → run i karta moderatora runów) ostrzega, dopóki demo serwera nie dotarło na stronę (do tego czasu replay nie pokazuje granatów, apteczek, skrzynek z granatami ani ruchu flag), oraz gdy serwer nie nagrywał; ostrzeżenie znika samo, gdy odtwarzacz wczyta demo.

## Aktualizacja z 7.7.0 do 7.8.0

Zmieniają się biblioteka, `main.pas`, strona i proces rotacji map; ustawienia gry działają bez zmian.

1. Nadaj uprawnienia strony jako właściciel bazy (`install.py grants` albo `install.py database --db-setup existing --role web`). `tools/community.sql` dodaje liniom czatu strony znacznik linii, które zostają na stronie, i miejsce na trzy linie w grze (`zs_web_chat_lines`), a członkom wybór powiadomień i miejsce na dźwięk każdego rodzaju (`zs_web_members`); ponowne uruchomienie niczego nie zmienia.
2. Wymień pliki strony i `tools/map_rotation.py` każdego procesu rotacji, potem uruchom te procesy ponownie.
3. Zatrzymaj każdą grę, uruchom `upgrade-game` (albo ręcznie wymień `zitrostats_dll.dll` / `zitrostats_dll.so` i `main.pas` i usuń `main.psb`) i uruchom ją ponownie; konsola pokaże `[ZitroStats] 7.8.0 started`. Gra z biblioteką 7.7.0 działa z nową stroną dalej: wiadomość ze strony mówi jako jedną linię, nie odpowiada na przycisk e-maila weryfikacyjnego (strona pisze, że serwer gry nie odpowiedział, i podaje `/verifyemail`) i nie eksportuje liczników stojących za średnimi sieci.

**Co się zmienia.** Pod czatem na żywo na stronie **Serwer** członek wybiera przy każdej wiadomości, czy trafia ona też do gry, czy zostaje na stronie; wiadomość zajmuje w grze najwyżej trzy linie, dzielone na słowach już podczas pisania i ponownie przez stronę, limity przeciw zalewowi liczą jej linie, a strona pisze, gdy gra ją powiedziała. **Moderacja → Czat** usuwa linię, która została na stronie. Gdy adres strony jest ustawiony w **Panel → Poczta**, a serwer ma wymianę rotacji, e-mail `/setemail` ma przycisk, który potwierdza adres na stronie (jeszcze jedno kliknięcie tam; pięć błędnych kodów blokuje przycisk, nigdy kod). Członkowie dowiadują się też o ocenach swoich map, runów, list i gry (nigdy o tym, kto ocenił), o swoich mapach i listach w czyichś ulubionych, o swoich mapach na publicznych listach, o swoich paczkach map usuniętych jako duplikaty albo po nieudanym sprawdzeniu, o mapach ze swoich paczek, które weszły do rotacji albo z niej wypadły, a na życzenie o każdej nowej mapie w rotacji. **Konto gracza → Powiadomienia i e-mail** wybiera, które powiadomienia przychodzą (te od moderacji zawsze), **Konto gracza → Dźwięki** daje każdemu rodzajowi własny dźwięk (**Panel → Dźwięki** ustawia domyślne), a powiadomienia e-mailem mają rodzaj **Oceny i ulubione Twoich rzeczy** (strona, która zapisała rodzaje w **Panel → Poczta**, włącza go tam). Karty profili z gry w **Koncie** mają jedną wysokość (karta Climb pokazuje też dotarcia do mety i próby). Do tego otwarte punkty audytu: potwierdzenie dotarcia wiadomości ze strony, średnie sieci ważone licznikami z gry, pole wyszukiwania w nagłówku między 992 a 1056 px i przeglądarki bez `:has()`.

## Aktualizacja z 7.6.1 do 7.7.0

Zmieniają się biblioteka, `main.pas`, strona, instalator i narzędzia, a także proces rotacji map (zapisuje w logu odrzuconą linię czatu ze strony; uruchom go ponownie z nowym plikiem). Ustawienia gry działają bez zmian.

1. Nadaj uprawnienia strony jako właściciel bazy (`install.py grants` albo `install.py database --db-setup existing --role web`). Tworzą tabele e-maili (`tools/mail.sql`: kolejkę `zs_web_mail`, wybory członków `zs_web_mail_prefs` i zweryfikowane adresy kont z gry `zs_mail_contacts`) i dają stronie prawa do nich; ponowne uruchomienie niczego nie zmienia.
2. Wymień pliki strony.
3. Uruchom robota poczty jako użytkownik PHP strony. Na Linuxie skopiuj `tools/zitrostats-mail.service` do `/etc/systemd/system/`, ustaw w nim użytkownika i ścieżki (`install.py web --mail-worker` robi to dla nowej strony), potem `systemctl daemon-reload && systemctl enable --now zitrostats-mail`; bez systemd uruchamiaj `php tools/mail-worker.php --once` co minutę (Harmonogram zadań, cron). W **Panel → Poczta** ustaw nadawcę (adres Twojej domeny z SPF, DKIM i DMARC), sposób wysyłki (`mail()` PHP przez serwer pocztowy maszyny albo serwer SMTP, którego hasło wpisuje się tylko do `config.php`: `'mail' => ['smtp_pass' => '...']`) i wyślij e-mail testowy.
4. Zatrzymaj każdą grę, uruchom `upgrade-game` (albo ręcznie wymień `zitrostats_dll.dll` / `zitrostats_dll.so` i `main.pas` i usuń `main.psb`) i uruchom ją ponownie; konsola pokaże `[ZitroStats] 7.7.0 started`, a biblioteka starsza niż `main.pas` zostanie tam wskazana.
5. Aby e-maile gry wysyłała strona, ustaw `Method = website` w jej `[Mail]` (`Enabled = 1`); `FromAddress` i linie SMTP nie są wtedy używane. `[Mail]` bez linii `Method` oznacza teraz `website`, chyba że podaje własny `SmtpUrl` albo `SmtpUser` (starsza konfiguracja curl zostaje przy curl). `Method = website` wymaga bazy strony dla gry (`[MySQL] Engine = mirror` albo `mysql` z `WebsiteTables = 1`); bez niej konsola mówi o tym przy starcie, a e-mail zostaje wyłączony.

**Co się zmienia.** E-maile gry wysyła strona, w swoim języku, jako HTML z częścią tekstową: kody `/setemail` i `/forgotpass` (nigdy po wygaśnięciu w kolejce) oraz powiadomienia o bezpieczeństwie na zweryfikowany adres konta z gry, gdy jego hasło zostanie zmienione, zresetowane, ustawione przez administrację lub usunięte albo gdy zmieni się adres (`[Mail] SecurityNotices`, domyślnie włączone; stary adres dostaje informację o nowym, ukrytym). Członkowie wybierają w **Konto gracza → Powiadomienia i e-mail**, które powiadomienia mają też przychodzić e-mailem (do czasu wyboru nic), każdy taki e-mail ma wypisanie jednym kliknięciem, a **Panel → Poczta** ustawia nadawcę, sposób wysyłki, oferowane rodzaje i limity, wysyła e-mail testowy i pokazuje dziennik z ukrytymi adresami. Profile z gry w **Koncie** pokazują na serwerach walk ranking (Glicko, MMR), K/D, celność i czas gry, a na Climb osobno mapy i rekordy. Mapa na żywo serwera pokazuje po kliknięciu tylko czat (mapa ukryta). W **Panel → Dane serwera → Resety** karta jednego gracza pokazuje przed wyszukaniem liczbę kont, aktywnych i ostatnio widzianych graczy, a karta map, co czyści jej reset. Notatka moderacji o seriach jednakowych ocen prowadzi admina do ich progów w **Panel → Społeczność**. Instalator kopiuje dźwięki powiadomień, rezerwuje w bazie ServerID dla jednej instalacji (druga instalacja z tym samym ServerID zostanie odrzucona), instaluje serwer `mixed` jako Climb z liczeniem walk, zapisuje `[Mail] Method = website` dla gry z bazą i uzupełnia jednostkę robota poczty (`--mail-worker`). Razem z nimi przychodzą poprawki z zewnętrznego audytu: resety i scalenia, kolejka zdarzeń pod obciążeniem, limity i prywatność strony, uszkodzone dema w odtwarzaczu, monitor serwera i webhook rekordów.

## Aktualizacja z 7.6.0 do 7.6.1

Zmienia się tylko strona. Biblioteka, `main.pas`, proces rotacji map, baza danych i ustawienia gry zostają jak w 7.6.0 (konsola dalej pokazuje `[ZitroStats] 7.6.0 started`).

1. Wymień pliki strony. Nie ma nowych uprawnień do nadania.

**Co się zmienia.** Karty moderacji to boczne menu w grupach, jak w panelu admina. **Panel → Dźwięki** pokazuje bibliotekę jako małe kafelki, które odtwarzają swój dźwięk, przyjmuje plik upuszczony na pole wgrywania (wgrany bez nazwy dostaje nazwę pliku) i ustala limity wgrywania: największy plik, najdłuższy dźwięk, liczbę własnych dźwięków i ich łączny rozmiar (domyślnie 512 KB, 15 s, 40 i 20 MB; plik ograniczają też `upload_max_filesize` i `post_max_size` PHP). Rozbudzenie przed dźwiękiem to już tylko cisza; członek, który wybrał cichy szum z 7.6.0, dostaje ciszę. Karty wszystkich graczy i statystyk serwera w **Panel → Dane serwera → Resety** pokazują, co reset wyczyści, i ostatnią taką operację. Listy ulubionych i ocenionych map w profilu sortują się kliknięciem w nagłówek (także według średniej wszystkich), tak samo podium, porównanie map Climb i pozostałe tabele profilu.

## Aktualizacja z 7.5.4 do 7.6.0

Zmieniają się strona, biblioteka i `main.pas`. Proces rotacji map zostaje jak w 7.5.4.

1. Nadaj uprawnienia strony jako właściciel bazy (`install.py grants` albo `install.py database --db-setup existing --role web`). Tworzą one tabele komentarzy i ich głosów, rozmów, ich wiadomości i znaczników „pisze…”, znajomych, blokad oraz zgłoszeń komentarzy i wiadomości, a także profile gry każdego członka (gra czyta je, by powiadomić gracza o nowych wiadomościach), a do `zs_web_members` dodają wybory członka (kto może do niego pisać i zapraszać go do znajomych, o jakich komentarzach dostaje powiadomienia, czy gra mówi mu o nowych wiadomościach, jego dźwięki), wyciszenia komentarzy i wiadomości oraz dzień pierwszej aktywności (`tools/community.sql`; ponowne uruchomienie niczego nie zmienia).
2. Wymień pliki strony, razem z nowymi folderami `assets/emoji` i `assets/sounds`.
3. Zatrzymaj każdą grę, uruchom `upgrade-game` (albo ręcznie wymień `zitrostats_dll.dll` / `zitrostats_dll.so` i `main.pas` oraz usuń `main.psb`) i uruchom ją ponownie; konsola pokaże `[ZitroStats] 7.6.0 started`.
4. Podaj każdej grze adres strony: `WebsiteUrl` w `[Messages]` pliku `settings.ini` (albo w **Panel → Ustawienia gry**), np. `https://stats.example.com`, najwyżej 80 znaków. Bez niego powitanie strony się nie pokazuje, a powiadomienia o wiadomościach nie podają adresu.
5. Przejrzyj nowe grupy w **Panel → Społeczność** (Edytor, Komentarze, Wiadomości, Znajomi, Zgłoszenia treści) oraz **Panel → Dźwięki**. Wszystko jest włączone od początku; do gracza piszą tylko znajomi, dopóki sam nie wybierze inaczej, a dźwięki słyszy dopiero po ich włączeniu.

**Co się zmienia.** W grze gracz dowiaduje się o nowych wiadomościach na stronie, od kogo są i gdzie je przeczytać, po powitaniu i gdy przyjdzie nowa (`[Messages] MessageNotices`; każdy gracz może to wyłączyć w **Prywatności** na stronie), a `!checkmessages` (`!newmessages`) pyta w dowolnej chwili; nowy wiersz wita wchodzącego gracza adresem strony (`[Messages] SiteWelcome`, `SiteWelcomeText`). Każdy członek wybiera dźwięki wiadomości i powiadomień w **Konto gracza → Dźwięki**, a **Panel → Dźwięki** wgrywa kolejne i ustala domyślne. Muzyka pod powtórką ma przycisk wyciszenia. Zalogowani gracze komentują runy i mapy w wątkach z odpowiedziami, głosami i wzmiankami; piszą prywatne wiadomości (**Konto gracza → Wiadomości**, koperta w nagłówku liczy nieprzeczytane); zapraszają do znajomych i blokują graczy (**Konto gracza → Znajomi** oraz przyciski obok nazwy na profilu gracza); zgłaszają komentarze i wiadomości. Komentarze i wiadomości przyjmują BBCode albo Markdown, z podglądem i emoji, bez załączników. Moderacja dostaje karty **Zgłoszenia treści** i **Komentarze**, a gracz widzi swoje blokady, wyciszenia i ostrzeżenia w **Konto gracza → Stan konta**. Gdy łączą się dwa konta jednej osoby, jej komentarze, znajomi, blokady, rozmowy i zgłoszenia przechodzą na nowe konto. Szczegóły opisuje [website/README.md](website/README.md#comments-messages-friends-and-reports).

## Aktualizacja z 7.5.3 do 7.5.4

Zmieniają się biblioteka, `main.pas`, strona i proces rotacji map. Baza danych i ustawienia gry zostają jak w 7.5.3.

1. Wymień pliki strony.
2. Skopiuj razem `tools/map_rotation.py`, `tools/map_assets.py` i `tools/map_share.py` do katalogu programu procesów rotacji, a potem uruchom ponownie każdy z nich (np. `systemctl restart zitrostats-rotation-climb`).
3. Zatrzymaj każdą grę, uruchom `upgrade-game` (albo ręcznie wymień `zitrostats_dll.dll` / `zitrostats_dll.so` i `main.pas` oraz usuń `main.psb`) i uruchom ją ponownie; konsola pokaże `[ZitroStats] 7.5.4 started`.

**Co się zmienia.** `!resflag` odstawia każdą flagę, której nikt nie niesie, także taką, która stoi w bazie, ale wybuch albo upadek trochę ją przesunął, a nowa flaga zajmuje slot obiektu starej, tak jak przy zwykłym powrocie flagi w grze (7.5.3 odmawiał dla flagi w bazie i dla flagi z wolnym slotem obiektu poniżej). Na listach runów znacznik **Rekord** zostaje przy obecnym rekordzie; run, który ustanowił rekord, a później został pobity, ma znacznik **Dawny rekord**. Odtwarzacz runów i dem, strona mapy i mapa na żywo pokazują pogodę mapy, która ją ma (deszcz, burzę piaskową albo śnieg), tak jak rysuje ją gra, na całym widoku przy każdym ruchu kamery; przycisk **Pogoda** odtwarzacza ją wyłącza, a przeglądarka pamięta wybór.

**Wspólne pliki map.** Serwer wiodący (najniższe ID) trzyma teraz każdy plik map wspólnych serwerów: plik, który ma tylko inny wspólny serwer, trafia do folderów wiodącego jako hard link (bez drugiej kopii na dysku), więc kopia folderów `maps`, `textures` (z `textures/edges`) i `scenery-gfx` wiodącego to kopia wszystkich. Łączenie działa samo, do minuty po pojawieniu się albo zniknięciu pliku na wspólnym serwerze, a także po ustawieniu serwera jako wspólnego: jego pliki, które wiodący ma z tą samą treścią, stają się dowiązaniami, a resztę przejmuje wiodący.

- Plik usunięty na innym serwerze zostaje na wiodącym. Plik usunięty na wiodącym wraca, dopóki ma go inny wspólny serwer: aby usunąć mapę wszędzie, usuń ją najpierw na pozostałych serwerach, a na wiodącym na końcu.
- Plik o tej samej nazwie i innej treści zostaje na każdym serwerze bez zmian; karta go liczy. Nazwa, którą wiodący ma zapisaną innymi literami (`Map.pms` obok `map.pms`), jest pomijana.
- Wiodący przejmuje plik, gdy ten nie zmienia się od dwóch minut (trwające wgrywanie poczeka).
- **Zatrzymaj** na karcie wstrzymuje automatyczne łączenie do kolejnego naciśnięcia **Połącz pliki**.

## Aktualizacja z 7.5.2 do 7.5.3

Zmieniają się biblioteka, `main.pas` i strona; proces rotacji map zostaje jak w 7.5.2. Ustawienia gry działają dalej: nowy klucz `[MapVote] FlagResetCommand` ma wartość domyślną (1), opisaną w `settings.example.ini`.

1. Nadaj uprawnienia strony jako właściciel bazy (`install.py grants` albo `install.py database --db-setup existing --role web`). Dodają one do `zs_web_members` kolumny wyciszeń czatu i tworzą `zs_web_chat_lines`, wiadomości wysłane ze strony, które widzi moderacja (`tools/community.sql`).
2. Wymień pliki strony.
3. Zatrzymaj każdą grę, uruchom `upgrade-game` (albo ręcznie wymień `zitrostats_dll.dll` / `zitrostats_dll.so` i `main.pas` oraz usuń `main.psb`) i uruchom ją ponownie; konsola pokaże `[ZitroStats] 7.5.3 started`.

**Co się zmienia.** `!resflag` uruchamia głosowanie na czacie, które odstawia do baz flagi, których nikt nie niesie (Capture the Flag i Infiltration), na zasadach głosowania na mapę. Przy `ShuffleMapList = 1` lista map jest ponownie tasowana po zmianie rotacji ze strony. **Panel → Dane serwera** scala dwa konta serwera (jak `/zs_merge`), a na stronie konta, po zalogowaniu przez Steam, konto komputera można przenieść do profilu Steam, podając jego hasło z gry; obie operacje wymagają biblioteki 7.5.3 (starsza je odrzuca). Moderacja wycisza konta na czacie strony, a panel administratora ma własny przycisk **Wyloguj**.

## Aktualizacja z 7.5.1 do 7.5.2

Zmieniają się strona i proces rotacji map. Biblioteka, `main.pas`, baza i ustawienia gry zostają jak w 7.5.0 (konsola dalej pokazuje `[ZitroStats] 7.5.0 started`).

1. Wymień pliki strony.
2. Skopiuj razem `tools/map_rotation.py`, `tools/map_assets.py` i nowy `tools/map_share.py` do katalogu programu workerów, potem uruchom ponownie każdy worker (np. `systemctl restart zitrostats-rotation-climb`).

**Wspólne pliki map.** Serwery na jednej maszynie często mają te same mapy. W **Panel → Serwery** kolumna **Pliki map** ustawia pliki serwera jako *Własne* albo *Wspólne*; wybór pojawia się, gdy worker serwera działa w wersji 7.5.2. Wspólne serwery trzymają każdy identyczny plik raz: plik o tej samej ścieżce i tej samej treści staje się hard linkiem do pliku serwera wiodącego (najniższe ID). Na karcie pod listą **Sprawdź** liczy identyczne pliki i miejsce, które by zwolniły, i niczego nie zmienia; **Połącz pliki** je łączy. Każdy worker podmienia tylko pliki własnej gry. Mapa, którą wspólny serwer zainstaluje później z paczki, od razu staje się linkiem, gdy inny wspólny serwer ma już ten sam plik.

- Wymagania: gry na jednym systemie plików, workery jako jeden użytkownik i bez `ReadWritePaths`, `ProtectHome` ani `BindPaths` w jednostkach (tworzą osobne montowania, przez które hard link nie przejdzie), katalogi wymiany nazwane numerem ServerID jak w [instrukcji maplisty](INSTALL.md#map-rotation-and-map-packages). Sprawdzenie czyta raz każdy plik map.
- Połączony plik to jeden plik. W tych folderach nigdy nie nadpisuj pliku mapy w miejscu (np. `cp` na istniejący plik): wgraj go pod nową nazwą i zmień nazwę. Panel, worker i paczki zawsze zapisują nowy plik i zmieniają jego nazwę, więc mapa zmieniona albo usunięta na jednym serwerze zostaje bez zmian na drugim.
- Po połączeniu każdy połączony serwer raz przebuduje paczkę rotacji i archiwum **Wszystkich map**.

## Aktualizacja z 7.5.0 do 7.5.1

Zmienia się tylko strona. Biblioteka, `main.pas`, proces rotacji map i ustawienia gry zostają jak w 7.5.0 (konsola dalej pokazuje `[ZitroStats] 7.5.0 started`).

1. Nadaj uprawnienia strony jako właściciel bazy (`install.py grants` albo `install.py database --db-setup existing --role web`). Tworzą tabelę `zs_web_profile_links`: konta z gry, które członkowie łączą ze swoimi kontami strony (`tools/community.sql`).
2. Wymień pliki strony.

Członek zalogowany przez Steam widzi profile grane przez ten Steam. Profil grany bez Steam należy do konta z gry swojego komputera: w **Konto gracza → Profil → Przenieś tu konto bez Steam** członek podaje nazwę jednego z jego profili i hasło ustawione w grze przez `/register`, a wszystkie profile tego konta dołączają do jego konta (statystyki, obserwowani, oceny, prywatność). Samo to hasło przestaje wtedy logować; **Odłącz** to cofa. **Panel → Serwery** ustawia, kto wysyła mapy na każdy serwer, który ma folder rotacji; limity zostają w **Panel → Maplista**.

## Aktualizacja z 7.4.0 do 7.5.0

Zmieniają się strona i biblioteka. `main.pas` zmienia tylko numer wydania w linii startu (API 29 jak dotąd), proces rotacji map zostaje bez zmian, a ustawienia gry działają dalej: każdy nowy klucz ma wartość domyślną, opisaną w `settings.example.ini`.

1. Najpierw nadaj uprawnienia strony jako właściciel bazy (`install.py grants` albo `install.py database --db-setup existing --role web`). Tworzą one tabele list map, ukrytych części profilu, paczek wysłanych przez członków, obserwowanych graczy, ocen list i graczy, głosów na trudność i autorów map, pozwalają graczom prosić o usunięcie mapy z rotacji (`tools/community.sql`; ponowne uruchomienie niczego nie zmienia) i dają kontu strony prawa do nich.
2. Wymień pliki strony.
3. Raz odczytaj autorów map z paczek zatwierdzonych do tej pory: w folderze strony uruchom `php tools/upload-credits.php` jako użytkownik strony (np. `sudo -u www-data php tools/upload-credits.php`), nigdy jako root. Wypisze, ilu mapom przypisał autora; strona robi to sama mniej więcej co godzinę, więc ten krok tylko pokazuje nazwy od razu.
4. Zatrzymaj każdą grę, uruchom `upgrade-game` (ręcznie: wymień `zitrostats_dll.dll` / `zitrostats_dll.so` i `main.pas`, usuń `main.psb`) i uruchom ją ponownie. Konsola pokaże `[ZitroStats] 7.5.0 started`. Pierwszy start tworzy tabelę `zs_settings_requests` i kolumny `backups` oraz `settings` w `zs_server`. Po tym starcie nadaj uprawnienia strony jeszcze raz, żeby strona mogła wysyłać zmiany ustawień (do tego czasu **Panel → Ustawienia gry** pokazuje brak tabeli).
5. Gra czyta publiczne listy map ze strony (`!lists`, `!list <numer>`, `!randomlist <numer>`). Konto gry utworzone przez instalator czyta całą bazę. Przy własnych uprawnieniach daj mu `SELECT` na `zs_web_lists`, `zs_web_list_items` i `zs_web_members` (sprawdź przez `SHOW GRANTS`).

Serwer gry z biblioteką 7.4.0 działa dalej z nową stroną. Nowe operacje z **Panel → Dane serwera** odrzuca przy najbliższej kopii (strona mówi, że serwer ma starszy ZitroStats), a statystyki jednej mapy albo wszystkich map resetuje jak dotąd – także reset wysłany, gdy był wyłączony: strona po godzinie pokazuje taką prośbę jako wygasłą, ale biblioteka 7.4.0 nie zna wygasania. **Panel → Ustawienia gry** jest pusta, dopóki serwer nie wyśle swoich ustawień.

**Kopie wygasają.** Kopie zrobione przez `/zs_backup`, przed operacjami admina i ze strony, kopie `settings.ini` sprzed zmiany ze strony oraz powtórki usunięte przez operację znikają po `[Database] BackupDays` dniach (domyślnie 30, 0 = nigdy). 5 najnowszych kopii zostaje zawsze, a automatyczne dalej podlegają `AutoBackupDays` i `BackupKeep`. Już pierwszy start 7.5.0 usuwa starsze kopie: jeśli mają zostać, przed aktualizacją ustaw `BackupDays = 0` albo przenieś je w inne miejsce.

**Dane serwera i ustawienia gry.** **Panel → Dane serwera** resetuje jednego gracza (także ze strony gracza), wszystkie mapy, wszystkich graczy albo sumy serwera, usuwa nieaktywne konta, usuwa archiwa sezonów albo numeruje je od 1 (puste po czyszczeniu znikają), kończy bieżący sezon oraz robi i przywraca kopie. **Panel → Ustawienia gry** zmienia te ustawienia `settings.ini`, które strona może zmieniać, po przejrzeniu zmian. Serwer gry zachowuje stary plik i wczytuje nowy jak `/zs_reload`. Obie zakładki pytają ponownie o hasło admina (szczegóły w [website/README.md](website/README.md)).

**Climb.** `[Climb] RankedMaps = all` (domyślnie) daje punkty na każdej mapie poza zepsutymi. `marked` daje je tylko na mapach oznaczonych przez admina (**Panel → Mapy climb**, strona mapy, `/climb_ranked`), a `!rankedmaps` i `!randomranked` je wypisują i głosują na jedną z nich. Bieg liczy się jako próba według `AttemptMinSeconds`, `AttemptMinDistance` i `AttemptsPerMinute`, więc wielokrotne wciskanie R nie zawyża już trudności mapy. Liczniki sprzed 7.5.0 zostają, dopóki statystyki mapy (albo gracza) nie zostaną zresetowane, a reset mapy usuwa też rekordy graczy z samymi próbami na niej (bez czasu i bez zapisanego biegu).

**Listy map i profile.** Zalogowani gracze tworzą publiczne lub prywatne listy map, dodają listy innych do ulubionych i pobierają listę jako ZIP. Ustawienia są w **Panel → Społeczność → Listy map**. W prywatności konta członek wybiera, które części publicznego profilu widzą inni (domyślnie wszystkie), a profil pokazuje paczki map wysłane przez członka.

**Społeczność.** Zalogowani gracze obserwują innych graczy i dostają powiadomienia o ich rekordach, nowych mapach i postępach, oceniają grę graczy, którzy na to pozwalają, i oceniają publiczne listy. Na serwerach climb głosują na trudność map, a na serwerach z rotacją proszą o usunięcie mapy z rotacji. Strony runów mówią, kto zdecydował o runie, a mapy z zatwierdzonych paczek, kto je wysłał. Ustawienia są w **Panel → Społeczność**, opis w [website/README.md](website/README.md#following-ratings-and-difficulty).

## Aktualizacja z 7.3.0 do 7.4.0

Zmieniają się strona, proces rotacji map i biblioteka. `main.pas` podaje tylko nowe wydanie w wierszu startowym (API 29 bez zmian), a ustawienia gry zostają takie same. Najpierw, jako właściciel bazy, nadaj uprawnienia strony (`install.py grants` jak w [Prepare SQL manually](INSTALL.md#prepare-sql-manually) albo `install.py database --db-setup existing --role web`): tworzą tabelę zgłoszeń map z `tools/security.sql` i dają do niej prawa kontu strony. Do tego czasu strony map nie pokazują formularza zgłoszenia. Wymień pliki strony, a w każdym procesie rotacji razem `tools/map_rotation.py` i `tools/map_assets.py`, i uruchom te procesy ponownie. Potem zatrzymaj każdą grę, uruchom `install.py upgrade-game` (ręcznie wymień `zitrostats_dll.dll` albo `zitrostats_dll.so` oraz `main.pas` i usuń `main.psb`) i uruchom grę ponownie; konsola pokaże `[ZitroStats] 7.4.0 started`. Nowa biblioteka przyjmuje resety statystyk map wysyłane ze strony, na każdym serwerze, z modułem climb i bez niego. W sieci, w której nie było serwera Climb, jej pierwszy start tworzy `zs_climb_decisions`; po tym starcie nadaj uprawnienia strony jeszcze raz, aby strona mogła wysyłać resety (do tego czasu nie pokazuje przycisków resetu). Serwer gry z biblioteką 7.3.0 działa z nową stroną dalej; wysłany do niego reset czeka, a strona mówi o tym po dziesięciu minutach.

**Zgłoszenia map.** Każda strona mapy ma formularz zgłoszenia: kategorię (duplikat, uszkodzona mapa, niedozwolone treści i inne) oraz wymagany opis własnymi słowami. Kto może zgłaszać, ustawia jedno pole dla runów i map, u góry **Panel → Zgłoszenia**. Zgłoszenia od niezalogowanych gości wymagają dostawcy CAPTCHA w **Panel → Ochrona logowania**; zalewowi zapobiegają też własny kod z obrazka, ukryte pole, limity na konto i sieć oraz blokady nadawców w **Panel → Zgłoszenia**. Zgłoszenia czekają w zakładce **Mapy** w **Panel → Zgłoszenia**, która na serwerach bez modułu climb stoi w grupie map.

**Paczki map.** Przegląd wysłanej paczki daje każdej mapie osobną decyzję: do maplisty, na serwer bez maplisty albo odrzucona, a to samo zatwierdzenie może zainstalować wybrane mapy na innych serwerach z wymianą rotacji. Zanim mapa zostanie zapisana, proces rotacji usuwa z jej PMS wpisy scenerii, których nie używa żaden obiekt (pozostałe obiekty zachowują swoje), a pliki paczki, których nie używa żadna wybrana mapa, zostają pominięte.

**Statystyki map.** Admin resetuje statystyki jednej mapy przyciskiem **Resetuj statystyki** w nagłówku jej strony, a wszystkich map serwera w **Panel → Dane serwera → Resety** po wpisaniu `RESET`. Serwer gry najpierw zapisuje kopię zapasową bazy (w grze przywracają ją `/zs_backups` i `/zs_restore`), potem zeruje to, co `/resetmapstats` i `/resetallmapsstats`: liczniki, rekordy i mapy ciepła map oraz statystyki graczy na nich. Ogólne statystyki graczy, czasy i przejścia climb oraz oceny zostają. Statystyki mapy idą za jej nazwą: mapa podmieniona na nową wersję pod tą samą nazwą kontynuuje swoje liczby i ranking Climb, a każdy run zachowuje trasę, na której powstał (`route_id`: geometria i checkpointy mapy), i jego strona porównuje go z rekordem tej trasy. Zresetuj mapę, gdy jej nowa wersja ma zacząć od zera.

## Aktualizacja z 7.2.0 do 7.3.0

Zmieniają się strona, proces rotacji map i biblioteka. `main.pas` podaje tylko nowe wydanie w wierszu startowym (API 29 bez zmian), a ustawienia gry i baza zostają takie same. Wymień pliki strony, a w każdym procesie rotacji `tools/map_rotation.py`, i uruchom te procesy ponownie. Nowa biblioteka jest potrzebna tylko do czatu ze strony: zatrzymaj grę, uruchom `install.py upgrade-game` (wymienia bibliotekę i `main.pas`; ręcznie wymień `zitrostats_dll.dll` albo `zitrostats_dll.so` oraz `main.pas` i usuń `main.psb`) i uruchom grę ponownie. Konsola pokaże wtedy `[ZitroStats] 7.3.0 started`. Serwer gry z biblioteką 7.2.0 działa z nową stroną dalej, tylko nie pokazuje wiadomości napisanych na stronie.

**Panel → Funkcje strony → Czat strony** pozwala zalogowanym graczom pisać na czacie gry ze strony **Serwer** (domyślnie wyłączony). Działa na serwerach, które publikują czat na żywo (`[MySQL] WebLiveChat = 1`) i mają wymianę rotacji (`rotation_dirs` w `config.php` i działający `tools/map_rotation.py`); karta pokazuje te serwery i ustawia limity przeciw zalewowi wiadomości oraz szerokość linii w grze (wiadomość zajmuje najwyżej trzy linie; członek może też pisać tylko na stronę). Rejestr serwerów w **Panel → Serwery** i `install.py --mode` znają wszystkie tryby gry Soldat (`dm`, `pm`, `tm`, `ctf`, `rm`, `inf`, `htf`), mody `tw`, `ttw` i `rscs` oraz `climb` i `mixed`; istniejące wpisy nie wymagają zmian.

## Aktualizacja z 7.1.0 do 7.2.0

Zmieniają się tylko strona i proces rotacji map; serwery gry działają dalej bez restartu. Najpierw jako właściciel bazy nadaj stronie uprawnienia (`install.py grants` albo `install.py database --db-setup existing --role web`, jak wyżej): to tworzy tabele zgłoszeń graczy i powiadomień z `tools/community.sql` i daje do nich prawa kontu strony. Do tego czasu strona działa jak 7.1.0, bez zgłoszeń i powiadomień. Potem wymień pliki strony, a w każdym procesie rotacji `tools/map_rotation.py` (`map_assets.py` się nie zmienił), i uruchom te procesy ponownie: dodanie mapy i zaplanowane usunięcie czekają teraz, aż gra wczyta poprzednią zmianę, więc mapy zatwierdzane jedna po drugiej trafiają do rotacji wszystkie.

W **Panel → Funkcje strony** strona „Archiwum map” dostaje pobieranie, wyłączone, dopóki go nie włączysz: pojedyncza mapa jako ZIP z teksturami i sceneriami oraz cała kolekcja jako jeden ZIP bez kompresji (same mapy albo z teksturami i sceneriami), z liczbą pobrań archiwum naraz i liczbą całych archiwów wysłanych na dobę. Dzienny limit liczy wysłane dane, więc wznowione pobieranie zużywa tylko dosłaną część; jedna sieć może wykorzystać ćwierć limitu (co najmniej 3 archiwa) i pobiera archiwum jednym połączeniem naraz, a klient, który przez minutę czyta wolniej niż 32 KiB/s, zostaje rozłączony (może wznowić). Archiwum przygotowuje przycisk w ustawieniach albo zawczasu polecenie `php tools/thumbs.php --pack` uruchomione jako użytkownik PHP strony (`nice -n 19 ionice -c3`): pierwszy raz czyta każdy plik, żeby poznać jego CRC-32, później tylko pliki nowe i zmienione. Odwiedzający widzą archiwum, gdy zostało przygotowane; po zmianie folderów strony odświeżają je w tle (PHP-FPM). Pobieranie archiwum może trwać godzinami, dlatego wysyła je serwer archiwów zamiast PHP. `tools/pack_server.py` (Python 3.9+, tylko biblioteka standardowa) działa jako usługa użytkownika strony; `tools/zitrostats-pack.service` to przykład (ustaw użytkownika, ścieżkę strony i `data_dir`, potem `systemctl enable --now zitrostats-pack`). W `config.php` wpisz `'pack_server' => 'http://127.0.0.1:8093'`; plik `.htaccess` strony przekazuje `/transfer/pack` na ten port, gdy Apache ma `mod_proxy` i `mod_proxy_http` (`a2enmod proxy proxy_http`); jego reguła przepisywania wymaga dla katalogu strony `Options FollowSymLinks` albo `SymLinksIfOwnerMatch`, czyli ustawienia domyślnego Apache (bez nich po włączeniu `mod_proxy_http` Apache odmówi każdej strony serwisu). PHP tylko sprawdza odwiedzającego i podpisuje link ważny dobę z jego sieci, a żadne ustawienie PHP-FPM ani Apache nie musi się zmieniać. Bez serwera archiwów PHP wysyła archiwa sam i na każde pobieranie zajmuje proces PHP-FPM: `pm.max_children` musi być wyraźnie większe od liczby slotów archiwum, a `request_terminate_timeout` równe 0 albo co najmniej trzy godziny. Zgłoszenia graczy (mapa do rotacji, oznaczenie mapy Climb jako coop), uprawnienia moderatorów i powiadomienia ustawia się w **Panel → Społeczność**: moderatorzy dodają mapy do rotacji i rozpatrują jej zgłoszenia, dopóki tego tam nie wyłączysz, a oznaczenie coop należy do admina, chyba że im na nie pozwolisz.

## Aktualizacja z 7.0.0 do 7.1.0

Zmieniają się tylko strona i proces rotacji map. Biblioteka, `main.pas` i ustawienia gry są te same co w 7.0.0, więc serwery gry działają dalej bez restartu. Najpierw jako właściciel bazy nadaj stronie uprawnienia (`install.py grants` albo `install.py database --db-setup existing --role web`, jak wyżej): to tworzy tabele z `tools/community.sql` (ulubione, oceny zalogowanych graczy, moderacja) i daje do nich prawa kontu strony. Do tego czasu strona działa jak wcześniej, bez ulubionych, a oceny liczą się jak w 7.0.0. Potem wymień pliki strony, a w każdym procesie rotacji `map_rotation.py` i `map_assets.py`, i uruchom te procesy ponownie. Strona „Archiwum map” jest wyłączona, dopóki admin nie włączy jej w **Panel → Funkcje strony**; miniatury można wygenerować zawczasu poleceniem `php tools/thumbs.php` uruchomionym jako użytkownik PHP strony, z niskim priorytetem (`nice -n 19 ionice -c3`). Ulubione, oceny i moderatorów ustawia się w **Panel → Społeczność**.

## Aktualizacja z 6.2.0 do 7.0.0

Zatrzymaj grę, uruchom `upgrade-game` jak niżej i w tym samym kroku zaktualizuj stronę: `main.pas` i biblioteka 7.0.0 używają API 29 i startują tylko razem. Przy pierwszym starcie biblioteka dodaje nowe indeksy do `zs_climb_runs`, `zs_maps` i `zs_players` w istniejącej bazie (przy dużej bazie kilka sekund). Zainstaluj APCu dla PHP (`php-apcu`, potem przeładuj PHP-FPM), żeby działały nowe limity strony. Pliki ustawień nie wymagają zmian.

## Aktualizacja z 5.7.1 do 6.2.0 (lub 7.0.0)

Dołączona biblioteka Linux i386 wymaga 32-bitowej glibc co najmniej 2.34. Jeżeli serwer działa na starszym systemie, np. Debianie 8, sprawdź to przed podmianą działającej biblioteki. Użyj zgodnego środowiska lub zbuduj wersję 6.2.0 poleceniem `sh build.sh` w katalogu `source_dll/` z bibliotekami docelowego systemu. Sprawdź taki build na kopii serwera.

Możesz przejść bezpośrednio na 6.2.0 lub 7.0.0. Rozpakuj ZIP do osobnego katalogu, wykonaj kopie z kroku 1 i uruchom z tego katalogu instalator. Podaj katalog główny dotychczasowej instalacji Soldat.

| System | Polecenie po zatrzymaniu serwera |
| --- | --- |
| Linux i386 | `python3 install.py upgrade-game /srv/soldat/ctf` |
| Windows x86 (PowerShell) | `py -3 install.py upgrade-game "C:\Soldat Server"` |

Instalator zapisuje poprzednie pliki programu w `zitrostats-backups/program-*` w katalogu serwera. Dane i SQL wymagają osobnej kopii. Jeśli biblioteka 5.7.1 była modyfikowana, zachowaj używaną bibliotekę i pasujący skrypt. Przećwicz aktualizację na kopii. Własne zmiany formatu danych mogą wymagać osobnej konwersji. Po uruchomieniu sprawdź wersję 6.2.0 i komunikat o zakończeniu wczytywania. Porównaj liczbę kont, map i wyniki kilku graczy. Po dołączeniu gracza i kilku minutach gry sprawdź kolejkę i odrzucone zdarzenia przez `/zs_perf`.


1. Zatrzymaj instancję. Zrób kopię katalogu danych ZitroStats wraz z dziennikami, konfiguracją i bazą SQL, jeżeli była używana. Zapisz liczbę profili i wyniki kilku graczy do porównania.
2. Wymień pliki programu, w tym `main.pas`, `config.ini` oraz odpowiednią bibliotekę i386. Zachowaj `settings.ini`, katalog danych i ustawienia punktacji tej instalacji. Porównaj nowe opcje z `settings.example.ini`. Uruchom serwer najpierw z dotychczasowym zapisem. Starsze rekordy w obsługiwanym formacie biblioteka odczyta po starcie.
3. Dla klasycznego rankingu sprzed 5.8 wpisz w konsoli administratora `/zs_fixpoints`. Podgląd pokaże liczbę kont i przewidywane obniżki. Dopiero `/zs_fixpoints apply` zapisuje kopię `before-fix-points` i wykonuje jednorazową korektę. Sprawdź raport `logs/zitrostats/fixpoints-<data>.csv`. Korekta działa raz: późniejszy podgląd mówi tylko, kiedy ją wykonano. Reguły naprawy opisano w [README](README.md#repairing-the-points-paid-before-58-zs_fixpoints). Przy starym wspólnym `Engine=mysql` wykonaj korektę raz dla tej bazy.
4. Przejście z zapisu lokalnego lub lustrzanego na SQL wykonaj przy zatrzymanym serwerze i po sprawdzeniu kopii. Ustaw `[MySQL] Engine=mysql-primary`, połączenie z MariaDB oraz unikalny `ServerID`. Przy pierwszym uruchomieniu dla pustego magazynu tej instancji gra importuje lokalną migawkę i dzienniki. Przy istniejącym magazynie odczytuje stan z SQL. Stary współdzielony tryb `mysql` wymaga osobnego sprawdzenia, skąd pochodzi pełny stan każdego serwera. Sam wybór innego silnika nie scala rankingów i nie odtwarza lokalnej historii z tabel WWW.
5. Sprawdź konsolę po imporcie, liczbę profili i wyniki przed ponownym wpuszczeniem graczy. Tabele gry aktualizuje biblioteka z prawami do zmian schematu. Dla strony wykonaj aktualne `install.py grants` opisane poniżej. Zachowaj ustawienia WWW i prywatny katalog stanu. Uruchomienia wersji sprzed aktualizacji testuj na kopii danych sprzed migracji.

**Ręcznie utworzone tabele strony.** Nowe tabele mają kodowanie `utf8mb4`. Przy aktualizacji istniejąca kolumna z nickiem zachowuje swoje kodowanie. Przy `latin1` zapis statystyk może się zatrzymać na nicku takim jak `Łukasz`. W starej bazie wykonaj `SHOW FULL COLUMNS FROM zs_players LIKE 'name';` i sprawdź kolumnę `Collation`. Zapisz kilka znanych nicków ze znakami diakrytycznymi wraz z ich `server_id`, `profile_id` i `HEX(name)`, a kopię zapasową odtwórz w bazie testowej.

Jeśli zapisane dane odpowiadają kodowaniu zadeklarowanemu w tabeli, na kopii wykonaj `ALTER TABLE zs_players CONVERT TO CHARACTER SET utf8mb4;`. Połącz się klientem z kodowaniem `utf8mb4` i porównaj odczytane nicki z profilami graczy w grze. Jeśli już po odtworzeniu widzisz uszkodzone znaki, ustal rzeczywiste kodowanie bajtów w kopii przed konwersją. Sprawdzoną zmianę wykonaj w przerwie technicznej, a po najbliższej aktualizacji statystyk sprawdź pisownię nicków na stronie.

## Serwer gry

Rozpakuj ZIP do katalogu roboczego. W istniejącym serwerze Soldat wybierz unikalny numer instancji. Poniższe polecenie instaluje Climb i włącza publikację ruchu. Instalator zapyta o hasło użytkownika bazy gry.

```sh
python3 install.py game /srv/soldat/climb --server-id 1 --mode climb --mirror --live
```

Druga instancja może użyć np. `--server-id 2 --mode rscs --mirror`. `--mode` określa, w co gra serwer: `climb` (moduł Climb włączony, walki nieliczone), `mixed` (Climb, a do tego liczone zabójstwa, śmierci i bronie: `[Climb] Enabled = 1` i `CountCombatStats = 1`) albo tryb gry - `dm`, `pm`, `tm`, `ctf`, `rm`, `inf`, `htf`, `tw`, `ttw` lub `rscs` - dla statystyk i rankingów bez Climb. Z `--mysql-primary` lub `--mirror` instalator zapisuje też `[Mail] Enabled = 1` i `Method = website` (e-maile wysyła strona); z `--db-setup` rezerwuje ServerID dla tej instalacji, więc druga instalacja z tym samym ServerID zostanie odrzucona. Do gry z zapisem wyłącznie lokalnym pomiń opcje SQL i `--live`. Tryb strony opisuje serwer. GameStyle, rotację map i ustawienia gameplay ustawia operator Soldata.

Gracz, który nie ma mapy, pobiera ją z samego serwera gry: przy `Allow_Download=1` w sekcji `[NETWORK]` pliku `soldat.ini`, po TCP, na porcie gry + 10. Serwer na UDP 23073 wysyła mapy przez TCP 23083. Otwórz oba porty w zaporze maszyny i u dostawcy; gdy otwarty jest tylko port UDP, serwer jest na liście i odpowiada, ale osoba bez mapy nie wejdzie. Sprawdź to z innej sieci: `nc -vz <adres> 23083` musi się połączyć. Każda mapa z listy potrzebuje na serwerze swoich tekstur i scenerii, inaczej gracz dostanie niepełny komplet; dla map, które sam dodaje, pilnuje tego proces rotacji map. `tools/server_monitor.py` łączy się z tym portem przy każdym przebiegu i wysyła e-mail, gdy port nie odpowiada; pyta z samego serwera, więc nie zobaczy zapory przed nim.

Opcja `--mysql-primary` ustawia `[MySQL] Engine = mysql-primary`. W tym trybie MariaDB przechowuje stan gry osobno dla każdego ServerID. Pierwszy start importuje dotychczasową migawkę i dzienniki instancji. Przed przełączeniem zrób kopię katalogu danych przy zatrzymanym serwerze oraz kopię bazy. Dane starszego formatu najpierw zaimportuj jednokrotnie w trybie lokalnym.

Serwery w trybie `mysql-primary` podłączone do tego samego schematu współdzielą rejestrację HWID i zweryfikowany adres odzyskiwania. Gracz używa komend `/register`, `/login` i `/changepass` na dowolnej z tych instancji. Numery profili, rankingi i historia gry należą do poszczególnych serwerów. Steam identyfikuje gracza swoim potwierdzonym SteamID. Dwa istniejące, niezależnie chronione hasłem profile zachowują osobne rejestracje przy migracji.

Domyślnie admin każdego podłączonego serwera może wykonać `/zs_setpass` lub `/zs_unregister`. Decyzja obowiązuje całą sieć. Właściciel MariaDB może przełączyć uprawnienie z lokalnej konsoli Linuksa. Nazwę bazy zmienisz opcją `--database` przed komendą.

```sh
sudo python3 tools/shared-accounts.py policy
sudo python3 tools/shared-accounts.py policy network
sudo python3 tools/shared-accounts.py set-password 1 42
sudo python3 tools/shared-accounts.py policy server
```

`set-password 1 42` pyta o nowe hasło do konta profilu 42 na serwerze 1. W trybie `network` tylko właściciel bazy może wykonać administracyjny reset. Gracz może sam zmienić hasło w obu trybach. Aby włączyć odzyskiwanie przez e-mail, skonfiguruj sekcję `[Mail]` każdej instancji. Gracz jednorazowo potwierdza adres komendami `/setemail` i `/verifyemail`, a potem korzysta z `/forgotpass` i `/resetpass`.

Podczas gry biblioteka utrwala ukończony run lub mecz w kolejce na dysku. Pozostałe statystyki trafiają do niej w odstępach JournalFlushSeconds. Osobny wątek zatwierdza paczki w MariaDB i usuwa potwierdzone pliki. Gdy SQL jest niedostępny, zachowaj katalog `sql-queue-<ServerID>` razem z plikiem `origin`. Po restarcie statystyki i logowanie czekają na połączenie oraz odtworzenie kolejki. Do kopii zapasowej weź bazę oraz kolejkę z tego samego punktu przy zatrzymanych zapisach. Tabele zs_game_records i zs_game_stores są prywatne i wymagają uprawnień wyłącznie konta gry.

Baza musi istnieć. Użytkownik gry potrzebuje uprawnień do utworzenia i aktualizacji tabel ZitroStats w tej bazie. Parametry połączenia to `--host`, `--port`, `--database` i `--user`. Dla zdalnej bazy użyj prywatnej sieci lub tunelu. W `server.ini` ustaw `[NETWORK] Scripting=1` i `[ScriptCore3] AllowDlls=1`. Uruchom serwer i poczekaj na pierwszy zapis tabel. Oryginalna nazwa katalogu skryptu to `scripts/ZitroStats-Core`.

Strona pobiera wyniki z tabel MariaDB według `ServerID`. `FullJson = 1` publikuje szczegółowe zestawienia broni, map i graczy w kolumnach tych tabel. Gra w trybie `mirror` prowadzi także własny zapis na serwerze. Do podłączenia strony nie trzeba udostępniać katalogu statystyk gry. Pusty wykaz broni po resecie oznacza, że serwer jeszcze nie zarejestrował jej użycia.

Na Climbie „Runy w historii” zliczają zachowane wyniki, także te czekające na decyzję. „Zatwierdzone runy” zliczają wyniki o statusie zatwierdzonym. Zmiana jest widoczna po zastosowaniu decyzji przez serwer gry. „Dotarcia do mety” mierzą aktywność w grze i obejmują również przejścia bez osobnego rekordu.

Historia podaje, czy wynik przyjął serwer, czy zatwierdził go administrator. „Zastąpiony” oznacza wcześniejszy run, który czekał na sprawdzenie, kiedy gracz poprawił wynik. Po odrzuceniu lub usunięciu lidera serwer ponownie wybiera PB spośród zachowanych wyników. Najlepszy zastąpiony run wraca do ręcznej weryfikacji, gdy szybszy wynik odpada. Przy `Review = wr` automatycznie przyjęty run, który w ten sposób awansuje na rekord mapy, wraca do ręcznej weryfikacji. Administrator może też skierować automatycznie przyjęty wynik do kolejki przyciskiem na stronie decyzji.

Przy `Review = wr` pierwszy zapisany wynik na mapie w danym trybie (PURE, SAVE lub COOP) wymaga decyzji administratora. Kolejne wyniki czekają, dopóki nie ma zatwierdzonego czasu odniesienia. Później szybszy czas wymaga decyzji, a czysty wynik równy lub wolniejszy może zostać przyjęty automatycznie. Wykryty skok pozycji w nagraniu SOLO kieruje zapisany run do weryfikacji.

Na Climbie `!topmaps` pokazuje dotarcia do mety i zatwierdzone rekordy PURE, SAVE i COOP. Użyj np. `!topmapsby capsasc`, `!topmapsby capsdesc` albo `!topmapsby timeasc`. Dla rekordów SAVE i COOP służą m.in. `saveasc` i `coopasc`. Na końcu można podać numer strony.

Na mapach z punktami nadekitów opcja `[Climb] BoostGrenadeKits = 1` uzupełnia zestawy po podniesieniu w punkcie, z którego pochodziły. Najpierw każdy punkt apteczek i nadekitów dostaje po jednym zestawie, o ile pozwalają na to wolne sloty obiektów. Następnie punkty nadekitów dostają po drugim i trzecim zestawie, z rezerwą dwóch slotów na inne obiekty. Wartość `0` wyłącza uzupełnianie. Już utworzone zestawy znikają przy zmianie mapy.

## Strona i panel

1. Przygotuj PHP 8.1+ z PDO MySQL, mbstring i iconv (zalecane też APCu, `php-apcu`: bez niego nie działają limity na sieć, spowalnianie kont po wielu złych hasłach i część pamięci podręcznej), serwer WWW i osobnego użytkownika SQL strony z własnym hasłem. Do logowania Steam włącz OpenSSL i `allow_url_fopen`, zainstaluj systemowe certyfikaty CA i zezwól PHP na połączenia HTTPS ze Steam. Rozszerzenie GD umożliwia generowanie miniatur map.
2. Wygeneruj uprawnienia dla bazy i użytkownika strony, a potem zastosuj je kontem administrującym bazą. Polecenia są przeznaczone dla MySQL/MariaDB. Dla kolejnego trybu gry ponów ten krok po utworzeniu jego tabel.

```sh
python3 install.py grants --database soldat_stats --user zitroweb --account-host localhost > web-grants.sql
mariadb -u root -p < web-grants.sql
```

3. Zainstaluj stronę w nowym katalogu. Podaj osobny prywatny katalog na dane panelu i miniatury. Instalator zapyta o hasło bazy strony, nazwę pierwszego administratora i jego nowe hasło.

```sh
python3 install.py web /var/www/zitrostats --server-id 1 --server-name Climb --mode climb --language pl --timezone Europe/Warsaw --public-url https://stats.example.org --data-dir /var/lib/zitrostats --assets /srv/soldat/climb --assets /srv/soldat/client-assets
```

Wskaż jako korzenie zasobów katalogi zawierające `maps/`, `textures/`, `scenery-gfx/`, `anims/`, `objects/` i `gostek-gfx/` z własnej instalacji Soldat. Strona odczytuje pliki z tych katalogów. Wybór wielu korzeni jest przydatny, gdy serwer dedykowany ma mapy, a osobny katalog ma grafikę klienta.

Opcja `--pack-server` sprawia, że archiwa strony „Archiwum map” i całej rotacji map wysyła serwer archiwów `tools/pack_server.py` zamiast PHP (zob. [Aktualizacja z 7.1.0 do 7.2.0](#aktualizacja-z-710-do-720)). Instalator wpisze wtedy `pack_server` do `config.php`, ustawi port w `.htaccess` strony (`--pack-port`, domyślnie 8093), zapisze dla tej strony `tools/zitrostats-pack.service` z użytkownikiem `--pack-user` (użytkownik PHP strony, domyślnie `www-data`) i wypisze polecenia, które go włączają. Bez tej opcji archiwa wysyła PHP i nic więcej się nie zmienia.

**Robot poczty.** Opcja `--mail-worker` w `install.py web` na Linuxie uzupełnia dla tej strony `tools/zitrostats-mail.service`: użytkownika PHP strony (`--php-user`, inaczej `--pack-user`), pełną ścieżkę PHP (`--php /usr/bin/php`), stronę i jej prywatny katalog danych; instalator wypisze polecenia, które go włączają. Robot wysyła e-maile serwerów gry (`[Mail] Method = website`, które `install.py game` zapisuje dla gry z bazą) i powiadomienia e-mail członków. Bez tej opcji uruchamiaj `php tools/mail-worker.php --once` co minutę jako użytkownik strony. W obu przypadkach ustaw nadawcę w **Panel → Poczta**. Pełna lista wymagań jest w [REQUIREMENTS.md](REQUIREMENTS.md).

4. Skieruj wirtualny host HTTPS na katalog WWW. Proces PHP potrzebuje odczytu plików strony i zapisu w prywatnym katalogu danych. Na Debianie przy instalacji przez root przypisz pliki `config.php`, `admins.php` do grupy procesu PHP (np. `www-data`, tryb 640), a prywatnemu katalogowi nadaj tę grupę i tryb 2770. Na Windows nadaj odpowiednie prawa kontu usługi przez ACL. Apache musi honorować dostarczony `.htaccess`. Dla nginx udostępnij wyłącznie `index.php` i `assets/`, a resztę ścieżek zamknij. Strona trzyma plik sesji przez dobę (`session.gc_maxlifetime`), więc tyle trwa zalogowanie gracza. Debian czyści domyślny folder sesji PHP według wartości z `php.ini` (zadanie `sessionclean`): ustaw tam też `session.gc_maxlifetime = 86400` albo daj stronie własny `session.save_path`.
5. Otwórz `index.php?p=login`. W zakładce **Serwery** dodaj pozostałe instancje z numerami i trybami zgodnymi z konfiguracją gry. We wszystkich instancjach ustaw tę samą bazę docelową. Podgląd ruchu jest dostępny dla trybu Climb po włączeniu `WebLiveMotion`.

**Pierwsze ustawienia w panelu**

- **Adres dla graczy** (**Panel → Serwery**, `host:port`, na przykład `203.0.113.5:23073`). Strona pokazuje go z przyciskiem Kopiuj: na stronie startowej, na stronie serwera i na stronach map i runów. Przy serwerze z hasłem zostaw pole puste.
- **Zacznij tutaj.** Strona `index.php?p=start` mówi osobie, która nie zna Climba, skąd wziąć grę, jak wejść na serwer i jak dotrzeć do flagi. Niżej pokazuje pierwszych dwanaście map z publicznej listy. Zrób taką listę jako zalogowany gracz (**Mapy → Listy map**) i wybierz ją w **Panel → Społeczność → Listy map**. Od tej chwili jest listą serwera: nosi jego nazwę i może ją zmieniać każdy administrator. Bez listy widać sam tekst.
- **Język.** Strona otwiera się w języku przeglądarki, po polsku albo po angielsku. `language` w `config.php` dotyczy osób, których przeglądarka nie podaje języka, oraz e-maili; dla e-maili gry można wybrać inny język w **Panel → Poczta**.
- **Roboty.** `robots.txt` działa tylko w głównym katalogu domeny. Gdy strona stoi w podkatalogu, skopiuj go tam i dopisz podkatalog na początku ścieżek.
- **Limit pamięci procesu map.** Do jednostki systemd procesu rotacji dopisz `LimitAS=640M`, `MemoryMax=768M` i `MemorySwapMax=0` (przykład jest w [instrukcji angielskiej](INSTALL.md#map-rotation-and-map-packages)). `LimitAS` musi być mniejszy niż `MemoryMax`: wtedy za duża paczka map zostaje odrzucona z powodem, a nie kończy pracy całego procesu.

Panel pozwala prowadzić dziennik nieudanych logowań, zakładać trwałe blokady i zdejmować kary. Kluczem blokady jest adres widziany przez PHP jako `REMOTE_ADDR`. Jeżeli strona pracuje za reverse proxy, przywracaj rzeczywisty adres na serwerze WWW wyłącznie od zaufanego proxy.

## AntiFake w panelu administratora

Grupa **AntiFake** panelu czyta wspólną bazę AntiFake Extended (2.1.1 lub nowszy z `[MySQL] Engine = mysql` na każdej grze; niżej `soldat_antifake`) na serwerze MariaDB strony ([REQUIREMENTS.md](REQUIREMENTS.md#antifake-optional)). Proces w tle (`tools/antifake-worker.php`) prowadzi indeks tej bazy dla strony, archiwum wizyt i dni aktywności; panel i strony publiczne czytają tylko to, co zapisał proces w tle. Potrzebne są trzy osobne konta bazy:

| Konto | Co może |
| --- | --- |
| `zs_www_af` (panel) | czytać indeks i archiwum (`afx_*`, `afa_*`), `af_web_servers` i `af_web_shared`; dodawać prośby, wpisy dziennika i zadania; nic na własnych tabelach AntiFake (`af_db_*`); zapytanie kończy się po 10 s |
| `zs_af_worker` (proces w tle) | zapisywać indeks, archiwum i zbiór publiczny (`afx_*`, `afa_*`, `zs_afpub_*`) i czytać pięć kolumn `zs_players`; nic na `af_db_*` i `af_web_*` |
| `zs_af_reader` (odczyt procesu w tle) | tylko czytać `af_db_*` i `af_web_servers`; zapytanie kończy się po 30 s |

1. **Tabele, konta i prawa.** Jako właściciel bazy uruchom `python3 install.py antifake --db-setup existing --af-database soldat_antifake --database soldat_stats` (`--panel-user`, `--worker-user` i `--reader-user` wybierają inne nazwy). Polecenie pyta o hasło każdego konta – nowe konto je dostaje, istniejące musi je już mieć – i o hasło administratora, zakłada `afx_*` i `afa_*` w bazie AntiFake oraz `zs_afpub_*` w bazie strony i nadaje prawa tabela po tabeli. Ręcznie: załóż trzy konta (`CREATE USER 'zs_www_af'@'localhost' IDENTIFIED BY '...';` i tak samo dwa pozostałe), potem zastosuj kontem właściciela SQL z `python3 install.py antifake-grants --af-database soldat_antifake --database soldat_stats > antifake-grants.sql`. Gdy AntiFake 2.2.0 wystartuje na grach, uruchom to ponownie: jego tabele `af_web_*` dostaną wtedy prawa.
2. **Plik panelu.** `install.py web ... --antifake-file /etc/zitrostats/antifake.php` zapisuje go (gdy go nie ma) z kontem panelu i losowym kluczem dziennika; można też skopiować `antifake.sample.php` poza katalog WWW i uzupełnić (plik JSON z tymi samymi kluczami też działa). Czyta go tylko PHP strony (tryb 0640, grupa jego puli). Wskaż go w `config.php`: `'antifake_file' => '/etc/zitrostats/antifake.php'`.
3. **Proces w tle.** Działa jako osobny użytkownik systemowy, w żadnej grupie strony, i nigdy nie czyta plików strony: przełączniki panelu docierają do niego przez bazę. `install.py web ... --antifake-worker` zapisuje jego plik (`--antifake-worker-config`, domyślnie `/etc/zitrostats/af-worker.json`: oba konta procesu w tle, baza strony, mapowanie serwerów i okresy archiwum) i uzupełnia `tools/zitrostats-antifake.service` (`--antifake-user`, domyślnie `soldataf`); wypisuje polecenia, które zakładają użytkownika, oddają mu plik (tryb 0600) i włączają usługę. Pierwszy przebieg buduje indeks i wypełnia archiwum tym, co AntiFake jeszcze trzyma. Bez systemd (Windows) niech Harmonogram zadań uruchamia co godzinę `php tools/antifake-worker.php --loop --quiet --max-seconds=3600` jako osobny użytkownik, z `ZS_AF_WORKER_CONFIG` wskazującym jego plik; druga kopia czeka na pierwszą. Przebieg `--once` uruchamiany co minutę nigdy nie sprzątałby archiwum, bo sprzątanie czeka pierwsze 10 minut pracy procesu.
4. **Sprawdzenie.** **Panel → System AntiFake** pokazuje bazę, każdą tabelę z jej prawami, serwery i ich mapowanie, indeks i proces w tle. Jako użytkownik procesu w tle (`ZS_AF_WORKER_CONFIG` albo `--config` wskazuje jego plik): `php tools/antifake-worker.php --status` pokazuje stan źródła, indeksu i archiwum; `--verify` porównuje indeks i archiwum z tabelami AntiFake i niczego nie zmienia; `--rebuild` buduje indeks od nowa (nigdy archiwum); `--check-source` odczytuje i sprawdza każdy rekord AntiFake.

**Panel → Ustawienia AntiFake** (7.11.0, AntiFake 2.2.0 z `[Website] WebSettings = 1`) zmienia ustawienia serwerów gry i wspólne dla nich limity przechowywania; decyzje o parach wymagają `WebVerdicts = 1`. Każda zmiana to prośba, którą serwer gry sprawdza i na którą odpowiada; historia strony pokazuje odpowiedzi. Od 7.11.0 limity przechowywania zmienia się tam, nie w plikach: przed pierwszym skróceniem zrób świeży zrzut `soldat_antifake`.

**System AntiFake → Dla graczy** włącza publiczną listę **Ostatnio odwiedzający** (domyślnie wyłączoną) i **Moje dane AntiFake** dla zalogowanych graczy (7.11.0, domyślnie wyłączone), a **System AntiFake → Prywatność** ustawia maskę, czas pełnego widoku, okres dziennika i kontakt podawany na stronie **Polityka prywatności**.

### Archiwum wizyt

AntiFake trzyma najwyżej 200 najnowszych wizyt konta (`VisitKeepCount`). Proces w tle kopiuje każdą wizytę do `afa_visits` i liczy dni aktywności w `afa_days`, więc panel pokazuje rok gry także wtedy, gdy AntiFake przyciął już swoją listę. Okresy są w pliku procesu w tle:

| Klucz | Domyślnie | Zakres |
| --- | --- | --- |
| `archive_visit_days` | 365 | 0 (bez archiwum) albo 30–1095 |
| `archive_day_days` | 400 | 90–1825, nie mniej niż wizyty |

Dłuższy okres działa, gdy proces w tle ponownie przeczyta swój plik (usługa startuje od nowa co godzinę); krótszy czeka na zgodę (niżej), bo sprzątanie od razu usunęłoby dane. Starsze wiersze znikają raz na dobę, na granicy dnia; nigdy w pierwszych 10 minutach pracy procesu w tle i nigdy, gdy zegary procesu, bazy i gier różnią się o więcej niż dobę. `archive_visit_days = 0` zatrzymuje nowe kopie: to, co zebrano, zostaje, jest nadal pokazywane (z notą) i znika według ostatnio zastosowanych okresów; `--archive-reset` opróżnia je od razu.

**Wstrzymanie.** Archiwum niczego nie zapisuje albo nie usuwa, a panel mówi dlaczego, gdy dane AntiFake wyglądają na odtworzone, podmienione albo cofnięte (`pause_source`: liczniki AntiFake się cofnęły albo gra dołączyła do bazy na nowo), gdy w ciągu 24 godzin wizyty znikają ze środka list 3 lub więcej kont (`pause_holes`), gdy w ciągu 24 godzin archiwum miałoby stracić więcej niż 2 % kont (co najmniej 10; `pause_accounts`), gdy okres w pliku jest krótszy niż zastosowany (`pause_retention`) i gdy zegary się nie zgadzają (`pause_clock`). Aby wznowić, uruchom jako użytkownik procesu w tle – panel pokazuje to polecenie ze ścieżkami twojej strony:

~~~sh
sudo -u soldataf env ZS_AF_WORKER_CONFIG=/etc/zitrostats/af-worker.json php /var/www/zitrostats/tools/antifake-worker.php --archive-accept
~~~

Polecenie wypisuje powody, konta i wiersze do usunięcia oraz znacznik; to samo polecenie z `--token=<znacznik>` zapisuje zgodę, a działająca usługa wykonuje ją przy najbliższym przebiegu. `--archive-reset` (tak samo z własnym znacznikiem) opróżnia archiwum – gdy bazę AntiFake założono od nowa albo przy rezygnacji z archiwum; sumy okresów zostają. `--archive-import=old.json` dopisuje wizyty ze starszej kopii bazy AntiFake wczytanej do jednorazowej MariaDB (`old.json`: host, port, name, user i pass tej kopii); najpierw zatrzymaj usługę.

**Kopie i odtwarzanie.** Archiwum nie da się odbudować z AntiFake: zrzut bazy AntiFake musi zawierać `afa_*` z danymi. Tabele indeksu (`afx_*` poza `afx_audit`, `afx_state` i `afx_jobs`) mogą być zrzucane jako sam schemat: `--rebuild` zbuduje je ponownie. `afx_audit` (dziennik wglądów), `afx_state` (przełączniki zastosowane przez proces w tle: „Ostatni goście”, „Moje dane”, mapowanie serwerów) i `afx_jobs` (kolejka zleceń panelu) zrzucaj z danymi: `--rebuild` ich nie tworzy, a bez nich obie funkcje publiczne są wyłączone do ponownego wysłania ustawień, a czekające zlecenia przepadają.

Odtwarzanie krok po kroku:

1. Przedtem zatrzymaj proces w tle (`systemctl stop zitrostats-antifake`), żeby nie brał zleceń; zanotuj w **Panel → System AntiFake** przełączniki, mapowanie serwerów i czekające zlecenia (przełączniki, których chce panel, są w `antifake.json` w katalogu danych strony, poza bazą).
2. Odtwórz bazę (niżej), potem nadaj ponownie prawa AntiFake (`install.py antifake`).
3. Uruchom `--rebuild` przy zatrzymanym procesie w tle, potem go uruchom.
4. Gdy panel pokazuje ustawienia jako niezastosowane, naciśnij **Wyślij ponownie**; potem sprawdź mapowanie serwerów i czy „Ostatni goście” i „Moje dane” są włączone jak wcześniej.
5. Zlecenia czekające przed odtworzeniem: porównaj z listą zleceń po treści i wyniku i zleć ponownie tylko te, których efektu brak – nigdy nie powtarzaj zlecenia na ślepo (wykonane sprawdzenie czy usunięcie zostaje wykonane).

Odtwarzać można na dwa sposoby:

- **Po awarii** (nie ma czego ratować): wszystko ze zrzutu, razem z `afa_*`. Archiwum cofa się razem z AntiFake i się nie wstrzymuje; wizyty z czasu między zrzutem a awarią przepadają.
- **Cofnięcie danych AntiFake przy sprawnym archiwum:** najpierw osobno zrzuć sześć tabel `afa_visits`, `afa_days`, `afa_totals`, `afa_accounts`, `afa_gaps` i `afa_state`, odtwórz bazę, wczytaj te sześć z powrotem i uruchom proces w tle: archiwum zachowuje wizyty sprzed cofnięcia, wstrzymuje się (`pause_source`) i sprawdza numery kont, zanim poprosi o `--archive-accept`.

Po każdym odtworzeniu powtórz [Zapomnienie konta](#zapomnienie-konta) dla każdego konta z rejestru próśb: starsza kopia przywraca jego dane.

### Zapomnienie konta

Dla gracza, który prosi o usunięcie swoich danych. Kroki dla bazy AntiFake są w jego README; ta lista ustawia je w kolejności razem z walkami i statystykami strony. Gry zatrzymuje się raz, na kroki od 4 do 6.

1. **Ustal konto.** `N` to jego numer **w bazie**: ten pokazuje **Panel → Gracze**. W grze `/statusa <nazwa>` pokazuje `Account #...`, a obok `(database #N)`, gdy baza ma inny numer: weź ten z bazy. Przy `(not in the database yet)` poczekaj na następną wymianę. AntiFake starszy niż 2.2.1 nie pokazuje drugiego numeru: weź numer z panelu. W zapytaniach niżej `:id` to `N + 1`. Sprawdź, że proces w tle działa, a archiwum nie jest wstrzymane przez `pause_source` ani `pause_holes` (**Panel → System AntiFake**), i że prosi właściciel konta (np. wiadomością z konta strony powiązanego z nim przez Steam).
2. **Zanotuj profile statystyk**, jeśli gra prowadzi dziennik walk albo prośba obejmuje statystyki: dla każdego serwera, na którym gracz ma profil, jego ServerID (`:sid`) i numer profilu (`:pid`), jak pokazuje je **Panel → Dane serwera**.
3. **Zrzuć bazy** AntiFake i strony.
4. **Zatrzymaj każdą grę tej bazy** przy 0 graczach, zwykłym zatrzymaniem i przy działającej bazie: gra przy zatrzymaniu wysyła ostatnie zmiany.
5. **Opróżnij konto**: kroki 4 i 5 rozdziału [Forgetting an account](https://github.com/TryHackX/AntiFake-Extended#forgetting-an-account) w README AntiFake, narzędziem `afforget` albo ręcznie. Oba sposoby najpierw pokazują konto i zmieniają je tylko w wersji, którą pokazały, więc literówka w numerze nie opróżni cudzego konta. Czytaj je w repozytorium: kopie dołączone do AntiFake 2.1.1 i 2.2.0 mają jeszcze starsze kroki bez tego podglądu.
6. **Usuń walki** tam, gdzie gra prowadzi dziennik walk (`[FightLog]`, 7.12.0), **przed** resetem z kroku 8, dla każdego serwera z kroku 2, przy zatrzymanych grach, jako właściciel bazy, w bazie strony:

~~~sql
DELETE FROM zs_fights WHERE server_id = :sid AND victim_id IN (:pid, -:pid);
UPDATE zs_fights SET killer_id = 0, killer_name = '' WHERE server_id = :sid AND killer_id IN (:pid, -:pid);
INSERT INTO zs_fight_accounts (server_id, first_id, last_id, upto_fight, new_id, hide_name, done, at_time)
  SELECT server_id, :pid, :pid, newest_id, 0, 1, 1, NOW() FROM zs_fight_state WHERE server_id = :sid
  ON DUPLICATE KEY UPDATE new_id = 0, hide_name = 1, done = 1;
UPDATE zs_fight_state SET fights = (SELECT COUNT(*) FROM zs_fights WHERE server_id = :sid),
       bytes = (SELECT COALESCE(SUM(bytes), 0) FROM zs_fights WHERE server_id = :sid) WHERE server_id = :sid;
~~~

   Jego śmierci znikają; w walkach, które wygrał, zabójca staje się usuniętym graczem, a wiersz `zs_fight_accounts` (`hide_name = 1`) sprawia, że strona pokazuje go tak również wewnątrz cudzych walk, których zapisy trzymają jego nazwę, dopóki nie wygasną (`KeepDays`); ten wiersz ma pierwszeństwo przed wcześniejszym resetem tego konta. Walki nowsze niż najnowsza w tej chwili nie są objęte. Reset trzyma numer konta w walkach jako liczbę ujemną (stąd `-:pid`); reset wykonany biblioteką 7.12.0–7.12.2 zostawił tam 0, więc takich walk zapytanie nie znajdzie, a listy walk pokazują w nich zapisaną nazwę, dopóki nie wygasną (`KeepDays`). Zrzut bez wierszy `zs_fights` nie trzyma walk; zrobiony z nimi trzyma jego walki, dopóki nie wygaśnie (krok 9).
7. **Uruchom gry i sprawdź.** `/statusa #N` pokazuje puste konto, a `SELECT a, b, verdict, decided_by FROM af_db_verdicts WHERE a = :id OR b = :id` – wszędzie `verdict = 0` i `decided_by = 'forget'`. Archiwum pustego konta proces w tle usuwa sam: po jednym przebiegu (**System AntiFake → Indeks** aktualny) `SELECT COUNT(*) FROM afa_visits WHERE account_id = :id` i to samo dla `afa_days` dają 0, a dziennik panelu pokazuje usunięcie. Jeśli nie dają 0, gra dopisała konto z powrotem (zatrzymała się z niewysłanymi zmianami): zatrzymaj gry jeszcze raz i powtórz krok 5.
8. **Statystyki**, jeśli prośba je obejmuje: zresetuj albo usuń gracza w **Panel → Dane serwera** (dopiero po kroku 6).
9. **Co zostaje**: krok 7 tego samego rozdziału README AntiFake wymienia każde miejsce na serwerach, w którym coś jeszcze leży – kopie, odłożone pliki, dzienniki – i mówi, co z nim zrobić. Zrzuty baz i kopie całego serwera trzymają dane, dopóki nie wygasną: zapisz datę, po której żadna kopia ich nie zawiera. Odtworzenie starszej kopii przywraca dane (zob. [Kopie i odtwarzanie](#archiwum-wizyt)).
10. Zapisz datę i numer konta – nic więcej – w rejestrze próśb (to lista do powtórzenia po każdym odtworzeniu) i odpowiedz graczowi: co usunięto i kiedy wygasną kopie.

Procedura nie usuwa lokalizacji adresów (`af_db_geo`: same nie wskazują osoby; AntiFake usuwa je według `GeoKeepDays`), dziennika panelu (numery kont i wartości w masce) ani zbiorczych liczb okresów (`afa_totals`: liczby bez kont).

## Aktualizacja

W zakładce **Konto gracza** właściciel konta Steam potwierdza swoją tożsamość w Steam. Strona dopasowuje jego identyfikator do profili z gry. Na koncie HWID zarejestrowanym komendą `/register` podaje się nazwę gracza lub numer profilu oraz hasło z gry. Strona sprawdza profile na podłączonych serwerach. Konta stają się dostępne po synchronizacji biblioteki z bazą. W istniejącym `config.php` ustaw `public_base_url` na rzeczywisty adres HTTPS strony, z podkatalogiem, jeśli jest używany.

Każde konto gracza może raz ocenić dany run lub mapę na danym serwerze i zmienić swój głos. Dawne głosy anonimowe wchodzą do średniej. Przy aktualizacji zastosuj wynik `install.py grants` jako właściciel schematu, zanim włączysz nową stronę. Kopiuj bazę i prywatny katalog danych WWW razem, także `rating-key.php`, który pozwala rozpoznać głos konta po odtworzeniu witryny.

Polecenia `game` i `web` instalują program w nowych katalogach. Do aktualizacji zatrzymanego serwera gry służy `upgrade-game`. Przed aktualizacją skopiuj konfigurację, bazę i prywatne dane. Dla strony zastosuj aktualne uprawnienia, wymień pliki aplikacji i zachowaj prywatne `config.php`, `admins.php` i katalog stanu. Źródła biblioteki i skrypty kompilacji Free Pascal 3.2.2 znajdują się w `source_dll/`.

## Sezony

Powitanie na Climbie pokazuje miejsce i punkty gracza w klasyfikacji jego trybu (PURE, SAVE lub COOP). Osoba bez punktów zobaczy „unranked”. Po capie ustawienie `[Climb] AdvanceDelaySeconds` określa zwłokę przed przejściem dalej. Jeśli w tym czasie trwa głosowanie, serwer czeka na wynik. Wygrana ładuje wybraną mapę, a przegrane głosowanie pozwala dokończyć automatyczną zmianę.

Na Climbie `!top` pokazuje stałe rekordy mapy, a `!climbtop` klasyfikację punktową wszech czasów. `!topseason` liczy najlepszy zatwierdzony wynik gracza na mapie dla każdego trybu w bieżącym sezonie. W COOP drużyna zajmuje jedno miejsce, a gracze dzielą punkty według udziału. `!topseason <numer>` pokazuje zachowaną czołówkę zakończonego sezonu. Na serwerach klasycznych ta sama komenda pokazuje sezonowe punkty gry. Na stronie obie klasyfikacje są w zakładce **Sezony**.

### Website administration

In **Servers**, use the same `ServerID` as in the game installation's `scripts/ZitroStats-Core/settings.ini`, section `[MySQL]`. Each instance writing to the shared database needs a distinct ID.

**Login security** sets the attempt threshold, counting window and escalating lock durations for all servers on this website. **Icons** starts with the bundled Font Awesome Free 7.3.1 Solid font. To change it, select a Font Awesome Web ZIP (Free or your own licensed Pro). The browser extracts the Solid WOFF2 locally. Restore Free to switch back. The private website data directory holds both the login policy and custom icon selection and should be included in website-state backups.
