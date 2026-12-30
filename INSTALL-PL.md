# ZitroStats 7.32.2 - instrukcja instalacji i aktualizacji

[English guide](INSTALL.md)

W ZIP-ie wydania są: skrypt, biblioteka dla Windows i Linuksa, strona, narzędzia i instalator (`install.py`). Rozpakuj go do osobnego katalogu, poza katalogiem serwera gry i poza katalogiem strony.

Co zmieniło się w której wersji, opisuje [strona wydań](https://github.com/TryHackX/ZitroStats-Core/releases) na GitHubie. Ta instrukcja mówi, jak zainstalować i jak zaktualizować:

- [Czego potrzeba](#czego-potrzeba)
- [Gdzie trzymać statystyki](#gdzie-trzymać-statystyki)
- [Pierwsza instalacja](#pierwsza-instalacja): [serwer gry](#serwer-gry), [strona](#strona), [pierwsze ustawienia w panelu](#pierwsze-ustawienia-w-panelu), [SQL ręcznie](#sql-ręcznie)
- [Maplista i paczki map](#maplista-i-paczki-map)
- [Usługi obok strony](#usługi-obok-strony)
- [Aktualizacja z dowolnej wersji](#aktualizacja-z-dowolnej-wersji), [sama strona](#wymiana-plików-strony), [powrót, przeniesienie i usunięcie](#powrót-przeniesienie-i-usunięcie)
- [AntiFake w panelu administratora](#antifake-w-panelu-administratora)
- [Kontrola](#kontrola)

## Czego potrzeba

- **Gra:** serwer Soldat 2.8.2 ze Script Core 3, który może ładować biblioteki 32-bitowe. Na Linuksie 32-bitowa glibc 2.34 lub nowsza (Debian 12, Ubuntu 22.04). Na starszym systemie zbuduj bibliotekę u siebie: `sh build.sh` w `source_dll/`.
- **Instalator:** Python 3.9 lub nowszy. Polecenia niżej są dla Linuksa. Na Windows zamiast `python3` pisz `py -3` i podawaj ścieżki Windows.
- **Baza danych** (tylko do strony albo do wspólnych statystyk kilku serwerów): MariaDB lub MySQL. Jeśli ma ją przygotować instalator, potrzebny jest też PyMySQL (`python3-pymysql` na Debianie, `py -3 -m pip install PyMySQL` na Windows).
- **Strona** (opcjonalna): PHP 8.1 lub nowsze z PDO MySQL, mbstring, iconv, zlib, ZIP i GD (Debian: `php-mysql php-mbstring php-zip php-gd`; Windows: `extension=zip` i pozostałe w `php.ini`), Apache albo nginx, HTTPS. Logowanie przez Steam wymaga OpenSSL, `allow_url_fopen` i certyfikatów systemu. Zalecane jest APCu (`php-apcu`): bez niego nie działają limity na sieć ani spowalnianie kont po wielu złych hasłach.

Pełna lista, razem z poleceniami, które sprawdzają maszynę, jest w [REQUIREMENTS.md](REQUIREMENTS.md).

## Gdzie trzymać statystyki

Wybierz przed pierwszym uruchomieniem. Wybór zapisuje `[MySQL] Engine` w `settings.ini`.

| Czego chcesz | `Engine` | Opcja `install.py game` |
| --- | --- | --- |
| Jeden serwer bez strony | `local`: pliki obok gry, bez bazy | żadna |
| Jeden serwer ze stroną albo kilka serwerów, każdy z własnym rankingiem; hasło gracza działa na wszystkich | `mysql-primary`: statystyki są w bazie; gdy jest niedostępna, zmiany czekają na dysku | `--mysql-primary` |
| Strona, ale statystyki zostają w plikach gry | `mirror`: liczą się pliki, baza dostaje kopię | `--mirror` |
| Kilka serwerów z tymi samymi punktami i kontami | `mysql` | `--mysql-primary`, a przed pierwszym uruchomieniem zmień w `settings.ini` `Engine` na `mysql` |

Nie wiesz, co wybrać? Ze stroną weź `mysql-primary`, bez strony `local`. Wszystkie cztery opisuje rozdział [MySQL / MariaDB](README.md#mysql--mariadb) w README.

Każdy serwer jednej bazy ma własny numer, `ServerID`. Dwa działające serwery nigdy nie mają tego samego.

## Pierwsza instalacja

### Serwer gry

1. Zatrzymaj serwer. Jeśli już jest w użyciu, najpierw skopiuj jego katalog.
2. Uruchom instalator i podaj katalog, w którym jest `server.ini`. Powstanie w nim `scripts/ZitroStats-Core`.

   Bez bazy:

   ~~~sh
   python3 install.py game /srv/soldat/ctf --mode ctf --server-id 1
   ~~~

   Z bazą, którą przygotuje instalator (MariaDB na tej maszynie). Zapyta o hasło administratora bazy i o nowe hasło konta gry:

   ~~~sh
   python3 install.py game /srv/soldat/climb --mode climb --server-id 1 --mysql-primary --live --db-setup create --database soldat_stats --user zitrostats
   ~~~

   Drugi serwer na tej samej bazie dostaje `--db-setup existing` i inny numer:

   ~~~sh
   python3 install.py game /srv/soldat/ctf --mode ctf --server-id 2 --mysql-primary --db-setup existing --database soldat_stats --user zitrostats
   ~~~

   Przy MySQL albo gdy bazą zajmuje się ktoś inny, zacznij od rozdziału [SQL ręcznie](#sql-ręcznie) i pomiń `--db-setup`.
3. W `server.ini` ustaw `Scripting=1` w `[NETWORK]` i `AllowDlls=1` w `[ScriptCore3]`.
4. W `scripts/ZitroStats-Core/settings.ini` dopisz:

   ~~~ini
   [Admin]
   ConfirmPassword = CHANGE_ME

   [Messages]
   WebsiteUrl = https://stats.example.org
   ~~~

   O `ConfirmPassword` pytają resety, przywracanie kopii i łączenie kont; bez niego serwer ich odmawia. `WebsiteUrl` (tylko ze stroną) to adres, który gracze widzą w grze. Instalator zapisuje tylko to, co różni się od wartości domyślnych: każde ustawienie opisuje `settings.example.ini` w tym samym katalogu, a `Example-configs/` w wydaniu pokazuje, co zmieniają typowe serwery.
5. Uruchom serwer i spójrz na konsolę. Ma tam być `[ZitroStats] <wersja> started`. Nie może być `WARNING: the library` (skrypt i biblioteka są z różnych wydań) ani `NOT saved` (można grać, ale nic się nie zapisuje; linia mówi dlaczego).

**Co znaczą opcje**

- `--mode` to rodzaj serwera: `climb`; `mixed` (Climb, w którym liczą się też zabójstwa, śmierci i bronie); albo `dm`, `pm`, `tm`, `ctf`, `rm`, `inf`, `htf`, `tw`, `ttw`, `rscs`. Lista map, `GameStyle` i inne zasady gry zostają Twoje.
- `--live` pozwala stronie pokazywać na mapie, jak gracze serwera Climb biegną.
- `--host`, `--port`, `--database` i `--user` wskazują bazę, gdy jest inna niż zwykle. `--db-setup` rezerwuje też numer: druga instalacja z tym samym `ServerID` zostanie odrzucona.
- Na Debianie administrator MariaDB loguje się przez gniazdo: uruchom instalator jako root z `--db-admin root --db-socket /run/mysqld/mysqld.sock`. Z bazą na innej maszynie instalator łączy się przez TLS (`--db-ca` przy własnym urzędzie certyfikatów). Sama gra łączy się bez TLS: użyj sieci prywatnej albo tunelu.
- Gdy konto bazy już istnieje, podaj jego hasło. Konto z większymi prawami, niż potrzebuje, zostanie odrzucone: gra i strona mają osobne konta.

**Do kogo należą pliki.** `scripts/ZitroStats-Core` i jego pliki należą do konta, na którym działa gra: czyta ono `settings.ini` i zapisuje go, gdy ktoś zmieni ustawienie na stronie. Instalator uruchomiony jako root oddaje je właścicielowi katalogu serwera i o tym pisze.

**Kilka serwerów z `mysql-primary`.** Punkty, rankingi i historia należą do każdego serwera osobno. Hasło z `/register` i potwierdzony adres e-mail działają na wszystkich, więc administrator dowolnego serwera może zmienić hasło gracza wszędzie (`/zs_setpass`, `/zs_unregister`). Właściciel bazy może zostawić to prawo tylko sobie (Linux, jako root; inną nazwę bazy podaje `--database` przed poleceniem):

~~~sh
sudo python3 tools/shared-accounts.py policy
sudo python3 tools/shared-accounts.py policy network
sudo python3 tools/shared-accounts.py set-password 1 42
sudo python3 tools/shared-accounts.py policy server
~~~

Pierwsza linia pokazuje obecną zasadę, `network` zostawia takie zmiany właścicielowi, `set-password 1 42` pyta o nowe hasło profilu 42 na serwerze 1, a `server` oddaje prawo administratorom. Własne hasło każdy zmienia zawsze.

### Porty i mapy dla nowych graczy

Kto nie ma mapy, pobiera ją z samego serwera gry: przy `Allow_Download=1` w sekcji `[NETWORK]` pliku `soldat.ini`, po TCP, na porcie gry + 10. Serwer na UDP 23073 wysyła mapy przez TCP 23083. Otwórz oba porty w zaporze maszyny i u dostawcy; gdy otwarty jest tylko port UDP, serwer jest na liście i odpowiada, ale osoba bez mapy nie wejdzie. Sprawdź to z innej sieci: `nc -vz <adres> 23083` musi się połączyć. Każda mapa z listy potrzebuje na serwerze swoich tekstur i scenerii, inaczej pobrany komplet jest niepełny; dla map, które sam dodaje, pilnuje tego proces maplisty.

### Strona

Przedtem uruchom raz serwer gry, żeby założył swoje tabele.

1. Zainstaluj stronę w nowym katalogu. Jej prywatne dane trafiają do drugiego katalogu, poza stroną:

   ~~~sh
   python3 install.py web /var/www/soldatstats --mode climb --server-id 1 --server-name Climb --data-dir /var/lib/zitrostats/web --assets /srv/soldat/climb --public-url https://stats.example.org --db-setup existing --database soldat_stats --user zitroweb
   ~~~

   Instalator pyta o hasło administratora bazy, o nowe hasło konta strony oraz o nazwę i hasło pierwszego administratora panelu. Po rozdziale [SQL ręcznie](#sql-ręcznie) pomiń `--db-setup existing`.

   | Opcja | Co to jest |
   | --- | --- |
   | `--assets` | katalog z plikami gry (`maps`, `textures`, `scenery-gfx`, także `anims`, `objects`, `gostek-gfx`); można podać kilka, na przykład katalog serwera i katalog klienta |
   | `--public-url` | adres strony z HTTPS; potrzebują go logowanie przez Steam i linki w e-mailach |
   | `--language pl`, `--timezone Europe/Warsaw` | język e-maili (stronę każdy czyta w języku swojej przeglądarki) i strefa czasowa |
   | `--rotation-dir /var/lib/soldat-rotations/1` | katalog wymiany [maplisty](#maplista-i-paczki-map) |
   | `--pack-server`, `--mail-worker`, `--antifake-worker` | uzupełniają jednostki [usług](#usługi-obok-strony) |
   | `--php C:\wamp64\bin\php\php8.4.15\php.exe` | pełna ścieżka PHP, gdy samo `php` nie działa, jak zwykle na Windows |

2. Skieruj na ten katalog wirtualny host z HTTPS. Dla przeglądarek są tylko `index.php` i `assets/`: resztę zamyka dołączony `.htaccess`, o ile Apache go czyta. Potrzebne są do tego `sudo a2enmod rewrite headers`, a w wirtualnym hoście:

   ~~~apache
   <Directory /var/www/soldatstats>
       AllowOverride All
       Options FollowSymLinks
       Require all granted
   </Directory>
   ~~~

   Sprawdź: adres strony z dopisanym `/lib/` musi odpowiedzieć 403 albo 404. Reguły dla nginx są w [website/README.md](website/README.md#setting-it-up). Nigdy nie udostępniaj katalogu gry ani katalogu wymiany.
3. Daj PHP jego prawa. Na Linuksie `config.php` i `admins.php` należą do grupy PHP i mają tryb 640, a prywatny katalog do tej samej grupy z trybem 2770. Na Windows nadaj te same prawa kontu serwera WWW.
4. Ustaw w `php.ini` `session.gc_maxlifetime = 86400`. Zalogowanie trwa dobę, ale Debian czyści domyślny katalog sesji według wartości z `php.ini`. To samo daje stronie własny `session.save_path`.
5. Zaloguj się na `index.php?p=login` i przejdź przez [pierwsze ustawienia](#pierwsze-ustawienia-w-panelu). Pozostałe serwery dodaj w **Panel → Serwery**, z numerem `ServerID` z ich `settings.ini`. Serwer z innymi wersjami map potrzebuje `server_asset_dirs` w `config.php`.

**Prywatny katalog danych** trzyma to, co zapisuje panel: przełączniki, wygląd (kolor akcentu, ikony), limity logowania, przesłane pliki i `rating-key.php`, bez którego nie da się rozpoznać głosów graczy. Kopiuj go razem z bazą.

**Ochrona logowania.** W **Panel → Ochrona logowania** ustawisz, ile złych haseł w jakim czasie prowadzi do przerwy, przejrzysz nieudane logowania, zablokujesz adres albo zdejmiesz blokadę. Adresem jest ten, który widzi PHP (`REMOTE_ADDR`). Za reverse proxy prawdziwy adres przywraca serwer WWW, i to tylko od zaufanego proxy; tak samo przekaż mu, że połączenie było przez HTTPS.

### Pierwsze ustawienia w panelu

- **Adres dla graczy** (**Panel → Serwery**, `host:port`, na przykład `203.0.113.5:23073`). Strona pokazuje go z przyciskiem Kopiuj: na stronie startowej, na stronie serwera i na stronach map i runów. Przy serwerze z hasłem zostaw pole puste.
- **Zacznij tutaj.** Strona `index.php?p=start` mówi osobie, która nie zna Climba, skąd wziąć grę, jak wejść na serwer i jak dotrzeć do flagi. Niżej pokazuje pierwszych dwanaście map z publicznej listy. Zrób taką listę po zalogowaniu jako gracz (**Mapy → Listy map**) i wybierz ją w **Panel → Społeczność → Listy map**. Od tej chwili jest listą serwera: nosi jego nazwę i może ją zmieniać każdy administrator. Bez listy widać sam tekst.
- **Język.** Strona otwiera się w języku przeglądarki, po polsku albo po angielsku. `language` w `config.php` dotyczy osób, których przeglądarka nie podaje języka, oraz e-maili; dla e-maili gry można wybrać inny język w **Panel → Poczta**.
- **E-maile.** Ustaw nadawcę w **Panel → Poczta** i wyślij próbny e-mail. Czego potrzebuje domena, żeby e-maile nie trafiały do spamu, mówi rozdział [E-mails](website/README.md#e-mails).
- **Menu.** Menu strony jest krótkie. Pełne włączysz w **Panel → Funkcje strony → Menu strony**.
- **Roboty.** `robots.txt` działa tylko w głównym katalogu domeny. Gdy strona stoi w podkatalogu, skopiuj go tam i dopisz podkatalog na początku ścieżek.

### Instalacja ze skryptu

Własny skrypt może uruchomić instalatory bez żadnego pytania. Postawi serwer tak, jak wybierzesz, albo tak, jak działa inny Twój serwer.

1. **Hasła** podaje plik JSON, jeden dla wszystkich poleceń: `--answers /root/zitrostats.json`. Na Linuksie może go czytać tylko użytkownik, który uruchamia instalator (`chmod 600`). `--answers -` bierze ten sam tekst ze standardowego wejścia.

   ~~~json
   {
     "game_database_password": "CHANGE_ME",
     "website_database_password": "CHANGE_ME",
     "panel_admin": "Admin",
     "panel_password": "CHANGE_ME"
   }
   ~~~

   Dopisz `database_admin_password`, gdy administrator bazy loguje się hasłem, a do [AntiFake w panelu](#antifake-w-panelu-administratora) także `antifake_panel_password`, `antifake_worker_password` i `antifake_reader_password`. Gdy którejś odpowiedzi brakuje, polecenie kończy się i podaje jej nazwę.
2. **Ustawienia gry:** `install.py game --settings <plik>` zaczyna od Twojego `settings.ini`, całego z innego serwera albo kilku linii. `--set <Sekcja.Klucz>=<wartość>` podaje jedną wartość i można je powtarzać; nie wpisuj tam haseł, bo widać je na liście procesów. Numer serwera, jego tryb i baza zawsze pochodzą z opcji polecenia. `install.py` skryptu AntiFake Extended ma `--settings` i `--set` od wersji 2.8.0.
3. **Ustawienia panelu:** `install.py web --panel-settings <katalog>` przejmuje to, co zapisał panel innej strony: wygląd, przełączniki, uprawnienia moderatorów i adminów, serwer poczty, muzykę i dźwięki. Podaj prywatny katalog danych tamtej strony albo jego kopię.

Przykład dla Debiana, jako root, z MariaDB na tej samej maszynie. Wydania są rozpakowane w `/root/zitrostats` i `/root/antifake`, a pliki starego serwera leżą w `/root/old`. Strona potrzebuje tabel, które gra zakłada przy pierwszym starcie, dlatego skrypt ponawia próbę przez dwie minuty:

~~~sh
#!/bin/sh
set -e
server=/srv/soldat/climb
base="--database soldat_stats --db-socket /run/mysqld/mysqld.sock --answers /root/zitrostats.json"

python3 /root/antifake/install.py $server --settings /root/old/antifake.ini
python3 /root/zitrostats/install.py game $server --mode climb --server-id 1 --mysql-primary --live \
    --db-setup create --settings /root/old/zitrostats.ini --set Messages.WebsiteUrl=https://stats.example.org $base
sed -i 's/^Scripting=.*/Scripting=1/; s/^AllowDlls=.*/AllowDlls=1/' $server/server.ini
systemctl start soldat-climb

tries=0
until python3 /root/zitrostats/install.py web /var/www/soldatstats --mode climb --server-id 1 --server-name Climb \
    --data-dir /var/lib/zitrostats/web --assets $server --public-url https://stats.example.org \
    --panel-settings /root/old/panel --db-setup existing $base
do
    tries=$((tries + 1)); [ $tries -lt 12 ] || exit 1
    sleep 10
done
chgrp -R www-data /var/lib/zitrostats/web /var/www/soldatstats/config.php /var/www/soldatstats/admins.php
chmod 2770 /var/lib/zitrostats/web
~~~

Polecenie kończy się kodem 0 tylko wtedy, gdy zrobiło swoje. Skryptowi zostają: usługa gry, wirtualny host, [usługi obok strony](#usługi-obok-strony) i [maplista](#maplista-i-paczki-map).

### SQL ręcznie

Dla MySQL i wtedy, gdy bazą ktoś zajmuje się ręcznie.

1. Jako administrator załóż bazę i osobne konto dla każdej z dwóch części. Podkreślenie w nazwie bazy ma w uprawnieniu ukośnik: samo oznacza dowolny znak.

   ~~~sql
   CREATE DATABASE IF NOT EXISTS soldat_stats CHARACTER SET utf8mb4;
   CREATE USER 'zitrostats'@'localhost' IDENTIFIED BY '...';
   CREATE USER 'zitroweb'@'localhost' IDENTIFIED BY '...';
   GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX ON `soldat\_stats`.* TO 'zitrostats'@'localhost';
   ~~~

2. Zainstaluj [serwer gry](#serwer-gry) bez `--db-setup` i uruchom go. Założy swoje tabele.
3. Niech instalator zapisze tabele i prawa strony do pliku; zastosuj go jako właściciel bazy:

   ~~~sh
   python3 install.py grants --database soldat_stats --user zitroweb --output website-grants.sql
   mariadb -u root -p soldat_stats -e "source website-grants.sql"
   ~~~

   Przy MySQL drugie polecenie to `mysql`. Nie może wypisać `ERROR`. Plik można zastosować ponownie w każdej chwili; nie zmienia tego, co już jest.
4. Zainstaluj [stronę](#strona) bez `--db-setup`.

## Maplista i paczki map

Z procesem maplisty strona pokazuje listę map serwera z obrazkami i plikami do pobrania, administrator zmienia ją w panelu, a gracze mogą nadsyłać mapy. W grze **!maplist** (także **!maps**; obiema nazwami steruje `MapsCommand`) pokazuje listę, **!maplist 2** jej następną stronę, **!maplist <mapa>** miejsce mapy, a **!searchmap <tekst>** szuka w katalogu map.

### Proces maplisty

Każdy serwer gry ma jeden taki proces, uruchomiony na koncie gry. Potrzebuje Pythona 3.9 lub nowszego z Pillow (Debian: `python3-pil`, Windows: `py -3 -m pip install Pillow`). Trzymaj `tools/map_rotation.py`, `tools/map_assets.py` i `tools/map_share.py` razem, w katalogu, do którego nikt nie pisze. Proces czyta `mapslist.txt`, `maps/`, `scenery-gfx/`, `textures/` i `textures/edges/` serwera, a ze stroną rozmawia przez katalog wymiany. Na Linuksie, gdy gra działa na koncie `soldat`, a PHP w grupie `www-data`:

~~~sh
sudo install -d -o root -g root -m 0755 /var/lib/soldat-rotations
sudo install -d -o soldat -g www-data -m 2750 /var/lib/soldat-rotations/1
sudo install -d -o soldat -g www-data -m 2770 /var/lib/soldat-rotations/1/inbox
sudo -u soldat python3 /opt/zitrostats/tools/map_rotation.py --game /srv/soldat/climb --exchange /var/lib/soldat-rotations/1 --no-archive --once
~~~

Przykład jego usługi, `/etc/systemd/system/zitrostats-rotation-climb.service`:

~~~ini
[Unit]
Description=ZitroStats Climb map rotation
After=local-fs.target
[Service]
User=soldat
Group=www-data
UMask=0027
ExecStart=/usr/bin/python3 /opt/zitrostats/tools/map_rotation.py --game /srv/soldat/climb --exchange /var/lib/soldat-rotations/1 --no-archive
Restart=on-failure
RestartSec=10
NoNewPrivileges=true
LimitAS=640M
MemoryMax=768M
MemorySwapMax=0
[Install]
WantedBy=multi-user.target
~~~

~~~sh
sudo systemctl daemon-reload
sudo systemctl enable --now zitrostats-rotation-climb
~~~

- `--no-archive` jest dobre tam, gdzie strona widzi katalog gry (`asset_dirs`, `server_asset_dirs` w `config.php`): ZIP całej maplisty tworzy wtedy sama, w trakcie wysyłania. Gdzie go nie widzi, pomiń tę opcję: proces zapisze `rotation.zip` w katalogu wymiany.
- `LimitAS`, `MemoryMax` i `MemorySwapMax` ograniczają pamięć, którą może zająć paczka map. `LimitAS` musi być mniejszy niż `MemoryMax`: wtedy za duża paczka zostaje odrzucona z powodem, a inaczej system kończy cały proces.
- Każdy kolejny serwer dostaje własną jednostkę i własny katalog wymiany, nazwany jego `ServerID`. Jeden katalog nigdy nie ma dwóch procesów.
- Na Windows uruchamiaj to samo polecenie ze ścieżkami Windows jako zadanie Harmonogramu przy starcie, na koncie gry.
- Strona czyta katalog wymiany, a pisze tylko do `inbox/`. Konto gry zapisuje listę map, katalogi map i `scripts/ZitroStats-Core/`.

Wpisz katalogi wymiany do `config.php` strony:

~~~php
'rotation_dirs' => [
    1 => '/var/lib/soldat-rotations/1',
    2 => '/var/lib/soldat-rotations/2',
],
~~~

### Maplista na stronie

**Mapy → Maplista** pokazuje mapy każdego serwera; pobrać można jedną mapę, całą maplistę albo samą listę (`mapslist_rotation.txt`, żeby nie zastąpiła Twojej własnej; `missing-assets.txt` w ZIP-ie wymienia pliki, których serwer nie ma). **Panel → Maplista** zmienia kolejność, dodaje i usuwa mapy: zmiana trafia do `mapslist.txt` i do działającej gry, a panel pisze, że jest wczytana, dopiero gdy gra to potwierdzi. Usunięta mapa zachowuje pliki i statystyki.

**Panel → Maplista → Limity pobierania** ustawia dla każdego serwera, ile pobrań może trwać naraz i ile dziennie; 0 znaczy bez limitu. Przerwane pobranie też się liczy; obrazki i lista map (TXT) nie. Dzień zmienia się o północy UTC.

### Mapy od graczy

Nadsyłanie jest na początku wyłączone. **Panel → Maplista** ustawia, kto może przysyłać mapy, ile paczek w jakim czasie i jak duże. Ten sam rozmiar muszą dopuszczać PHP (`upload_max_filesize`, `post_max_size`) i proxy przed stroną. Przed robotami chroni CAPTCHA z **Panel → Ochrona logowania** albo kod z obrazka na stronie (wymaga GD). Serwer trzyma najwyżej 512 MiB czekających paczek i przyjmuje najwyżej 1 GiB w ciągu 24 godzin.

Paczka to zwykły ZIP bez hasła: mapy (`.pms`) i ich obrazki w `scenery-gfx/`, `textures/` i `textures/edges/`. Wielkość liter i katalog dookoła nie mają znaczenia, więc paczka z Map Packera wchodzi tak, jak jest; inne pliki są pomijane i wymienione. Jedna paczka mieści najwyżej 16 map, 768 plików, 64 MiB po spakowaniu, 128 MiB po rozpakowaniu i 16 MiB na plik. Proces sprawdza mapy, obrazki i to, co serwer już ma, i pisze, gdy taka sama mapa już tam jest.

Administrator otwiera paczkę w **Panel → Nadesłane mapy**, ogląda mapy i decyduje o każdej osobno: do maplisty, tylko na serwer albo odrzucona.

- Obrazek inny niż ten o tej samej nazwie na serwerze zatrzymuje swoją mapę. Mapa, której brakuje plików, może wejść bez nich, po potwierdzeniu.
- Mapa, która zastępuje inną wersję, wymaga osobnego potwierdzenia. Powtórki ze starej wersji potrzebują starej mapy: jeśli mają zostać obie, daj nowej inną nazwę. Stary plik proces odkłada do `cache/map-backups/` w katalogu wymiany.
- **Usuń duplikat** czyści paczkę, której mapy już są, a **Usuń z listy** paczkę odrzuconą; odrzucona znika też sama po tygodniu.
- Przyjętą paczkę można później usunąć w karcie **Wszystkie paczki**. **Usuń z listy** tylko porządkuje listę: mapy zostają, a karta **Usunięte** pozwala przywrócić paczkę. **Usuń mapę** i **Usuń razem z mapami** proszą o hasło administratora i zdejmują jedną mapę albo wszystkie z serwera oraz z serwerów, na które trafiła kopia paczki. Proces najpierw wczytuje listę bez nich, potem kasuje ich pliki, ale nie obrazki, których używa inna mapa, i przywraca wcześniejszą wersję mapy, którą paczka zastąpiła. Mapa, na której trwa gra, zostaje do zmiany mapy. Statystyki i rekordy zostają, a powtórek z usuniętej mapy nie da się już odtworzyć. Skasowane pliki czekają 30 dni jako ZIP do pobrania na tej samej stronie (`removed/` w katalogu wymiany); wysłane jako nowa paczka przywracają mapy.

### Wspólne pliki map

Serwery jednej maszyny często mają te same mapy. W **Panel → Serwery** kolumna **Pliki map** ustawia pliki serwera na *Własne* albo *Wspólne*. Wspólne serwery trzymają każdy identyczny plik raz, jako twarde dowiązanie do pliku serwera o najniższym numerze (głównego). **Sprawdź** mówi, ile miejsca by się zwolniło, i niczego nie zmienia, **Połącz pliki** to robi, a **Zatrzymaj** wstrzymuje. Potem dzieje się to samo z siebie, a serwer główny dostaje też każdy plik map pozostałych wspólnych serwerów.

- Gry leżą na jednym systemie plików, ich procesy maplisty działają na jednym koncie, a w ich jednostkach nie ma `ReadWritePaths`, `ProtectHome` ani `BindPaths`: twarde dowiązania nie przechodzą przez takie montowania.
- Dowiązany plik to jeden plik. Nigdy nie nadpisuj mapy w tych katalogach (robi to `cp` na istniejący plik): wgraj nowy plik pod inną nazwą i zmień mu nazwę. Panel i paczki zawsze tak robią.
- Plik usunięty na serwerze głównym wraca, dopóki ma go inny wspólny serwer. Żeby usunąć mapę wszędzie, na głównym usuń ją na końcu.
- Pliki o tej samej nazwie, ale innej treści, zostają bez zmian; karta je liczy.

## Usługi obok strony

Do samych statystyk żadna nie jest potrzebna. Na Linuksie `install.py web` uzupełnia jednostki i wypisuje polecenia, które je uruchamiają; przy stronie, która już działa, skopiuj jednostkę z `website/tools/` i wpisz jej użytkownika i ścieżki. Wszystkie działają jako użytkownik PHP strony, poza maplistą (konto gry), procesem AntiFake (własne konto) oraz nadzorem i ogłaszaniem rekordów (root).

**Robot poczty** (`--mail-worker`, `tools/zitrostats-mail.service`). Wysyła e-maile gier i powiadomienia członków. Gra oddaje mu swoje e-maile przy `Enabled = 1` i `Method = website` w `[Mail]`, tak jak zapisuje to instalator. W **Panel → Poczta** ustaw nadawcę, a jako drogę wyjścia serwer SMTP: serwer pocztowy tej maszyny to `127.0.0.1`, port 25, bez szyfrowania. Funkcja `mail()` z PHP nie działa z usługi, bo ta ma na to za małe prawa. Kto chce `mail()` albo nie ma systemd, uruchamia zamiast usługi co minutę `php tools/mail-worker.php --once` jako użytkownik strony. Hasło serwera SMTP wpisz tylko do `config.php` (`'mail' => ['smtp_pass' => '...']`). Więcej: [E-mails](website/README.md#e-mails).

**Serwer archiwów** (`--pack-server`, `tools/zitrostats-pack.service`). Wysyła archiwa ZIP maplisty i strony **Archiwum map**, żeby długie pobieranie nie zajmowało procesu PHP. Słucha na `127.0.0.1:8093` (inny port: `--pack-port`). Potrzebne są trzy rzeczy: usługa, `'pack_server' => 'http://127.0.0.1:8093'` w `config.php` i Apache z `a2enmod rewrite headers proxy proxy_http`. Inny port wpisz też do `.htaccess`, po każdej aktualizacji strony. Bez serwera archiwów wysyła je PHP: trzymaj wtedy `pm.max_children` wyraźnie powyżej liczby pobrań naraz, a `request_terminate_timeout` na 0 albo co najmniej na trzech godzinach. Więcej: [Map archive](website/README.md#map-archive).

**Nadzór** (`tools/server_monitor.py` z `tools/zitrostats-monitor.service` i `tools/zitrostats-monitor.timer`). Co dziesięć minut sprawdza, czy gra, usługa, dysk, strona albo statystyki nie potrzebują pomocy; wysyła wtedy e-mail i drugi, gdy wszystko wróciło do normy. E-mail idzie przez `sendmail` do roota tej maszyny (kto go czyta, mówi `/etc/aliases`), więc potrzebny jest tu serwer pocztowy. W jednostce wpisz ścieżkę programu, gry z ich ServerID (`--games soldatserver=1`) i adres strony (`--site`). Pozostałe opcje opisuje początek programu; `python3 tools/server_monitor.py --dry-run` pokazuje, co by wysłał. Własna jednostka potrzebuje `TimeoutStartSec=240`.

**Rekordy Climba na Discordzie** (`tools/climb_wr_webhook.py` z `tools/zitrostats-wr-webhook.service` i `tools/zitrostats-wr-webhook.timer`). Co dwie minuty ogłasza na kanale nowe rekordy. Adres webhooka, baza i serwery są w `/etc/zitrostats/wr-webhook.json` (tryb 0600: kto ma ten adres, może pisać na kanale); ten plik pokazuje początek jednostki. Pierwsze uruchomienie tylko zapamiętuje rekordy, które już są.

Jednostki i timery obu skopiuj do `/etc/systemd/system`; potem `sudo systemctl daemon-reload` i `sudo systemctl enable --now zitrostats-monitor.timer zitrostats-wr-webhook.timer`.

## Aktualizacja z dowolnej wersji

Kroki są te same dla każdej starszej wersji, także gdy po drodze było ich wiele. Najpierw przeczytaj [tabelę niżej](#gdy-twoja-wersja-jest-starsza-niż): kilka wersji wymaga jednej rzeczy więcej. Ustawienia i statystyki zostają. Serwery jednej strony można aktualizować po kolei: do tego czasu strona pokazuje dla starszych po prostu mniej. Wyjątkiem są serwery z `Engine = mysql` na jednej bazie: zatrzymaj wszystkie i daj im tę samą wersję.

1. **Zrób kopie.** Zatrzymaj grę. Skopiuj `scripts/ZitroStats-Core` i cały katalog danych serwera (`[Database] DataPath`, domyślnie `nickreg/`: jest w nim też to, co czeka na bazę), zrób zrzut bazy oraz skopiuj katalog strony i jej prywatny katalog danych. Na Linuksie pliki statystyk może czytać tylko konto gry: kopiuj jako to konto albo jako root.
2. **Gra.** Rozpakuj wydanie do osobnego katalogu i uruchom stamtąd instalator przy zatrzymanej grze:

   ~~~sh
   python3 install.py upgrade-game /srv/soldat/ctf
   ~~~

   Wymienia program, stary zostawia w `zitrostats-backups/program-*` serwera i nie rusza `settings.ini`. Ręcznie: wgraj do `scripts/ZitroStats-Core` pliki `main.pas`, `config.ini` i bibliotekę (`zitrostats_dll.dll` albo `zitrostats_dll.so`) z jednego wydania i usuń `main.psb`.
3. **Uruchom grę** i spójrz na konsolę: ma tam być `[ZitroStats] <wersja> started` z wersją tego wydania, bez `WARNING: the library` i bez `NOT saved`.
4. **Baza** (ze stroną). Poczekaj na pierwszą kopię, około dwóch minut od startu: przynosi nowe tabele. Potem jako właściciel bazy nadaj stronie prawa. Instalator pyta o hasło, które to konto ma teraz (jest w `config.php`):

   ~~~sh
   python3 install.py database --db-setup existing --role web --database soldat_stats --user zitroweb
   ~~~

   Przy MySQL: krok 3 z rozdziału [SQL ręcznie](#sql-ręcznie). Z [AntiFake w panelu](#antifake-w-panelu-administratora) uruchom też `install.py antifake`. Każde z tych poleceń można powtórzyć; nie zmienia tego, co już jest dobrze.
5. **Strona:** [wymień jej pliki](#wymiana-plików-strony).
6. **Maplista:** wymień razem `map_rotation.py`, `map_assets.py` i `map_share.py`, porównaj swoją jednostkę z [przykładem](#proces-maplisty), a potem wykonaj `systemctl daemon-reload` i uruchom procesy ponownie.
7. **Nadzór i ogłaszanie rekordów:** wymień `server_monitor.py` i `climb_wr_webhook.py` tam, gdzie działają, i porównaj swoje jednostki z `tools/zitrostats-monitor.service` i `tools/zitrostats-wr-webhook.service`.
8. Przejdź przez rozdział [Kontrola](#kontrola).

### Gdy Twoja wersja jest starsza niż

Przejdź przez każdy wiersz, który podaje wersję nowszą niż Twoja obecna.

| Starsza niż | Co jeszcze |
| --- | --- |
| 5.0 | Dane ZitroStats 4.x są przejmowane przy pierwszym uruchomieniu: rozdział [Installation](README.md#installation) w README. Zacznij od `Engine = local`. |
| 5.8 | Dawne punkty za wyrównywanie drużyn psują stare rankingi: `/zs_fixpoints` w konsoli pokazuje, co by poprawił, a `/zs_fixpoints apply` to robi. Raz na serwer, a przy wspólnej bazie `mysql` raz dla wszystkich. |
| 6.2.0 | Na Linuksie biblioteka potrzebuje 32-bitowej glibc 2.34 lub nowszej. Ręcznie założona tabela z nazwami w `latin1` odrzuca nazwy takie jak `Łukasz`: zobacz [niżej](#nazwy-w-latin1). |
| 7.0.0 | Zainstaluj APCu dla PHP (`php-apcu`). |
| 7.5.0 | Pierwsze uruchomienie usuwa kopie zapasowe starsze niż 30 dni, poza 5 najnowszymi. Jeśli mają zostać, przedtem ustaw `[Database] BackupDays = 0`. Konto gry z prawami nadanymi ręcznie potrzebuje `SELECT` na `zs_web_lists`, `zs_web_list_items` i `zs_web_members`. |
| 7.6.0 | Ustaw `[Messages] WebsiteUrl` w `settings.ini`. |
| 7.7.0 | E-maile gry wysyła strona: uruchom [robota poczty](#usługi-obok-strony) i ustaw nadawcę w **Panel → Poczta**. `[Mail]` bez linii `Method` znaczy teraz `website`, chyba że podaje własny serwer SMTP. |
| 7.17.0 | Zaktualizuj wszystkie serwery Climb, zanim dasz strefie boost osobny kierunek: starsza biblioteka odrzuca wtedy cały zestaw mapy. |
| 7.18.0 | Dopisz do jednostek maplisty trzy limity pamięci z [przykładu](#proces-maplisty) i przejdź przez [pierwsze ustawienia](#pierwsze-ustawienia-w-panelu). |
| 7.19.0 | Ustaw `session.gc_maxlifetime = 86400` w `php.ini`. Jednostka nadzoru potrzebuje `TimeoutStartSec=240`. Przy `mysql-primary` zrób nową kopię `/zs_backup`: w starszych może brakować tego, co zmieniło się w trakcie ich zapisu. |
| 7.20.0 | Dopisz `--no-archive` do jednostek maplisty, jeśli strona widzi katalog gry. Menu jest krótsze, a kilka stron ma nowe nazwy: wymienia je opis 7.20.0 na stronie wydań. Gdy na grach działa AntiFake, a strona nie ma panelu AntiFake, wpisz do `config.php` `'privacy_antifake' => true`. |
| 7.21.0 | Na Linuksie pliki statystyk czyta tylko konto gry: sprawdź, czy Twój program do kopii działa na nim albo jako root. Dwa działające serwery z jednym `ServerID` są odrzucane także przy `mysql`. Z AntiFake w panelu uruchom `install.py antifake`, zanim wymienisz pliki strony: bez nowej kolumny proces w tle zatrzymuje się i mówi dlaczego. Jego pierwszy przebieg czyta od nowa wszystkie konta (około 20 sekund przy 5000), a z nim zmieniają się w panelu liczby logowań i średnie. |
| 7.23.0 | Maplista jest teraz domyślnie losowana: serwer, którego mapy mają iść w kolejności z `mapslist.txt`, potrzebuje wiersza `ShuffleMapList = off`. Pusty serwer nie zmienia już mapy na powitalną: usuń wiersze `WelcomeMaps` i `WelcomeAfterMinutes`, jeśli Twój `settings.ini` je ma. |
| 7.24.0 | Nowa losowa kolejność map przychodzi przy każdym starcie serwera i co 24 godziny (`ShuffleMapList = hours`, `ShuffleHours = 24`). Jeśli ma się zmieniać po każdej całej rundzie listy, jak w 7.23.0, ustaw `ShuffleMapList = round`. Dawne wartości `0` i `1` działają jak `off` i `hours`. Strona potrzebuje dwóch nowych uprawnień: zrób krok 4 przed krokiem 5. |
| 7.24.1 | Sama strona: z 7.24.0 zrób kroki 4 i 5, gry działają dalej. Krok 4 pozwala stronie usuwać rozpatrzone zgłoszenia biegów i map rok po odpowiedzi; bez niego zostają, a log strony mówi o tym raz na godzinę. |
| 7.25.0 | Przy `[Mail] Enabled = 1` hasło bez potwierdzonego adresu e-mail znika 30 dni po aktualizacji albo po `/register`; gra przypomina o tym graczowi co kilka minut (`[Accounts] PasswordWithoutEmailDays`, 0 = nigdy, i `EmailReminderMinutes`). `/login` bierze samo hasło i otwiera tylko konto komputera gracza: na inny komputer konto przechodzi z kodem z `/forgotpass`. Przy `mysql-primary` konto gry z własnym zestawem uprawnień potrzebuje `SELECT, INSERT, UPDATE, DELETE` na nowej tabeli `zs_account_mail`. |
| 7.26.0 | Kto wejdzie na konto z hasłem i się nie zaloguje, od razu jest widzem (`[Accounts] UnauthenticatedAction = spectator`, `LoginGraceSeconds = 0`). Jeśli w `settings.ini` są już te dwie linie, zostają ich dotychczasowe wartości: zmień je tam ręcznie. Przez e-mail konto przechodzi na nowy komputer najwyżej raz na `NewComputerDays` (7) dni. `/stolen` prosi administrację o zwrot utraconego konta, a zgłoszenia są na stronie w **Panel → Utracone konta**: wykonaj kroki 4 i 5. Przy własnym zestawie uprawnień konto gry potrzebuje `SELECT, INSERT, UPDATE, DELETE` na `zs_account_places`, `zs_web_account_reports` i, przy `mysql-primary`, `zs_account_computers`; konto strony `SELECT, UPDATE` na `zs_web_account_reports` i `SELECT` na `zs_account_places`. |
| 7.27.0 | Konto Steam otwiera się dopiero, gdy Steam potwierdzi gracza; do tego czasu zastępuje je osobne konto, a wszystko z niego trafia później na konto Steam. Na Steam gra czeka teraz 3 sekundy: jeśli w `settings.ini` jest wiersz `SteamAuthWaitSeconds = 8`, zostaje 8, zmień go tam na 3. Gracz bez hasła co 30 minut czyta podpowiedź o haśle albo o darmowej wersji Steam, a gracz z hasłem przy co dziesiątej wizycie (`[Accounts] AccountHintMinutes`, `SteamHintVisits`; 0 wyłącza). Po `/logout` komputer znowu pyta o hasło. `/forgotpass` i `/stolen` nie biorą już nazwy: na nowym komputerze wpisuje się `/forgotpass <e-mail>`, a utracone konto wybiera na stronie. Dlatego zaktualizuj stronę razem z grą (krok 5): starsza nie zna zgłoszenia bez konta. Przy `mysql-primary` i własnym zestawie uprawnień konto gry potrzebuje `SELECT, INSERT, UPDATE, DELETE` na `zs_account_logouts`. |
| 7.28.0 | Gracz, którego Steam jeszcze nie potwierdził, jest widzem; dopiero po `[Identity] SteamSpectatorSeconds` (60, nowy wiersz) sekundach bez odpowiedzi może grać na osobnym koncie, które nie zyskuje i nie traci punktów. Po `/login` albo odpowiedzi Steam gracz trafia po cichu do drużyny, do której próbował wejść. E-mail z `/forgotpass` ma przycisk do strony, na której ustawia się nowe hasło, a konto na stronie też pozwala je zmienić: zaktualizuj razem stronę, grę i program rotacji map (kroki 5 i 6). Przeniesienie konta bez Steam do profilu Steam potwierdza się teraz e-mailem: bez **Panel → Poczta** albo bez potwierdzonego adresu konta łączy administrator. Z punktów połączonych kont liczy się lepszy wynik, a nie suma. |
| 7.29.0 | Zaktualizuj razem stronę, grę i program rotacji map (kroki 5 i 6) i wykonaj jeszcze raz `tools/community.sql` i `tools/tele.sql`: pierwszy dodaje liczniki maplisty serwera, drugi prośby o oznaczenie nade. Program rotacji przesyła teraz losową kolejność map z gry. Czat serwera jest na stronie tylko z `[MySQL] WebLiveChat = 1` w jego `settings.ini`. Serwery ze wspólnymi plikami map mają od teraz jedne zasady wysyłania map, te z serwera o najniższym ID: sprawdź je w **Panel → Serwery**. |
| 7.30.0 | Zaktualizuj razem stronę, grę i program rotacji map (kroki 5 i 6) i wykonaj jeszcze raz `tools/community.sql`: dodaje miejsce na odpowiedzi komend wpisanych na czacie. Od teraz gracze mogą wpisywać komendy gry na czacie strony; `[MySQL] WebCommands` w `settings.ini` mówi, które: `1` komendy graczy (także bez tej linii), `2` również komendy adminów, `0` żadne. Folder `commands` w folderze wymiany program rotacji tworzy sam. AntiFake Extended odpowiada tam od wersji 2.7.0 (`[Website] WebCommands`); zaktualizuj go po ZitroStats. |
| 7.31.0 | Zaktualizuj razem stronę, grę i program rotacji map (kroki 5 i 6): słowa, które Tab podpowiada na czacie strony, i wybór strony wyniku pochodzą z biblioteki, a starszy program rotacji nie przekazuje numeru strony. W komendach AntiFake Extended jedno i drugie działa od jego wersji 2.7.1. |
| 7.32.0 | Zaktualizuj razem stronę, grę i program rotacji map (kroki 5 i 6) i wykonaj jeszcze raz `tools/community.sql` razem z uprawnieniami strony: dodaje tabelę moderatorów i adminów po SteamID. Moderatorzy logujący się przez Steam zachowują rolę i mają komendy z karty **Komendy adminów** także w grze, więc sprawdź jej przełączniki (po instalacji u moderatora wszystkie są wyłączone). Bez strony osoby i ich komendy wpisuje się w `[Rights]` w `settings.ini`. Z AntiFake w panelu uruchom ponownie `install.py antifake`: lista ostatnio odwiedzających znajduje teraz profil gracza bez Steama po komputerze, a jej program potrzebuje prawa do tego porównania. Komendy AntiFake Extended stosują te uprawnienia od jego wersji 2.8.0. |
| 7.32.1 | Sama strona i instalator: z 7.32.0 zrób krok 5 dla strony, gry działają dalej. Skrypt może teraz uruchomić instalator bez pytań ([Instalacja ze skryptu](#instalacja-ze-skryptu)). |
| 7.32.2 | Sama strona: z 7.32.0 albo 7.32.1 zrób krok 5 dla strony, gry działają dalej. |

Każde nowe ustawienie ma wartość domyślną, więc stary `settings.ini` działa bez zmian. Opisuje je `settings.example.ini`; ten plik instalator odnawia.

### Wymiana plików strony

Instalator wymienia pliki na miejscu. Na Linuksie, w katalogu wydania:

~~~sh
sudo python3 install.py upgrade-web /var/www/soldatstats
~~~

`config.php`, `admins.php`, `data/`, własne obrazki i port serwera archiwów zostają. Stare pliki trafiają do katalogu obok strony, którego nazwę instalator wypisze: to droga powrotna. Na końcu wymienia usługi do ponownego uruchomienia. Na Windows: `py -3 install.py upgrade-web "C:\wamp64\www\soldatstats"`.

Ręcznie: nowe pliki trafiają do nowego katalogu, dokładasz swoje, a potem katalogi zamieniają się miejscami:

~~~sh
sudo cp -r website /var/www/soldatstats-new
sudo cp -a /var/www/soldatstats/config.php /var/www/soldatstats/admins.php /var/www/soldatstats-new/
sudo mv /var/www/soldatstats /var/www/soldatstats-old
sudo mv /var/www/soldatstats-new /var/www/soldatstats
~~~

- Zabierz też inne swoje rzeczy z tego katalogu: `data/`, gdy prywatne dane są w środku, i własne obrazki, na przykład `assets/replay-sprites`.
- Ukryty `.htaccess` należy do wydania. Gdy serwer archiwów ma inny port niż 8093, wpisz go tam ponownie.
- `config.php` i `admins.php` zachowują tryb 640 i grupę PHP.
- Uruchom ponownie usługi, które korzystają z kodu strony (`zitrostats-mail`, `zitrostats-antifake`, `zitrostats-pack`), i przeładuj PHP-FPM.
- Wersję widać na dole każdej strony. Stary katalog to droga powrotna: usuń go, gdy wszystko działa.

`install.py web` służy tylko do nowej strony: istniejącego katalogu nie przyjmie.

Gdy wydanie nie zmienia gry, mówi o tym jego opis; wystarczą wtedy te kroki i krok 4 aktualizacji.

### Zmiana sposobu zapisu

Po udanej aktualizacji, nie razem z nią. Na `mysql-primary`, z `local` albo `mirror`:

1. Zatrzymaj serwer oraz skopiuj jego katalog danych i bazę.
2. W `[MySQL]` w `settings.ini` ustaw `Engine = mysql-primary`, bazę (`Host`, `Port`, `Database`, `User`, `Password`) i `ServerID`, którego nie ma żaden inny serwer.
3. Uruchom go. Pierwszy start przejmuje pliki tego serwera, ale tylko dopóki baza nie ma nic pod tym numerem. Porównaj liczbę kont i map z poprzednią.

Przejście z `mysql` to decyzja, a nie samo ustawienie: pliki każdego serwera mają wspólne statystyki wszystkich, i każdy serwer, który się przełączy, weźmie je w całości jako własne. Z samych tabel strony statystyk nie da się odtworzyć.

### Nazwy w latin1

`SHOW FULL COLUMNS FROM zs_players LIKE 'name';` pokazuje zestaw znaków nazw. Gdy to `latin1`, zacznij od kopii bazy: zapisz kilka nazw z ogonkami razem z `HEX(name)`, wykonaj `ALTER TABLE zs_players CONVERT TO CHARACTER SET utf8mb4;` i porównaj nazwy z tymi w grze. Dopiero gdy się zgadzają, zrób to samo z prawdziwą tabelą, przy zatrzymanej grze.

## Powrót, przeniesienie i usunięcie

**Powrót.** Zatrzymaj grę, skopiuj pliki z najnowszego `zitrostats-backups/program-*` z powrotem do `scripts/ZitroStats-Core`, usuń `main.psb` i uruchom grę. Przy stronie zamień katalogi z powrotem. Dane i bazę zostaw: starsza wersja je czyta, może tylko zabraknąć tego, co dodała nowsza. Gdy nie umie ich przeczytać, pisze o tym konsola: `was written by a newer ZitroStats`, a przy `mysql-primary` `Waiting for authoritative SQL: unsupported SQL store`. Nic się wtedy nie zapisuje, więc czekanie na tę linię niczego nie psuje. Dopiero wtedy zatrzymaj grę jeszcze raz i przywróć katalog danych i bazę, jedno i drugie z kopii z kroku 1. Kopia przywrócona bez potrzeby kasuje wszystko, co rozegrano od aktualizacji.

**Przeniesienie na inną maszynę.** Zatrzymaj grę i skopiuj cały katalog serwera. Popraw `Host` w `settings.ini`, jeśli baza jest teraz gdzie indziej. Do nowszej wersji użyj tam `install.py upgrade-game`, nigdy `install.py game`, które zaczyna nową instalację. Stary serwer nie może już działać: dwa serwery z jednym `ServerID` psują sobie nawzajem statystyki.

**Numer, który znów jest wolny.** Instalator pamięta, do której instalacji należy `ServerID`. Gdy serwera na pewno już nie będzie, `DELETE FROM zs_server_ids WHERE server_id = 3;` pozwala nowemu wziąć jego numer, o ile nie ma pod nim zapisanych statystyk.

**Usunięcie.** Zatrzymaj grę i usuń `scripts/ZitroStats-Core`, a potem to, czego nie chcesz zachować: dane i dzienniki (`DataPath` i `LogPath`: `nickreg/` i `logs/zitrostats/`, chyba że korzysta z nich inny skrypt), usługi (`systemctl disable --now` i ich jednostki), katalog strony, jej prywatny katalog i katalogi wymiany, a na końcu konta i bazę (`DROP USER`, `DROP DATABASE`).

## AntiFake w panelu administratora
Grupa **AntiFake** panelu czyta wspólną bazę AntiFake Extended (2.1.1 lub nowszy, z `[MySQL] Engine = mysql` na każdej grze; jego baza to niżej `soldat_antifake`) na serwerze MariaDB strony ([REQUIREMENTS.md](REQUIREMENTS.md#antifake-optional)). Proces w tle (`tools/antifake-worker.php`) prowadzi indeks tej bazy dla strony, archiwum wizyt i dni aktywności; panel i strony publiczne czytają tylko to, co zapisał proces w tle. Potrzebne są trzy osobne konta bazy:

| Konto | Co może |
| --- | --- |
| `zs_www_af` (panel) | czytać indeks i archiwum (`afx_*`, `afa_*`), `af_web_servers` i `af_web_shared`; dodawać prośby, wpisy dziennika i zadania; nic na własnych tabelach AntiFake (`af_db_*`); zapytanie kończy się po 10 s |
| `zs_af_worker` (proces w tle) | zapisywać indeks, archiwum i zbiór publiczny (`afx_*`, `afa_*`, `zs_afpub_*`) i czytać pięć kolumn `zs_players`; nic na `af_db_*` i `af_web_*` |
| `zs_af_reader` (odczyt procesu w tle) | tylko czytać `af_db_*` i `af_web_servers`; zapytanie kończy się po 30 s |

1. **Tabele, konta i prawa.** Jako właściciel bazy uruchom `python3 install.py antifake --db-setup existing --af-database soldat_antifake --database soldat_stats` (`--panel-user`, `--worker-user` i `--reader-user` wybierają inne nazwy). Polecenie pyta o hasło każdego konta – nowe konto je dostaje, istniejące musi je już mieć – i o hasło administratora, zakłada `afx_*` i `afa_*` w bazie AntiFake oraz `zs_afpub_*` w bazie strony i nadaje prawa tabela po tabeli. Ręcznie: załóż trzy konta (`CREATE USER 'zs_www_af'@'localhost' IDENTIFIED BY '...';` i tak samo dwa pozostałe), potem zapisz SQL do pliku poleceniem `python3 install.py antifake-grants --af-database soldat_antifake --database soldat_stats --output antifake-grants.sql` i zastosuj go jako właściciel bazy (`mariadb -u root -p -e "source antifake-grants.sql"`). Gdy gry pierwszy raz wystartują z AntiFake, uruchom to ponownie: tabele `af_web_*` dostaną wtedy prawa.
2. **Plik panelu** zawiera konto panelu i losowy klucz dziennika. Przy stronie, która już działa, dodaj do polecenia z kroku 1 `--antifake-file /etc/zitrostats/antifake.json --antifake-worker-config /etc/zitrostats/af-worker.json`: zapisze ten plik i plik procesu w tle, istniejącego nie ruszy i wypisze, co zostało do zrobienia. Nowa strona dostaje oba z `install.py web ... --antifake-file /etc/zitrostats/antifake.json --antifake-worker`. Ręcznie: skopiuj `antifake.sample.php` poza katalog WWW i uzupełnij. Plik czyta tylko PHP strony (tryb 0640, grupa jego puli). Wskaż go w `config.php`: `'antifake_file' => '/etc/zitrostats/antifake.json'`.
3. **Proces w tle.** Działa jako osobny użytkownik systemowy, w żadnej grupie strony, i nigdy nie czyta plików strony: przełączniki panelu docierają do niego przez bazę. Jego plik z kroku 2, `/etc/zitrostats/af-worker.json`, zawiera oba konta procesu w tle, bazę strony, mapowanie serwerów i okresy archiwum. `install.py web` uzupełnia też `tools/zitrostats-antifake.service` (`--antifake-user`, domyślnie `soldataf`), a `install.py antifake` podaje trzy linie do wpisania w nim (`User`, `Environment` i `ExecStart`). Oba wypisują polecenia, które zakładają użytkownika, oddają mu plik (tryb 0600) i włączają usługę. Pierwszy przebieg buduje indeks i wypełnia archiwum tym, co AntiFake jeszcze trzyma. Bez systemd (Windows) niech Harmonogram zadań uruchamia co godzinę `php tools/antifake-worker.php --loop --quiet --max-seconds=3600` jako osobny użytkownik, z `ZS_AF_WORKER_CONFIG` wskazującym jego plik; druga kopia czeka na pierwszą. Przebieg `--once` uruchamiany co minutę nigdy nie sprzątałby archiwum, bo sprzątanie czeka pierwsze 10 minut pracy procesu.

   Plik procesu w tle napisany ręcznie. `servers` zostaje puste, gdy każda gra ma ten sam numer w ZitroStats i w AntiFake; inaczej zawiera pierwszy numer i drugi (`{"1": 3}`):

   ~~~json
   {
     "reader": {"host": "127.0.0.1", "port": 3306, "name": "soldat_antifake", "user": "zs_af_reader", "pass": "..."},
     "writer": {"host": "127.0.0.1", "port": 3306, "name": "soldat_antifake", "user": "zs_af_worker", "pass": "..."},
     "stats_db": "soldat_stats", "codepage": 1250, "servers": {},
     "archive_visit_days": 365, "archive_day_days": 400
   }
   ~~~
4. **Sprawdzenie.** **Panel → System AntiFake** pokazuje bazę, każdą tabelę z jej prawami, serwery i ich mapowanie, indeks i proces w tle. Jako użytkownik procesu w tle (`ZS_AF_WORKER_CONFIG` albo `--config` wskazuje jego plik): `php tools/antifake-worker.php --status` pokazuje stan źródła, indeksu i archiwum; `--verify` porównuje indeks i archiwum z tabelami AntiFake i niczego nie zmienia; `--rebuild` buduje indeks od nowa (nigdy archiwum); `--check-source` odczytuje i sprawdza każdy rekord AntiFake.

**Panel → Ustawienia AntiFake** zmienia ustawienia serwerów gry i wspólne dla nich limity przechowywania. AntiFake pozwala na to przy `[Website] WebSettings = 1` w swoim `settings.ini`, a na decyzje o parach przy `WebVerdicts = 1` (AntiFake 2.2.0 lub nowszy). Każda zmiana to prośba, którą serwer gry sprawdza i na którą odpowiada; historia strony pokazuje odpowiedzi. Limity przechowywania zmienia się tam, nie w plikach. Zanim któryś skrócisz, zrób świeży zrzut `soldat_antifake`.

**System AntiFake → Dla graczy** włącza publiczną listę **Ostatnio odwiedzający** (domyślnie wyłączoną) i **Moje dane AntiFake** dla zalogowanych graczy (domyślnie wyłączone), a **System AntiFake → Prywatność** ustawia maskę, czas pełnego widoku, okres dziennika i kontakt podawany na stronie **Polityka prywatności**.

### Archiwum wizyt

AntiFake trzyma najwyżej 200 najnowszych wizyt konta (`VisitKeepCount`). Proces w tle kopiuje każdą wizytę do `afa_visits` i liczy dni aktywności w `afa_days`, więc panel pokazuje rok gry także wtedy, gdy AntiFake przyciął już swoją listę. Okresy są w pliku procesu w tle:

| Klucz | Domyślnie | Zakres |
| --- | --- | --- |
| `archive_visit_days` | 365 | 0 (bez archiwum) albo 30–1095 |
| `archive_day_days` | 400 | 90–1825, nie mniej niż wizyty |

Dłuższy okres działa, gdy proces w tle ponownie przeczyta swój plik (usługa startuje od nowa co godzinę); krótszy czeka na zgodę (niżej), bo sprzątanie od razu usunęłoby dane. Starsze wiersze znikają raz na dobę, na granicy dnia; nigdy w pierwszych 10 minutach pracy procesu w tle i nigdy, gdy zegary procesu, bazy i gier różnią się o więcej niż dobę. `archive_visit_days = 0` zatrzymuje nowe kopie: to, co zebrano, zostaje, jest nadal pokazywane (z notą) i znika według ostatnio zastosowanych okresów; `--archive-reset` opróżnia je od razu.

**Wstrzymanie.** Archiwum niczego nie zapisuje albo nie usuwa, a panel mówi dlaczego, gdy dane AntiFake wyglądają na odtworzone, podmienione albo cofnięte (`pause_source`: liczniki AntiFake się cofnęły albo gra dołączyła do bazy na nowo), gdy w ciągu 24 godzin wizyty znikają ze środka list 3 lub więcej kont (`pause_holes`), gdy w ciągu 24 godzin archiwum miałoby stracić więcej niż 2 % kont (co najmniej 10; `pause_accounts`), gdy okres w pliku jest krótszy niż zastosowany (`pause_retention`, i jeszcze raz, gdy sprzątanie po nim usunęłoby bardzo dużo: `pause_shorten`), gdy sprzątanie jednego dnia usunęłoby dużo więcej niż zwykle (`pause_rows`) i gdy zegary się nie zgadzają (`pause_clock`). Aby wznowić, uruchom jako użytkownik procesu w tle – panel pokazuje to polecenie ze ścieżkami twojej strony:

~~~sh
sudo -u soldataf env ZS_AF_WORKER_CONFIG=/etc/zitrostats/af-worker.json php /var/www/zitrostats/tools/antifake-worker.php --archive-accept
~~~

Polecenie wypisuje powody, konta i wiersze do usunięcia oraz znacznik; to samo polecenie z `--token=<znacznik>` zapisuje zgodę, a działająca usługa wykonuje ją przy najbliższym przebiegu. `--archive-reset` (tak samo z własnym znacznikiem) opróżnia archiwum – gdy bazę AntiFake założono od nowa albo przy rezygnacji z archiwum; sumy okresów zostają. `--archive-import=old.json` dopisuje wizyty ze starszej kopii bazy AntiFake wczytanej do jednorazowej MariaDB (`old.json`: host, port, name, user i pass tej kopii); najpierw zatrzymaj usługę.

**Kopie i odtwarzanie.** Archiwum nie da się odbudować z AntiFake: zrzut bazy AntiFake musi zawierać `afa_*` z danymi. Tabele indeksu (`afx_*` poza `afx_audit`, `afx_state` i `afx_jobs`) mogą być zrzucane jako sam schemat: `--rebuild` zbuduje je ponownie. `afx_audit` (dziennik wglądów), `afx_state` (przełączniki zastosowane przez proces w tle: „Ostatnio odwiedzający”, „Moje dane”, mapowanie serwerów) i `afx_jobs` (kolejka zleceń panelu) zrzucaj z danymi: `--rebuild` ich nie tworzy, a bez nich obie funkcje publiczne są wyłączone do ponownego wysłania ustawień, a czekające zlecenia przepadają.

Odtwarzanie krok po kroku:

1. Przedtem zatrzymaj proces w tle (`systemctl stop zitrostats-antifake`), żeby nie brał zleceń; zanotuj w **Panel → System AntiFake** przełączniki, mapowanie serwerów i czekające zlecenia (przełączniki, których chce panel, są w `antifake.json` w katalogu danych strony, poza bazą).
2. Odtwórz bazę (niżej), potem nadaj ponownie prawa AntiFake (`install.py antifake`).
3. Uruchom `--rebuild` przy zatrzymanym procesie w tle, potem go uruchom.
4. Gdy panel pokazuje ustawienia jako niezastosowane, naciśnij **Wyślij ponownie**; potem sprawdź mapowanie serwerów i czy „Ostatnio odwiedzający” i „Moje dane” są włączone jak wcześniej.
5. Zlecenia czekające przed odtworzeniem: porównaj z listą zleceń po treści i wyniku i zleć ponownie tylko te, których efektu brak – nigdy nie powtarzaj zlecenia na ślepo (wykonane sprawdzenie czy usunięcie zostaje wykonane).

Odtwarzać można na dwa sposoby:

- **Po awarii** (nie ma czego ratować): wszystko ze zrzutu, razem z `afa_*`. Archiwum cofa się razem z AntiFake i się nie wstrzymuje; wizyty z czasu między zrzutem a awarią przepadają.
- **Cofnięcie danych AntiFake przy sprawnym archiwum:** najpierw osobno zrzuć sześć tabel `afa_visits`, `afa_days`, `afa_totals`, `afa_accounts`, `afa_gaps` i `afa_state`, odtwórz bazę, wczytaj te sześć z powrotem i uruchom proces w tle: archiwum zachowuje wizyty sprzed cofnięcia, wstrzymuje się (`pause_source`) i sprawdza numery kont, zanim poprosi o `--archive-accept`.

Po każdym odtworzeniu powtórz [Usunięcie danych gracza](#usunięcie-danych-gracza) dla każdego konta z rejestru próśb: starsza kopia przywraca jego dane.

### Usunięcie danych gracza

Dla gracza, który prosi o usunięcie swoich danych. Od AntiFake 2.5.0 konto znika jednym poleceniem przy działających grach; na chwilę zatrzymuje się tylko grę, która prowadzi dziennik walk (krok 4).

1. **Ustal konto.** `/statusa <nazwa>` w grze albo w jej konsoli pokazuje `Account #N`. Nazwy się powtarzają: sprawdź konto Steam i ostatnią grę oraz to, że prosi właściciel konta (na przykład wiadomością z konta strony powiązanego z nim przez Steam). Gdy baza ma inny numer, `/statusa` pokazuje go jako `(database #N)`, tak samo **Panel → Gracze**; w zapytaniach niżej `:id` to ten numer + 1.
2. **Zanotuj profile statystyk**, jeśli gra prowadzi dziennik walk albo prośba obejmuje statystyki: dla każdego serwera, na którym gracz ma profil, jego ServerID (`:sid`) i numer profilu (`:pid`), jak pokazuje je **Panel → Dane serwera**.
3. **Usuń konto z AntiFake.** `/af_forget #N` pokazuje konto i kod, a `/af_forget #N <kod>` je usuwa: z bazy, z jej kopii na tym serwerze i ze wspólnej bazy, za którą pozostałe serwery idą same. Dostaniesz wiadomość, gdy to się skończy, i co jeszcze trzyma te dane. Przy starszym AntiFake zatrzymaj wszystkie gry tej bazy przy 0 graczach i użyj jego narzędzia: kroki są w rozdziale [Forgetting an account](https://github.com/TryHackX/AntiFake-Extended#forgetting-an-account) w README AntiFake.

   Strona robi to samo przy następnym przebiegu swojego procesu w tle, razem z archiwum wizyt: `SELECT COUNT(*) FROM afa_visits WHERE account_id = :id` i to samo dla `afa_days` dają 0, a dziennik panelu pokazuje usunięcie. Gdy archiwum jest wstrzymane, usunięcie czeka: **Panel → System AntiFake** wymienia takie konta i polecenie zgody.
4. **Usuń walki** tam, gdzie gra prowadzi dziennik walk (`[FightLog]`), **przed** krokiem 5. Zrób zrzut bazy strony, zatrzymaj te gry przy 0 graczach i dla każdego serwera z kroku 2 wykonaj jako właściciel bazy:

   ~~~sql
   DELETE FROM zs_fights WHERE server_id = :sid AND victim_id IN (:pid, -:pid);
   UPDATE zs_fights SET killer_id = 0, killer_name = '' WHERE server_id = :sid AND killer_id IN (:pid, -:pid);
   INSERT INTO zs_fight_accounts (server_id, first_id, last_id, upto_fight, new_id, hide_name, done, at_time)
     SELECT server_id, :pid, :pid, newest_id, 0, 1, 1, NOW() FROM zs_fight_state WHERE server_id = :sid
     ON DUPLICATE KEY UPDATE new_id = 0, hide_name = 1, done = 1;
   UPDATE zs_fight_state SET fights = (SELECT COUNT(*) FROM zs_fights WHERE server_id = :sid),
          bytes = (SELECT COALESCE(SUM(bytes), 0) FROM zs_fights WHERE server_id = :sid) WHERE server_id = :sid;
   ~~~

   Śmierci tego gracza znikają. W walkach, które wygrał, zabójcą zostaje „usunięty gracz”, także wewnątrz zapisów innych osób, które trzymają nazwę, dopóki nie wygasną (`KeepDays`). Walk późniejszych to nie obejmuje. Wcześniejszy reset konta zostawił jego numer jako liczbę ujemną (stąd `-:pid`); reset wykonany biblioteką 7.12.0–7.12.2 zostawił 0 i takie walki pokazują nazwę, dopóki nie wygasną. Potem uruchom gry.
5. **Statystyki**, jeśli prośba je obejmuje: zresetuj albo usuń gracza w **Panel → Dane serwera**.
6. **Co zostaje**: krok 7 rozdziału w README AntiFake wymienia każde miejsce na serwerach, w którym coś jeszcze leży: kopie pozostałych serwerów, odłożone pliki, dzienniki. Zrzuty baz i kopie całego serwera trzymają dane, dopóki nie wygasną: zapisz datę, po której żadna ich nie zawiera. Odtworzenie starszej kopii przywraca dane (zob. [Kopie i odtwarzanie](#archiwum-wizyt)).
7. Zapisz datę i numer konta – nic więcej – w rejestrze próśb (to lista do powtórzenia po każdym odtworzeniu) i odpowiedz graczowi: co usunięto i kiedy wygasną kopie.

To, co zostaje, nie wskazuje osoby: dziennik panelu (numery kont i wartości w masce), zbiorcze liczby okresów (`afa_totals`), a po narzędziu starszego AntiFake także lokalizacje adresów (`af_db_geo`, do `GeoKeepDays`).

## Kontrola

Po instalacji i po każdej aktualizacji:

- **Gra.** `/zs_status` mówi, że wszystko się zapisuje, a przy `mysql-primary`, że baza odpowiada. Liczba kont i map jest taka jak przedtem.
- **Strona.** Na dole strony widać wersję. Otwórz mapę, run i jego powtórkę oraz listę graczy. Zagraj minutę: strona serwera pokaże Ciebie, a chwilę później Twój profil nowe liczby. **Panel → Stan systemu** zaznacza, co wymaga uwagi.
- **Runy do decyzji** (Climb): panel je wymienia, a strona runa odtwarza go obok rekordu.
- **Maplista.** Dodaj małą mapę: panel napisze, że gra ją wczytała. Paczka wysłana przez stronę pokazuje swoje mapy i brakujące pliki.
- **E-maile.** **Panel → Poczta** mówi, że robot działa, a próbny e-mail dochodzi.
- **Komentarze i wiadomości.** Z dwóch kont napisz komentarz, odpowiedz na niego i wyślij wiadomość: drugie konto dostaje powiadomienie. Zgłoszenie czeka w **Moderacja → Zgłoszenia treści**.
- **AntiFake.** **Panel → System AntiFake** pokazuje bazę, każdą tabelę z jej prawami i działający proces w tle. Karta znanego konta ma numer i nazwy, które `/statusa` pokazuje w grze, a archiwum nie jest wstrzymane.
- **Czas letni i zimowy.** Na Linuksie biblioteka odczytuje różnicę do UTC przy starcie: uruchom grę ponownie, gdy zmienia się czas (w Europie ostatnia niedziela marca i października). Restart w każdą niedzielę rano załatwia to sam.
